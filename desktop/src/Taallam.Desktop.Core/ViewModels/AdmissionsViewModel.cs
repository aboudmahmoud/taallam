using System.Collections.ObjectModel;
using CommunityToolkit.Mvvm.ComponentModel;
using CommunityToolkit.Mvvm.Input;
using Taallam.Desktop.Core.Api;
using Taallam.Desktop.Core.Localization;

namespace Taallam.Desktop.Core.ViewModels;

public sealed record Choice(Guid Id, string Label);

public sealed record ApplicationRow(AdmissionApplication Application, string Number, string Applicant, string Grade, string Stage, string Phone);

/// <summary>
/// Admissions desk: register an application at the counter, move it through the stages, and enroll an accepted
/// applicant into a class (which creates the student and the parent account).
/// </summary>
public sealed partial class AdmissionsViewModel(TaallamApi api, Localizer localizer) : ObservableObject
{
    public Localizer L { get; } = localizer;
    public ObservableCollection<Choice> Stages { get; } = [];
    public ObservableCollection<Choice> Grades { get; } = [];
    public ObservableCollection<Choice> Classes { get; } = [];
    public ObservableCollection<ApplicationRow> Applications { get; } = [];

    private List<AdmissionStage> _stages = [];
    private List<ClassSection> _classes = [];
    private Guid _branchId;
    private Guid _yearId;

    [ObservableProperty] private Choice? _stageFilter;
    [ObservableProperty] private ApplicationRow? _selected;
    [ObservableProperty] private Choice? _targetClass;
    [ObservableProperty] private bool _canAccept;
    [ObservableProperty] private bool _canEnroll;
    [ObservableProperty] private string? _error;
    [ObservableProperty] private string? _status;
    [ObservableProperty] private bool _ready;

    // New application form.
    [ObservableProperty] private string _applicantName = "";
    [ObservableProperty] private DateTimeOffset? _birthDate;
    [ObservableProperty] private bool _female;
    [ObservableProperty] private string _nationalId = "";
    [ObservableProperty] private Choice? _grade;
    [ObservableProperty] private string _guardianName = "";
    [ObservableProperty] private string _guardianPhone = "";
    [ObservableProperty] private string _previousSchool = "";

    public async Task LoadAsync()
    {
        Error = await Guard.RunAsync(L, async () =>
        {
            var branch = (await api.GetBranchesAsync()).FirstOrDefault() ?? throw new ApiException(System.Net.HttpStatusCode.NotFound, "not-found", null);
            _branchId = branch.Id;
            var years = await api.GetYearsAsync(_branchId);
            var year = years.FirstOrDefault(y => y.Status == "ACTIVE") ?? years.OrderByDescending(y => y.StartsOn).FirstOrDefault();
            if (year is null)
            {
                Status = L["NoYear"];
                return;
            }
            _yearId = year.Id;
            _stages = await api.GetAdmissionStagesAsync();
            Stages.Clear();
            foreach (var s in _stages) Stages.Add(new Choice(s.Id, s.Name.Resolve(L.Language)));
            Grades.Clear();
            foreach (var g in Leaves(await api.GetStructureAsync(_branchId))) Grades.Add(new Choice(g.Id, g.Name.Resolve(L.Language)));
            _classes = await api.GetClassesAsync(_yearId);
            Ready = true;
            await RefreshAsync();
        });
    }

    private static IEnumerable<StructureNode> Leaves(IEnumerable<StructureNode> nodes) =>
        nodes.SelectMany(n => n.Children is { Count: > 0 } c ? Leaves(c) : [n]);

    partial void OnStageFilterChanged(Choice? value) => _ = RefreshAsync();

    [RelayCommand]
    private async Task RefreshAsync()
    {
        var keep = Selected?.Application.Id;
        Error = await Guard.RunAsync(L, async () =>
        {
            var page = await api.GetApplicationsAsync(StageFilter?.Id);
            Applications.Clear();
            foreach (var a in page.Items) Applications.Add(Row(a));
            Selected = Applications.FirstOrDefault(r => r.Application.Id == keep);
        });
    }

    private ApplicationRow Row(AdmissionApplication a) => new(
        a, a.Number, a.Applicant.FullName.Resolve(L.Language),
        Grades.FirstOrDefault(g => g.Id == a.TargetGradeNodeId)?.Label ?? "",
        _stages.FirstOrDefault(s => s.Id == a.StageId)?.Name.Resolve(L.Language) ?? a.Status,
        a.Guardian.Phone);

    partial void OnSelectedChanged(ApplicationRow? value)
    {
        Classes.Clear();
        TargetClass = null;
        var status = value?.Application.Status;
        CanAccept = status == "OPEN";
        CanEnroll = status == "ACCEPTED";
        if (value is null) return;
        foreach (var c in _classes.Where(c => c.GradeNodeId == value.Application.TargetGradeNodeId))
        {
            var seats = c.Capacity is { } cap ? $" ({c.EnrolledCount}/{cap})" : "";
            Classes.Add(new Choice(c.Id, c.Name.Resolve(L.Language) + seats));
        }
    }

    [RelayCommand]
    private async Task SubmitAsync()
    {
        Status = null;
        if (string.IsNullOrWhiteSpace(ApplicantName) || BirthDate is null || Grade is null || string.IsNullOrWhiteSpace(GuardianPhone))
        {
            Error = L["FillRequired"];
            return;
        }
        Error = await Guard.RunAsync(L, async () =>
        {
            var created = await api.SubmitApplicationAsync(new ApplicationWrite(
                _branchId, _yearId, Grade.Id,
                new Applicant(_branchId, new LocalizedText(ApplicantName.Trim()), DateOnly.FromDateTime(BirthDate.Value.Date), Female ? "FEMALE" : "MALE",
                    string.IsNullOrWhiteSpace(NationalId) ? null : NationalId.Trim()),
                new Guardian(null, new LocalizedText(string.IsNullOrWhiteSpace(GuardianName) ? GuardianPhone.Trim() : GuardianName.Trim()), GuardianPhone.Trim()),
                string.IsNullOrWhiteSpace(PreviousSchool) ? null : PreviousSchool.Trim()));
            Status = L.Format("ApplicationCreated", created.Number);
            ApplicantName = NationalId = GuardianName = GuardianPhone = PreviousSchool = "";
            BirthDate = null;
            await RefreshAsync();
        });
    }

    [RelayCommand]
    private async Task AcceptAsync()
    {
        if (Selected is not { } row || _stages.FirstOrDefault(s => s.Key == "accepted") is not { } accepted) return;
        Error = await Guard.RunAsync(L, async () =>
        {
            await api.TransitionApplicationAsync(row.Application.Id, accepted.Id, null);
            await RefreshAsync();
        });
    }

    [RelayCommand]
    private async Task EnrollAsync()
    {
        if (Selected is not { } row || TargetClass is null) return;
        Error = await Guard.RunAsync(L, async () =>
        {
            var student = await api.EnrollApplicationAsync(row.Application.Id, TargetClass.Id);
            Status = L.Format("Enrolled", student.FullName.Resolve(L.Language), student.StudentCode ?? "");
            _classes = await api.GetClassesAsync(_yearId);
            await RefreshAsync();
        });
    }
}
