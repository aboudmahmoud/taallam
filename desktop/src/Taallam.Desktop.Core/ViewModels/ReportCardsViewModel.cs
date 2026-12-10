using System.Collections.ObjectModel;
using CommunityToolkit.Mvvm.ComponentModel;
using CommunityToolkit.Mvvm.Input;
using Taallam.Desktop.Core.Api;
using Taallam.Desktop.Core.Devices;
using Taallam.Desktop.Core.Localization;

namespace Taallam.Desktop.Core.ViewModels;

/// <summary>One class in the print run, with its progress.</summary>
public sealed partial class ReportCardRow(Guid classId, string className) : ObservableObject
{
    public Guid ClassId { get; } = classId;
    public string ClassName { get; } = className;
    [ObservableProperty] private PrintState _state = PrintState.Waiting;
    [ObservableProperty] private string _message = "";
}

public sealed record PeriodChoice(GradingPeriod Period, string Label);

/// <summary>
/// Report card printing (Step 7.10): choose a grading period and classes; optionally issue the cards first (a server job,
/// polled to the end), then each class is fetched as one PDF — the latest revision of every student's card, in name
/// order — and handed to the system viewer for printing. A failed class does not stop the run and can be retried.
/// </summary>
public sealed partial class ReportCardsViewModel : ObservableObject
{
    private readonly TaallamApi _api;
    private readonly IDocumentOpener _opener;
    private readonly Func<TimeSpan, CancellationToken, Task> _delay;
    private readonly TimeSpan _pollEvery;
    private readonly TimeSpan _jobTimeout;
    private CancellationTokenSource? _cts;

    public ReportCardsViewModel(TaallamApi api, Localizer localizer, IDocumentOpener opener, bool canIssue,
        Func<TimeSpan, CancellationToken, Task>? delay = null, TimeSpan? pollEvery = null, TimeSpan? jobTimeout = null)
    {
        _api = api;
        _opener = opener;
        _delay = delay ?? ((d, ct) => Task.Delay(d, ct));
        _pollEvery = pollEvery ?? TimeSpan.FromSeconds(1);
        _jobTimeout = jobTimeout ?? TimeSpan.FromMinutes(10);
        L = localizer;
        CanIssue = canIssue;
        _issueFirst = canIssue;
    }

    public Localizer L { get; }
    public bool CanIssue { get; }
    public ObservableCollection<PeriodChoice> Periods { get; } = [];
    public ObservableCollection<PickItem<Guid>> Classes { get; } = [];
    public ObservableCollection<ReportCardRow> Queue { get; } = [];

    [ObservableProperty] private PeriodChoice? _period;
    [ObservableProperty] private bool _issueFirst;
    [ObservableProperty] private bool _english;
    [ObservableProperty] private int _issueProgress;
    [ObservableProperty] private bool _busy;
    [ObservableProperty] private string? _status;
    [ObservableProperty] private string? _error;

    [RelayCommand]
    public async Task LoadAsync()
    {
        Error = await Guard.RunAsync(L, async () =>
        {
            var lang = L.Language;
            Periods.Clear();
            Classes.Clear();
            var branch = (await _api.GetBranchesAsync()).FirstOrDefault();
            if (branch is null) return;
            var years = await _api.GetYearsAsync(branch.Id);
            var year = years.FirstOrDefault(y => y.Status == "ACTIVE") ?? years.OrderByDescending(y => y.StartsOn).FirstOrDefault();
            if (year is null) return;
            foreach (var p in (await _api.GetGradingPeriodsAsync(year.Id)).OrderBy(p => p.StartsOn))
            {
                Periods.Add(new PeriodChoice(p, $"{p.Name.Resolve(lang)} · {p.StartsOn.ToString("d", L.Culture)} – {p.EndsOn.ToString("d", L.Culture)}"));
            }
            var today = DateOnly.FromDateTime(DateTime.Today);
            Period = Periods.LastOrDefault(p => p.Period.StartsOn <= today) ?? Periods.FirstOrDefault();
            foreach (var c in (await _api.GetClassesAsync(year.Id)).OrderBy(c => c.Code, StringComparer.Ordinal))
            {
                Classes.Add(new PickItem<Guid>(c.Id, c.Name.Resolve(lang)));
            }
        });
    }

