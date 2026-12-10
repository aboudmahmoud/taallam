using System.Net.Sockets;

namespace Taallam.Desktop.Core.Printing;

/// <summary>Sends raw ESC/POS bytes to the counter's thermal printer.</summary>
public interface IReceiptPrinter
{
    Task PrintAsync(byte[] escPos, CancellationToken ct = default);
}

/// <summary>
/// Builds the printer from the configured address: <c>tcp://host:9100</c> for a network printer, or a shared Windows
/// printer such as <c>\\localhost\Thermal</c> (shared with the "Generic / Text Only" driver, which passes bytes through).
/// </summary>
public static class ReceiptPrinters
{
    public static IReceiptPrinter? FromAddress(string? address)
    {
        if (string.IsNullOrWhiteSpace(address)) return null;
        var a = address.Trim();
        if (a.StartsWith("tcp://", StringComparison.OrdinalIgnoreCase) && Uri.TryCreate(a, UriKind.Absolute, out var uri))
            return new NetworkReceiptPrinter(uri.Host, uri.Port > 0 ? uri.Port : 9100);
        if (a.StartsWith(@"\\", StringComparison.Ordinal)) return new SharedReceiptPrinter(a);
        throw new ArgumentException($"Unsupported printer address '{a}'. Use tcp://host:9100 or \\\\computer\\share.", nameof(address));
    }
}

/// <summary>A printer listening for raw jobs on a TCP port (JetDirect / port 9100).</summary>
public sealed class NetworkReceiptPrinter(string host, int port) : IReceiptPrinter
{
    public async Task PrintAsync(byte[] escPos, CancellationToken ct = default)
    {
        using var timeout = CancellationTokenSource.CreateLinkedTokenSource(ct);
        timeout.CancelAfter(TimeSpan.FromSeconds(10));
        using var client = new TcpClient();
        await client.ConnectAsync(host, port, timeout.Token);
        await using var stream = client.GetStream();
        await stream.WriteAsync(escPos, timeout.Token);
        await stream.FlushAsync(timeout.Token);
    }
}

/// <summary>A printer shared by Windows; writing to its share path spools the bytes unchanged.</summary>
public sealed class SharedReceiptPrinter(string sharePath) : IReceiptPrinter
{
    public async Task PrintAsync(byte[] escPos, CancellationToken ct = default)
    {
        await using var stream = new FileStream(sharePath, FileMode.Open, FileAccess.Write, FileShare.ReadWrite);
        await stream.WriteAsync(escPos, ct);
    }
}
