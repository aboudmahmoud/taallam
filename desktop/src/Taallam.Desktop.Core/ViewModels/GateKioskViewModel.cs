using System.Collections.ObjectModel;
using System.Net.Http;
using CommunityToolkit.Mvvm.ComponentModel;
using CommunityToolkit.Mvvm.Input;
using Taallam.Desktop.Core.Api;
using Taallam.Desktop.Core.Localization;

namespace Taallam.Desktop.Core.ViewModels;

public enum ScanKind { Ok, Late, Queued, Repeated, Invalid }

public sealed record ScanRow(string Time, string Name, string Result, ScanKind Kind);

/// <summary>
/// The gate kiosk (R9.3): a USB or Bluetooth barcode scanner types the card's QR text followed by Enter into the scan
/// box. Each scan is sent with the time it was read; without a connection it is kept and sent later with that same time,
/// so arrivals are not marked late because the network was down. A card read twice within a short window counts once.
/// </summary>
public sealed partial class GateKioskViewModel(TaallamApi api, Localizer localizer, TimeProvider clock, bool canLookUpStudents) : ObservableObject
{
    private static readonly TimeSpan RepeatWindow = TimeSpan.FromSeconds(30);
    private readonly Dictionary<string, DateTimeOffset> _lastSeen = new();
    private readonly Dictionary<Guid, string> _names = new();
    private readonly List<ScanRequest> _pending = [];

    public Localizer L { get; } = localizer;

    public ObservableCollection<ScanRow> Recent { get; } = [];

    [ObservableProperty] private string _input = "";
    [ObservableProperty] private bool _departure;
    [ObservableProperty]
    [NotifyPropertyChangedFor(nameof(HasPending), nameof(PendingText))]
    private int _pendingCount;

    public bool HasPending => PendingCount > 0;
    public string PendingText => L.Format("Gate.Pending", PendingCount);

    [ObservableProperty] private ScanRow? _last;

    [RelayCommand]
    private async Task ScanAsync()
    {
        var payload = Input.Trim();
        Input = "";
        if (payload.Length == 0) return;
        var now = clock.GetUtcNow();
        var key = $"{(Departure ? "OUT" : "IN")}|{payload}";
        if (_lastSeen.TryGetValue(key, out var seen) && now - seen < RepeatWindow)
        {
            Show(new ScanRow(Time(now), "", L["Gate.Repeated"], ScanKind.Repeated));
            return;
        }
        _lastSeen[key] = now;
        var scan = new ScanRequest(payload, now, Departure ? "OUT" : "IN");
        await SendAsync(scan, now);
    }

    /// <summary>Sends the scans kept while offline, oldest first; stops at the first that still cannot be sent.</summary>
    [RelayCommand]
    private async Task RetryAsync()
    {
        while (_pending.Count > 0)
        {
            var scan = _pending[0];
            try
            {
                var record = await api.ScanAsync(scan);
                _pending.RemoveAt(0);
                Show(await RowAsync(record, scan.ScannedAt));
            }
            catch (HttpRequestException)
            {
                break;
            }
            catch (ApiException e)
            {
                _pending.RemoveAt(0);
                Show(new ScanRow(Time(scan.ScannedAt), "", L.Get($"Error.{e.Code}", L["Error.unknown"]), ScanKind.Invalid));
            }
        }
        PendingCount = _pending.Count;
    }

    private async Task SendAsync(ScanRequest scan, DateTimeOffset at)
    {
        if (_pending.Count > 0) await RetryAsync();
        if (_pending.Count > 0)
        {
            Queue(scan, at);
            return;
        }
        try
        {
            Show(await RowAsync(await api.ScanAsync(scan), at));
        }
        catch (HttpRequestException)
        {
            Queue(scan, at);
        }
        catch (ApiException e)
        {
            Show(new ScanRow(Time(at), "", L.Get($"Error.{e.Code}", L["Error.unknown"]), ScanKind.Invalid));
        }
    }

    private void Queue(ScanRequest scan, DateTimeOffset at)
    {
        _pending.Add(scan);
        PendingCount = _pending.Count;
        Show(new ScanRow(Time(at), "", L["Gate.Queued"], ScanKind.Queued));
    }

    private async Task<ScanRow> RowAsync(AttendanceRecord record, DateTimeOffset at)
    {
        var name = await NameAsync(record.StudentId);
        var kind = record.Status == "LATE" ? ScanKind.Late : ScanKind.Ok;
        var result = record.Status == "LATE" && record.MinutesLate is > 0
            ? L.Format("Gate.LateBy", record.MinutesLate.Value)
            : L.Get($"Attendance.{record.Status}", record.Status);
        return new ScanRow(Time(at), name, result, kind);
    }

    private async Task<string> NameAsync(Guid studentId)
    {
        if (_names.TryGetValue(studentId, out var known)) return known;
        if (!canLookUpStudents) return "";
        try
        {
            var name = (await api.GetStudentAsync(studentId)).FullName.Resolve(L.Language);
            _names[studentId] = name;
            return name;
        }
        catch (Exception e) when (e is ApiException or HttpRequestException)
        {
            return "";
        }
    }

    private void Show(ScanRow row)
    {
        Last = row;
        Recent.Insert(0, row);
        while (Recent.Count > 50) Recent.RemoveAt(Recent.Count - 1);
    }

    private string Time(DateTimeOffset at) => at.ToLocalTime().ToString("HH:mm:ss", L.Culture);
}