    [RelayCommand]
    private async Task PrintAsync()
    {
        var chosen = Classes.Where(c => c.IsSelected).ToList();
        if (Period is null || chosen.Count == 0)
        {
            Error = L["Cards.ChooseSomething"];
            return;
        }
        Queue.Clear();
        foreach (var c in chosen) Queue.Add(new ReportCardRow(c.Value, c.Label));
        await RunAsync(Queue.ToList(), IssueFirst && CanIssue);
    }

    [RelayCommand]
    private Task RetryFailedAsync() => RunAsync(Queue.Where(r => r.State == PrintState.Failed).ToList(), issue: false);

    [RelayCommand]
    private void Cancel() => _cts?.Cancel();

    private async Task RunAsync(List<ReportCardRow> rows, bool issue)
    {
        if (Busy || rows.Count == 0 || Period is null) return;
        Busy = true;
        Error = null;
        Status = null;
        _cts = new CancellationTokenSource();
        var ct = _cts.Token;
        var period = Period.Period;
        try
        {
            if (issue && !await IssueAsync(period.Id, rows.Select(r => r.ClassId).ToList(), ct))
            {
                foreach (var r in rows)
                {
                    r.State = PrintState.Skipped;
                    r.Message = L["Cards.NotIssued"];
                }
                return;
            }
            foreach (var row in rows)
            {
                if (ct.IsCancellationRequested)
                {
                    row.State = PrintState.Skipped;
                    row.Message = L["Print.Cancelled"];
                    continue;
                }
                await PrintClassAsync(row, period.Id, ct);
            }
            var done = rows.Count(r => r.State == PrintState.Done);
            var failed = rows.Count(r => r.State == PrintState.Failed);
            Status = L.Format("Print.Summary", done, rows.Count) + (failed > 0 ? " · " + L.Format("Print.FailedN", failed) : "");
        }
        finally
        {
            Busy = false;
            _cts.Dispose();
            _cts = null;
        }
    }

    /// <summary>Issues a new revision of the period's report cards for the classes; true when the job succeeded.</summary>
    private async Task<bool> IssueAsync(Guid periodId, List<Guid> classIds, CancellationToken ct)
    {
        IssueProgress = 0;
        try
        {
            var job = await _api.GenerateReportCardsAsync(new ReportCardRequest(periodId, classIds, English ? "en" : "ar"), ct);
            var waited = TimeSpan.Zero;
            while (!job.IsFinished)
            {
                if (waited >= _jobTimeout) throw new TimeoutException();
                await _delay(_pollEvery, ct);
                waited += _pollEvery;
                job = await _api.GetJobAsync(job.Id, ct);
                IssueProgress = job.Progress;
            }
            if (job.Status == "SUCCEEDED")
            {
                IssueProgress = 100;
                return true;
            }
            Error = L.Get($"Error.{job.ErrorCode}", L["Error.unknown"]);
        }
        catch (OperationCanceledException)
        {
            Error = L["Print.Cancelled"];
        }
        catch (TimeoutException)
        {
            Error = L["Print.TimedOut"];
        }
        catch (ApiException e)
        {
            Error = L.Get($"Error.{e.Code}", e.Detail ?? L["Error.unknown"]);
        }
        catch (HttpRequestException)
        {
            Error = L["Error.network"];
        }
        return false;
    }

    private async Task PrintClassAsync(ReportCardRow row, Guid periodId, CancellationToken ct)
    {
        row.State = PrintState.Rendering;
        row.Message = L["Print.Rendering"];
        try
        {
            var pdf = await _api.GetClassReportCardsPdfAsync(periodId, row.ClassId, ct);
            await _opener.OpenAsync(pdf, $"{L["Cards.FilePrefix"]}-{row.ClassName}.pdf", ct);
            row.State = PrintState.Done;
            row.Message = L["Print.Sent"];
        }
        catch (OperationCanceledException)
        {
            row.State = PrintState.Skipped;
            row.Message = L["Print.Cancelled"];
        }
        catch (Exception e) when (e is ApiException or HttpRequestException)
        {
            row.State = PrintState.Failed;
            row.Message = e is ApiException a ? L.Get($"Error.{a.Code}", a.Detail ?? L["Error.unknown"]) : L["Error.network"];
        }
    }
}
