using System.Collections.ObjectModel;
using CommunityToolkit.Mvvm.ComponentModel;
using CommunityToolkit.Mvvm.Input;
using Taallam.Desktop.Core.Api;
using Taallam.Desktop.Core.Devices;
using Taallam.Desktop.Core.Localization;

namespace Taallam.Desktop.Core.ViewModels;

/// <summary>A checkable entry (an exam, a document kind, a class or a room); views bind to this non-generic part.</summary>
public partial class PickItem(string label, string? detail) : ObservableObject
{
    public string Label { get; } = label;
    public string? Detail { get; } = detail;
    [ObservableProperty] private bool _isSelected;
}

public sealed class PickItem<T>(T value, string label, string? detail = null) : PickItem(label, detail)
{
    public T Value { get; } = value;
}

public enum PrintState { Waiting, Rendering, Done, Failed, Skipped }

/// <summary>One exam × document in the batch, with its progress.</summary>
public sealed partial class PrintTaskRow(ExamSummary exam, string document, string examTitle, string documentLabel) : ObservableObject
{
    public ExamSummary Exam { get; } = exam;
    public string Document { get; } = document;
    public string ExamTitle { get; } = examTitle;
    public string DocumentLabel { get; } = documentLabel;
    [ObservableProperty] private PrintState _state = PrintState.Waiting;
    [ObservableProperty] private int _progress;
    [ObservableProperty] private string _message = "";
}

/// <summary>
/// Batch printing of approved exams (Step 6.7): choose exams, documents, classes and exam rooms, then every exam ×
/// document is rendered on the server one after the other, downloaded and handed to the system viewer for printing.
/// A failed document does not stop the batch and can be retried; bubble sheets and seating use, per exam, only the
/// chosen classes of that exam's grade.
/// </summary>
public sealed partial class ExamPrintingViewModel : ObservableObject
{
    public static readonly string[] DocumentKinds = ["EXAM", "ANSWER_KEY", "RUBRIC", "BUBBLE_SHEETS", "SEATING_PLAN", "HALL_LIST"];
    private static readonly HashSet<string> NeedsClasses = ["BUBBLE_SHEETS", "SEATING_PLAN", "HALL_LIST"];
    private static readonly HashSet<string> NeedsRooms = ["SEATING_PLAN", "HALL_LIST"];

    private readonly TaallamApi _api;
    private readonly IDocumentOpener _opener;
    private readonly Func<TimeSpan, CancellationToken, Task> _delay;
    private readonly TimeSpan _pollEvery;
    private readonly TimeSpan _jobTimeout;
    private readonly Dictionary<Guid, Guid> _gradeOfClass = [];
    private CancellationTokenSource? _cts;

    public ExamPrintingViewModel(TaallamApi api, Localizer localizer, IDocumentOpener opener, Func<TimeSpan, CancellationToken, Task>? delay = null,
        TimeSpan? pollEvery = null, TimeSpan? jobTimeout = null)
    {
        _api = api;
        _opener = opener;
        _delay = delay ?? ((d, ct) => Task.Delay(d, ct));
        _pollEvery = pollEvery ?? TimeSpan.FromSeconds(1);
        _jobTimeout = jobTimeout ?? TimeSpan.FromMinutes(5);
        L = localizer;
        foreach (var d in DocumentKinds) Documents.Add(new PickItem<string>(d, L[$"Print.Doc.{d}"]) { IsSelected = d == "EXAM" });
    }

    public Localizer L { get; }
    public ObservableCollection<PickItem<ExamSummary>> Exams { get; } = [];
    public ObservableCollection<PickItem<string>> Documents { get; } = [];
    public ObservableCollection<PickItem<Guid>> Classes { get; } = [];
    public ObservableCollection<PickItem<Guid>> Rooms { get; } = [];
    public ObservableCollection<PrintTaskRow> Queue { get; } = [];

    [ObservableProperty] private bool _mixClasses = true;
    [ObservableProperty] private int _blankSheets;
    [ObservableProperty] private bool _busy;
    [ObservableProperty] private string? _status;
    [ObservableProperty] private string? _error;

    [RelayCommand]
    public async Task LoadAsync()
    {
        Error = await Guard.RunAsync(L, async () =>
        {
            var lang = L.Language;
            Exams.Clear();
            foreach (var e in (await _api.GetExamsAsync("APPROVED")).Items.OrderBy(e => e.HeldOn ?? DateOnly.MaxValue))
            {
                var when = e.HeldOn is { } d ? " · " + d.ToString("d", L.Culture) : "";
                Exams.Add(new PickItem<ExamSummary>(e, e.Title.Resolve(lang), L.Format("Print.ExamInfo", e.QuestionCount, e.VariantCount) + when));
            }
            Classes.Clear();
            Rooms.Clear();
            _gradeOfClass.Clear();
            var branch = (await _api.GetBranchesAsync()).FirstOrDefault();
            if (branch is null) return;
            var years = await _api.GetYearsAsync(branch.Id);
            var year = years.FirstOrDefault(y => y.Status == "ACTIVE") ?? years.OrderByDescending(y => y.StartsOn).FirstOrDefault();
            if (year is not null)
            {
                foreach (var c in (await _api.GetClassesAsync(year.Id)).OrderBy(c => c.Code, StringComparer.Ordinal))
                {
                    _gradeOfClass[c.Id] = c.GradeNodeId;
                    Classes.Add(new PickItem<Guid>(c.Id, c.Name.Resolve(lang)));
                }
            }
            foreach (var r in (await _api.GetRoomsAsync(branch.Id)).OrderBy(r => r.Code, StringComparer.Ordinal))
            {
                Rooms.Add(new PickItem<Guid>(r.Id, r.Name.Resolve(lang), r.Capacity is { } cap ? L.Format("Print.Seats", cap) : L["Print.NoCapacity"]));
            }
        });
    }

