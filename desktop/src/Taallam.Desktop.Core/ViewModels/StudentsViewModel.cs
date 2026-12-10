using System.Collections.ObjectModel;
using CommunityToolkit.Mvvm.ComponentModel;
using CommunityToolkit.Mvvm.Input;
using Taallam.Desktop.Core.Api;
using Taallam.Desktop.Core.Devices;
using Taallam.Desktop.Core.Localization;

namespace Taallam.Desktop.Core.ViewModels;

public sealed record StudentRow(Guid Id, string Code, string Name, string ClassName, bool MedicalAlert);

public sealed record GuardianRow(string Name, string Relation, string Phone);

/// <summary>Front-office student search: find a student, see the essentials and print the ID card.</summary>
public sealed partial class StudentsViewModel(TaallamApi api, Localizer localizer, IDocumentOpener opener) : ObservableObject
{
    public Localizer L { get; } = localizer;
    public ObservableCollection<StudentRow> Results { get; } = [];
    public ObservableCollection<GuardianRow> Guardians { get; } = [];

    [ObservableProperty] private string _query = "";
    [ObservableProperty] private StudentRow? _selected;
    [ObservableProperty] private StudentDetail? _detail;
    [ObservableProperty] private string _detailName = "";
    [ObservableProperty] private string _detailFacts = "";
    [ObservableProperty] private bool _busy;
    [ObservableProperty] private string? _error;
    [ObservableProperty] private string? _status;

    [RelayCommand]
    private async Task SearchAsync()
    {
        Busy = true;
        Error = await Guard.RunAsync(L, async () =>
        {
            var page = await api.SearchStudentsAsync(Query);
            Results.Clear();
            foreach (var s in page.Items)
            {
                Results.Add(new StudentRow(s.Id, s.StudentCode ?? "", s.FullName.Resolve(L.Language), s.ClassName?.Resolve(L.Language) ?? L["NoClass"], s.HasMedicalAlert));
            }
            Status = Results.Count == 0 ? L["NoStudents"] : null;
        });
        Busy = false;
    }

    partial void OnSelectedChanged(StudentRow? value)
    {
        Detail = null;
        Guardians.Clear();
        if (value is not null) _ = LoadDetailAsync(value);
    }

    private async Task LoadDetailAsync(StudentRow row)
    {
        Error = await Guard.RunAsync(L, async () =>
        {
            var d = await api.GetStudentAsync(row.Id);
            if (Selected?.Id != row.Id) return; // the operator moved on
            Detail = d;
            DetailName = d.FullName.Resolve(L.Language);
            var birth = d.BirthDate?.ToString("d", L.Culture) ?? "—";
            DetailFacts = $"{d.StudentCode} · {row.ClassName} · {L["BirthDate"]}: {birth} · {L["NationalId"]}: {d.NationalIdMasked ?? "—"}";
            foreach (var g in d.Guardians ?? [])
            {
                Guardians.Add(new GuardianRow(g.Guardian?.FullName.Resolve(L.Language) ?? "—", L.Get($"Relation.{g.Relation}", g.Relation), g.Guardian?.Phone ?? ""));
            }
        });
    }

    [RelayCommand]
    private async Task PrintCardAsync()
    {
        if (Detail is not { } d) return;
        Busy = true;
        Error = await Guard.RunAsync(L, async () =>
        {
            var pdf = await api.GetIdCardPdfAsync(d.Id);
            await opener.OpenAsync(pdf, $"id-card-{d.StudentCode ?? d.Id.ToString()}.pdf");
            Status = L["CardSent"];
        });
        Busy = false;
    }
}
