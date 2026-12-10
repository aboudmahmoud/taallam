using System.Net.Http;
using System.Runtime.Versioning;
using System.Security.Cryptography;
using System.Text.Json;
using Taallam.Desktop.Core.Api;

namespace Taallam.Desktop.Core.Finance;

/// <summary>Where the offline book is kept between runs. Implementations must encrypt: it names minors and amounts.</summary>
public interface ISecureStore
{
    byte[]? Read();
    void Write(byte[] data);
}

/// <summary>A file protected with Windows DPAPI for the signed-in Windows user, so another account on the PC cannot read it.</summary>
[SupportedOSPlatform("windows")]
public sealed class DpapiFileStore(string path) : ISecureStore
{
    private static readonly byte[] Entropy = "taallam.offline-cash.v1"u8.ToArray();

    public static string DefaultPath =>
        Path.Combine(Environment.GetFolderPath(Environment.SpecialFolder.LocalApplicationData), "Taallam", "offline-cash.bin");

    public byte[]? Read() => File.Exists(path) ? ProtectedData.Unprotect(File.ReadAllBytes(path), Entropy, DataProtectionScope.CurrentUser) : null;

    public void Write(byte[] data)
    {
        Directory.CreateDirectory(Path.GetDirectoryName(path)!);
        var temp = path + ".tmp";
        File.WriteAllBytes(temp, ProtectedData.Protect(data, Entropy, DataProtectionScope.CurrentUser));
        // Replace in one step so a crash mid-write never leaves a half-written book.
        File.Move(temp, path, overwrite: true);
    }
}

/// <summary>Keeps the book in memory only (tests, and machines without protected storage, where offline cash is off).</summary>
public sealed class MemorySecureStore : ISecureStore
{
    private byte[]? _data;
    public byte[]? Read() => _data;
    public void Write(byte[] data) => _data = data;
}

public sealed record OfflinePayment(
    string IdempotencyKey, Guid ShiftId, Guid StudentId, string StudentName, Money Amount, string ReceiptNumber, DateTimeOffset CollectedAt);

public sealed record OfflineFailure(OfflinePayment Payment, string Code);

public sealed record SyncResult(int Sent, int Failed, int Left);

/// <summary>
/// Cash taken while the server cannot be reached (R20.4). Numbers come from blocks the server reserved for this device and
/// shift, so a printed offline receipt keeps its number when it is posted later. Each payment carries its idempotency key
/// and collection time; sending is safe to repeat. Payments the server refuses are kept for the accountant, never dropped.
/// </summary>
public sealed class OfflineCashBook
{
    private sealed record Block(Guid ShiftId, string Prefix, long Next, long To);

    private sealed record State(string DeviceId, List<Block> Blocks, List<OfflinePayment> Queue, List<OfflineFailure> Failures);

    private static readonly JsonSerializerOptions Json = new(JsonSerializerDefaults.Web);
    private readonly ISecureStore _store;
    private readonly SemaphoreSlim _sync = new(1, 1);
    private State _state;

    public OfflineCashBook(ISecureStore store)
    {
        _store = store;
        var saved = store.Read();
        _state = saved is null
            ? new State(Guid.NewGuid().ToString("N"), [], [], [])
            : JsonSerializer.Deserialize<State>(saved, Json) ?? throw new InvalidDataException("The offline cash book is unreadable.");
        if (saved is null) Save();
    }

    /// <summary>Identifies this PC to the server when reserving numbers.</summary>
    public string DeviceId => _state.DeviceId;

    public IReadOnlyList<OfflinePayment> Pending => _state.Queue;
    public IReadOnlyList<OfflineFailure> Failures => _state.Failures;

    public long Remaining(Guid shiftId) => _state.Blocks.Where(b => b.ShiftId == shiftId).Sum(b => b.To - b.Next + 1);

    public void AddBlock(Guid shiftId, ReceiptBlock block)
    {
        if (block.To < block.From) throw new ArgumentException("Empty block.", nameof(block));
        _state.Blocks.Add(new Block(shiftId, block.Prefix, block.From, block.To));
        Save();
    }

    /// <summary>Takes the next reserved number and queues the payment in one save; null when no number is left.</summary>
    /// <remarks>
    /// Pass the idempotency key of the online attempt that failed: if that attempt did reach the server, sending this
    /// payment later replays the first one instead of collecting twice (and the different receipt number is reported).
    /// </remarks>
    public OfflinePayment? Record(string idempotencyKey, Guid shiftId, Guid studentId, string studentName, Money amount, DateTimeOffset collectedAt)
    {
        var index = _state.Blocks.FindIndex(b => b.ShiftId == shiftId && b.Next <= b.To);
        if (index < 0) return null;
        var block = _state.Blocks[index];
        var number = block.Prefix + block.Next.ToString("000000", System.Globalization.CultureInfo.InvariantCulture);
        var payment = new OfflinePayment(idempotencyKey, shiftId, studentId, studentName, amount, number, collectedAt);
        if (block.Next == block.To) _state.Blocks.RemoveAt(index);
        else _state.Blocks[index] = block with { Next = block.Next + 1 };
        _state.Queue.Add(payment);
        Save();
        return payment;
    }

    /// <summary>Sends queued payments oldest first. Stops at the first network failure and keeps the rest for later.</summary>
    public async Task<SyncResult> SyncAsync(TaallamApi api, CancellationToken ct = default)
    {
        await _sync.WaitAsync(ct);
        try
        {
            int sent = 0, failed = 0;
            while (_state.Queue.Count > 0)
            {
                var p = _state.Queue[0];
                try
                {
                    var posted = await api.RecordPaymentAsync(
                        new PaymentWrite(p.StudentId, "CASH", p.Amount, p.ShiftId, OfflineReceiptNumber: p.ReceiptNumber, CollectedAt: p.CollectedAt),
                        p.IdempotencyKey, ct);
                    if (posted.ReceiptNumber is { } number && number != p.ReceiptNumber)
                    {
                        // The "failed" online attempt had in fact been posted; the payer holds a slip with another number.
                        _state.Failures.Add(new OfflineFailure(p, "receipt-number-replaced"));
                        failed++;
                    }
                    else
                    {
                        sent++;
                    }
                }
                catch (HttpRequestException)
                {
                    break;
                }
                catch (ApiException e) when (e.Status != System.Net.HttpStatusCode.Unauthorized && (int)e.Status < 500)
                {
                    _state.Failures.Add(new OfflineFailure(p, e.Code));
                    failed++;
                }
                _state.Queue.RemoveAt(0);
                Save();
            }
            return new SyncResult(sent, failed, _state.Queue.Count);
        }
        finally
        {
            _sync.Release();
        }
    }

    /// <summary>Unused numbers of a closed shift cannot be used any more; drop them.</summary>
    public void ReleaseShift(Guid shiftId)
    {
        if (_state.Blocks.RemoveAll(b => b.ShiftId == shiftId) > 0) Save();
    }

    private void Save() => _store.Write(JsonSerializer.SerializeToUtf8Bytes(_state, Json));
}
