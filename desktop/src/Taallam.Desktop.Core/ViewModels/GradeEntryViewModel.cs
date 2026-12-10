using System.Collections.ObjectModel;
using System.Globalization;
using CommunityToolkit.Mvvm.ComponentModel;
using CommunityToolkit.Mvvm.Input;
using Taallam.Desktop.Core.Api;
using Taallam.Desktop.Core.Localization;

namespace Taallam.Desktop.Core.ViewModels;

/// <summary>One student's line in the grid. <see cref="Text"/> is what the teacher typed; the server row is kept to detect changes.</summary>
public sealed partial class MarkCell : ObservableObject
{
    private readonly GradeEntryViewModel _owner;

    internal MarkCell(GradeEntryViewModel owner, MarkRow row, string name)
    {
        _owner = owner;
        Row = row;
        StudentName = name;
        _text = GradeEntryViewModel.Display(row.Value, row.Special, owner.L);
        _comment = row.Comment ?? "";
    }

    internal MarkRow Row { get; set; }
    public string StudentName { get; }
    public string? StudentCode => Row.Student.StudentCode;

    [ObservableProperty] private string _text;
    [ObservableProperty] private string _comment;
    [ObservableProperty] private string? _problem;
    /// <summary>Someone else changed this mark while it was being edited here; the other value is shown in <see cref="Problem"/>.</summary>
    [ObservableProperty] private bool _conflict;

    public bool IsChanged => !_owner.SameAsServer(this);

    partial void OnTextChanged(string value) => _owner.CellEdited(this);
    partial void OnCommentChanged(string value) => _owner.CellEdited(this);
}

public sealed record AssessmentChoice(Assessment Assessment, string Label);

/// <summary>
/// Bulk grade entry (Step 7.10): the teacher picks an assessment, types or pastes a column of marks (from a spreadsheet:
/// one mark per line, tab-separated columns take the first), and saves only the changed rows with the sheet's ETag. The
/// server refuses the save if someone else saved meanwhile; the grid then reloads, keeps the teacher's own edits where the
/// other person did not touch the same student, and flags the rest. Arabic-Indic digits, the Arabic decimal point and the
/// special marks (absent, excused, cheating) are understood in both languages.
/// </summary>
public sealed partial class GradeEntryViewModel : ObservableObject
{
    private static readonly HashSet<string> Editable = ["DRAFT", "RETURNED"];
    private readonly TaallamApi _api;
    private MarkSheet? _sheet;

    public GradeEntryViewModel(TaallamApi api, Localizer localizer)
    {
        _api = api;
        L = localizer;
    }

    public Localizer L { get; }
    public ObservableCollection<AssessmentChoice> Assessments { get; } = [];
    public ObservableCollection<MarkCell> Cells { get; } = [];

    [ObservableProperty] private AssessmentChoice? _selected;
    [ObservableProperty] private bool _busy;
    [ObservableProperty] private bool _canEdit;
    [ObservableProperty] private string? _sheetStatus;
    [ObservableProperty] private string? _summary;
    [ObservableProperty] private int _changedCount;
    [ObservableProperty] private string? _status;
    [ObservableProperty] private string? _error;
    /// <summary>A column copied from a spreadsheet, filled in from <see cref="SelectedCell"/> (or the first row) by <see cref="FillPastedCommand"/>.</summary>
    [ObservableProperty] private string _pasteText = "";
    [ObservableProperty] private MarkCell? _selectedCell;

    public decimal MaxMarks => _sheet?.Assessment.MaxMarks ?? 0;

    public string SaveLabel => L.Format("Grades.Save", ChangedCount);

    partial void OnChangedCountChanged(int value) => OnPropertyChanged(nameof(SaveLabel));

    [RelayCommand]
    public async Task LoadAsync()
    {
        Error = await Guard.RunAsync(L, async () =>
        {
            var lang = L.Language;
            var keep = Selected?.Assessment.Id;
            Assessments.Clear();
            foreach (var a in (await _api.GetAssessmentsAsync()).OrderByDescending(a => a.HeldOn ?? DateOnly.MinValue))
            {
                var when = a.HeldOn is { } d ? " · " + d.ToString("d", L.Culture) : "";
                Assessments.Add(new AssessmentChoice(a, $"{a.Title.Resolve(lang)} ({L.Get($"Grades.Status.{a.BatchStatus}", a.BatchStatus ?? "")}){when}"));
            }
            Selected = Assessments.FirstOrDefault(a => a.Assessment.Id == keep);
        });
    }