    /// <summary>Queues every selected exam × document and prints them in order.</summary>
    [RelayCommand]
    private async Task PrintAsync()
    {
        var exams = Exams.Where(e => e.IsSelected).ToList();
        var docs = Documents.Where(d => d.IsSelected).ToList();
        if (exams.Count == 0 || docs.Count == 0)
        {
            Error = L["Print.ChooseSomething"];
            return;
        }
        Queue.Clear();
        foreach (var e in exams)
        {
            foreach (var d in docs) Queue.Add(new PrintTaskRow(e.Value, d.Value, e.Label, d.Label));
        }
        await RunAsync(Queue.ToList());
    }

    [RelayCommand]
    private Task RetryFailedAsync() => RunAsync(Queue.Where(r => r.State == PrintState.Failed).ToList());

    [RelayCommand]
    private void Cancel() => _cts?.Cancel();

    private async Task RunAsync(List<PrintTaskRow> rows)
    {
        if (Busy || rows.Count == 0) return;
        Busy = true;
        Error = null;
        _cts = new CancellationTokenSource();
        var ct = _cts.Token;
        try
        {
            foreach (var row in rows)
            {
                if (ct.IsCancellationRequested)
                {
                    row.State = PrintState.Skipped;
                    row.Message = L["Print.Cancelled"];
                    continue;
                }
                await PrintOneAsync(row, ct);
            }
        }
        finally
        {
            Busy = false;
            _cts.Dispose();
            _cts = null;
        }
        var done = rows.Count(r => r.State == PrintState.Done);
        var failed = rows.Count(r => r.State == PrintState.Failed);
        Status = L.Format("Print.Summary", done, rows.Count) + (failed > 0 ? " · " + L.Format("Print.FailedN", failed) : "");
    }

    private async Task PrintOneAsync(PrintTaskRow row, CancellationToken ct)
    {
        var request = RequestFor(row, out var problem);
        if (request is null)
        {
            row.State = PrintState.Skipped;
            row.Message = problem!;
            return;
        }
        row.State = PrintState.Rendering;
        row.Progress = 0;
        row.Message = L["Print.Rendering"];
        try
        {
            var job = await _api.PrintExamAsync(row.Exam.Id, request, ct);
            var waited = TimeSpan.Zero;
            while (!job.IsFinished)
            {
                if (waited >= _jobTimeout) throw new TimeoutException();
                await _delay(_pollEvery, ct);
                waited += _pollEvery;
                job = await _api.GetJobAsync(job.Id, ct);
                row.Progress = job.Progress;
            }
            if (job.Status != "SUCCEEDED" || job.ResultFileId is not { } fileId)
            {
                row.State = PrintState.Failed;
                row.Message = L.Get($"Error.{job.ErrorCode}", L["Error.unknown"]);
                return;
            }
            var file = await _api.GetFileAsync(fileId, ct);
            if (file.DownloadUrl is null) throw new ApiException(System.Net.HttpStatusCode.NotFound, "not-found", null);
            var bytes = await _api.DownloadAsync(file.DownloadUrl, ct);
            await _opener.OpenAsync(bytes, file.FileName, ct);
            row.Progress = 100;
            row.State = PrintState.Done;
            row.Message = L["Print.Sent"];
        }
        catch (OperationCanceledException)
        {
            row.State = PrintState.Skipped;
            row.Message = L["Print.Cancelled"];
        }
        catch (TimeoutException)
        {
            row.State = PrintState.Failed;
            row.Message = L["Print.TimedOut"];
        }
        catch (Exception e) when (e is ApiException or HttpRequestException)
        {
            row.State = PrintState.Failed;
            row.Message = e is ApiException a ? L.Get($"Error.{a.Code}", a.Detail ?? L["Error.unknown"]) : L["Error.network"];
        }
    }

    /// <summary>The request for one row, or null with the reason when the row cannot be printed with the current choices.</summary>
    internal ExamPrintRequest? RequestFor(PrintTaskRow row, out string? problem)
    {
        problem = null;
        var classIds = Classes.Where(c => c.IsSelected && _gradeOfClass.GetValueOrDefault(c.Value) == row.Exam.GradeNodeId).Select(c => c.Value).ToList();
        var roomIds = Rooms.Where(r => r.IsSelected).Select(r => r.Value).ToList();
        var blank = row.Document == "BUBBLE_SHEETS" ? Math.Max(0, BlankSheets) : 0;
        if (NeedsClasses.Contains(row.Document) && classIds.Count == 0 && blank == 0)
        {
            problem = L["Print.NeedsClasses"];
            return null;
        }
        if (NeedsRooms.Contains(row.Document) && roomIds.Count == 0)
        {
            problem = L["Print.NeedsRooms"];
            return null;
        }
        return new ExamPrintRequest(
            row.Document, "PDF", [],
            NeedsClasses.Contains(row.Document) ? classIds : [],
            NeedsRooms.Contains(row.Document) ? roomIds : [],
            MixClasses, blank);
    }
}