    partial void OnSelectedChanged(AssessmentChoice? value)
    {
        if (value is not null) _ = OpenAsync(value.Assessment.Id);
    }

    public async Task OpenAsync(Guid assessmentId)
    {
        Busy = true;
        Status = null;
        Error = await Guard.RunAsync(L, async () => Show(await _api.GetMarkSheetAsync(assessmentId)));
        Busy = false;
    }

    private void Show(MarkSheet sheet, IReadOnlyDictionary<Guid, (string Text, string Comment, MarkRow Base)>? pending = null)
    {
        _sheet = sheet;
        var lang = L.Language;
        Cells.Clear();
        foreach (var row in sheet.Rows.OrderBy(r => r.Student.FullName.Resolve(lang), StringComparer.Create(L.Culture, true)))
        {
            var cell = new MarkCell(this, row, row.Student.FullName.Resolve(lang));
            if (pending is not null && pending.TryGetValue(row.Student.Id, out var mine))
            {
                if (row.Version == mine.Base.Version)
                {
                    cell.Text = mine.Text; // nobody else touched this student: keep the teacher's edit
                    cell.Comment = mine.Comment;
                }
                else
                {
                    cell.Conflict = true;
                    cell.Problem = L.Format("Grades.ChangedElsewhere", mine.Text);
                }
            }
            Cells.Add(cell);
        }
        CanEdit = Editable.Contains(sheet.Status);
        SheetStatus = L.Get($"Grades.Status.{sheet.Status}", sheet.Status);
        OnPropertyChanged(nameof(MaxMarks));
        Recount();
    }

    internal void CellEdited(MarkCell cell)
    {
        if (_sheet is null) return;
        cell.Problem = Parse(cell.Text, out var value, out _) ? (value > MaxMarks ? L.Format("Grades.OverMax", Num(MaxMarks)) : null) : L["Grades.NotAMark"];
        if (cell.Problem is null) cell.Conflict = false;
        Recount();
    }

    internal bool SameAsServer(MarkCell c) =>
        Parse(c.Text, out var v, out var s) && v == c.Row.Value && s == c.Row.Special && c.Comment.Trim() == (c.Row.Comment ?? "");

    private void Recount()
    {
        ChangedCount = Cells.Count(c => c.IsChanged);
        var values = Cells.Select(c => Parse(c.Text, out var v, out _) ? v : null).OfType<decimal>().ToList();
        Summary = values.Count == 0 || MaxMarks == 0
            ? L.Format("Grades.Entered", 0, Cells.Count)
            : L.Format("Grades.Entered", Cells.Count(c => c.Text.Trim().Length > 0), Cells.Count) + " · " +
              L.Format("Grades.Stats", Num(values.Average()), Num(values.Min()), Num(values.Max()), Num(100m * values.Count(v => v * 2 >= MaxMarks) / values.Count));
    }

    /// <summary>
    /// Fills the grid from pasted text, starting at <paramref name="start"/>: one mark per line; with tab-separated
    /// columns the first one is the mark. Lines beyond the last student are ignored. Returns how many cells were filled.
    /// </summary>
    public int Paste(string text, int start)
    {
        if (!CanEdit || start < 0) return 0;
        var lines = text.Replace("\r\n", "\n").Replace('\r', '\n').TrimEnd('\n').Split('\n');
        var filled = 0;
        for (var i = 0; i < lines.Length && start + i < Cells.Count; i++)
        {
            Cells[start + i].Text = lines[i].Split('\t')[0].Trim();
            filled++;
        }
        Status = L.Format("Grades.Pasted", filled);
        return filled;
    }

    [RelayCommand]
    private void FillPasted()
    {
        var start = SelectedCell is null ? 0 : Math.Max(0, Cells.IndexOf(SelectedCell));
        if (Paste(PasteText, start) > 0) PasteText = "";
    }

    [RelayCommand]
    public async Task SaveAsync()
    {
        if (_sheet is null || !CanEdit || Busy) return;
        var changed = Cells.Where(c => c.IsChanged).ToList();
        if (changed.Count == 0)
        {
            Status = L["Grades.NothingChanged"];
            return;
        }
        if (changed.Any(c => c.Problem is not null && !c.Conflict))
        {
            Error = L["Grades.FixFirst"];
            return;
        }
        var writes = changed.Select(c =>
        {
            Parse(c.Text, out var v, out var s);
            return new MarkWrite(c.Row.Student.Id, v, s, c.Comment.Trim().Length == 0 ? null : c.Comment.Trim(), c.Row.MarkId is null ? null : c.Row.Version);
        }).ToList();
        Busy = true;
        Error = null;
        try
        {
            Show(await _api.SaveMarksAsync(_sheet.Assessment.Id, writes, _sheet.Etag ?? "\"0\""));
            Status = L.Format("Grades.Saved", writes.Count);
        }
        catch (ApiException e) when (e.Code is "stale-version" or "mark-conflict")
        {
            // Someone saved meanwhile: reload and keep this teacher's edits wherever they do not collide.
            var pending = changed.ToDictionary(c => c.Row.Student.Id, c => (c.Text, c.Comment, c.Row));
            var reloaded = await Guard.RunAsync(L, async () => Show(await _api.GetMarkSheetAsync(_sheet.Assessment.Id), pending));
            Error = reloaded ?? L["Grades.Conflict"];
        }
        catch (ApiException e)
        {
            Error = L.Get($"Error.{e.Code}", e.Detail ?? L["Error.unknown"]);
        }
        catch (HttpRequestException)
        {
            Error = L["Error.network"]; // nothing was written; the grid keeps every edit for another try
        }
        finally
        {
            Busy = false;
        }
    }

    /// <summary>Sends the marks for review (saving pending edits first).</summary>
    [RelayCommand]
    private async Task SubmitAsync()
    {
        if (_sheet is null || !CanEdit) return;
        if (ChangedCount > 0) await SaveAsync();
        if (ChangedCount > 0 || Error is not null) return;
        Busy = true;
        Error = await Guard.RunAsync(L, async () =>
        {
            await _api.WorkflowAsync(_sheet.Assessment.Id, "SUBMIT");
            Show(await _api.GetMarkSheetAsync(_sheet.Assessment.Id));
            Status = L["Grades.Submitted"];
        });
        Busy = false;
    }

    // ── parsing and display ──

    private static readonly Dictionary<string, string> Specials = new(StringComparer.OrdinalIgnoreCase)
    {
        ["ABS"] = "ABS", ["غ"] = "ABS", ["غائب"] = "ABS",
        ["EXC"] = "EXC", ["ع"] = "EXC", ["معذور"] = "EXC",
        ["CHEAT"] = "CHEAT", ["غش"] = "CHEAT",
    };

    /// <summary>Reads a typed mark: empty, a number (Latin or Arabic-Indic digits, "." "," or "٫"), or a special mark.</summary>
    public static bool Parse(string? text, out decimal? value, out string? special)
    {
        value = null;
        special = null;
        var t = (text ?? "").Trim();
        if (t.Length == 0) return true;
        if (Specials.TryGetValue(t, out var s))
        {
            special = s;
            return true;
        }
        var latin = new string(t.Select(c => c switch
        {
            >= '٠' and <= '٩' => (char)('0' + (c - '٠')),
            >= '۰' and <= '۹' => (char)('0' + (c - '۰')),
            '٫' or ',' => '.',
            _ => c,
        }).ToArray());
        if (!decimal.TryParse(latin, NumberStyles.AllowDecimalPoint, CultureInfo.InvariantCulture, out var v) || decimal.Round(v, 2) != v) return false;
        value = v;
        return true;
    }

    internal static string Display(decimal? value, string? special, Localizer l) =>
        special is not null ? l.Get($"Grades.Special.{special}", special) : value is { } v ? Num(v) : "";

    private static string Num(decimal v) => v.ToString("0.##", CultureInfo.InvariantCulture);
}
