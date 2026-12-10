using System.Collections.ObjectModel;
using CommunityToolkit.Mvvm.ComponentModel;
using CommunityToolkit.Mvvm.Input;
using Taallam.Desktop.Core.Api;
using Taallam.Desktop.Core.Localization;

namespace Taallam.Desktop.Core.ViewModels;

public sealed record PickupRow(string Time, string Child, string Person);

public sealed record PersonRow(PickupAuthorization Authorization)
{
    public string Name => Authorization.FullName;
    public string Phone => Authorization.Phone;
}

/// <summary>
/// Releasing children at the gate (R31.2): find the child, choose who came from the authorized list, then check the code
/// sent to that person's phone, or their photo. The server decides and records; nothing here releases a child offline.
/// </summary>
public sealed partial class PickupViewModel(TaallamApi api, Localizer localizer, TimeProvider clock) : ObservableObject
{
    private readonly Dictionary<Guid, string> _names = [];

    public Localizer L { get; } = localizer;
    public ObservableCollection<StudentSummaryRow> Children { get; } = [];
    public ObservableCollection<PersonRow> People { get; } = [];
    public ObservableCollection<PickupRow> Today { get; } = [];

    [ObservableProperty] private string _query = "";
    [ObservableProperty] private StudentSummaryRow? _child;
    [ObservableProperty]
    [NotifyCanExecuteChangedFor(nameof(SendCodeCommand), nameof(VerifyCodeCommand), nameof(ConfirmPhotoCommand))]
    private PersonRow? _person;
    [ObservableProperty]
    [NotifyCanExecuteChangedFor(nameof(VerifyCodeCommand))]
    private string _code = "";
    /// <summary>The authorized person's photo, for the view to show; null until loaded or when there is none.</summary>
    [ObservableProperty]
    [NotifyCanExecuteChangedFor(nameof(ConfirmPhotoCommand))]
    private byte[]? _photo;
    [ObservableProperty] private bool _nobody;
    [ObservableProperty] private string? _status;
    [ObservableProperty] private string? _error;

    public Task LoadAsync() => RunAsync(RefreshTodayAsync);

    [RelayCommand]
    private Task SearchAsync() => RunAsync(async () =>
    {
        var found = await api.SearchStudentsAsync(Query);
        Child = null;
        Children.Clear();
        foreach (var s in found.Items) Children.Add(new StudentSummaryRow(s.Id, s.FullName.Resolve(L.Language), s.ClassName?.Resolve(L.Language) ?? ""));
        foreach (var c in Children) _names[c.Id] = c.Name;
    });

    partial void OnChildChanged(StudentSummaryRow? value) => Loading = value is null ? Clear() : OpenAsync(value.Id);

    partial void OnPersonChanged(PersonRow? value)
    {
        Code = "";
        Photo = null;
        if (value?.Authorization.PhotoFileId is { } file) Loading = ShowPhotoAsync(value, file);
    }

    /// <summary>The load a selection started (tests await it).</summary>
    public Task Loading { get; private set; } = Task.CompletedTask;

    private Task Clear()
    {
        Person = null;
        People.Clear();
        Nobody = false;
        return Task.CompletedTask;
    }

    private Task OpenAsync(Guid studentId) => RunAsync(async () =>
    {
        await Clear();
        var people = await api.GetPickupAuthorizationsAsync(studentId);
        // Another child may have been chosen while this list was loading.
        if (Child?.Id != studentId) return;
        foreach (var p in people) People.Add(new PersonRow(p));
        Nobody = People.Count == 0;
    });

    private Task ShowPhotoAsync(PersonRow person, Guid file) => RunAsync(async () =>
    {
        if ((await api.GetFileAsync(file)).DownloadUrl is not { } url) return;
        var bytes = await api.DownloadAsync(url);
        if (Person == person) Photo = bytes;
    });

    private bool HasPerson => Person is not null;

    [RelayCommand(CanExecute = nameof(HasPerson))]
    private Task SendCodeAsync() => RunAsync(async () =>
    {
        await api.SendPickupCodeAsync(Person!.Authorization.Id, Child!.Id);
        Status = L["Pickup.CodeSent"];
    });

    private bool HasCode => HasPerson && Util.Phone.ToLatinDigits(Code).Trim().Length == 6;

    [RelayCommand(CanExecute = nameof(HasCode))]
    private Task VerifyCodeAsync() => ReleaseAsync("OTP", Util.Phone.ToLatinDigits(Code).Trim());

    /// <summary>Only once the photo is on screen can staff say that it matches.</summary>
    private bool HasPhoto => HasPerson && Photo is not null;

    [RelayCommand(CanExecute = nameof(HasPhoto))]
    private Task ConfirmPhotoAsync() => ReleaseAsync("PHOTO", null);

    private Task ReleaseAsync(string method, string? code) => RunAsync(async () =>
    {
        var child = Child!;
        Code = "";
        var done = await api.VerifyPickupAsync(new PickupWrite(child.Id, Person!.Authorization.Id, method, code));
        Child = null;
        Status = L.Format("Pickup.Released", child.Name, done.PersonName);
        await RefreshTodayAsync();
    });

    private async Task RefreshTodayAsync()
    {
        var rows = await api.GetPickupsAsync(DateOnly.FromDateTime(clock.GetLocalNow().DateTime));
        foreach (var id in rows.Select(r => r.StudentId).Distinct().Where(id => !_names.ContainsKey(id)).ToList())
        {
            _names[id] = (await api.GetStudentAsync(id)).FullName.Resolve(L.Language);
        }
        Today.Clear();
        foreach (var r in rows.OrderByDescending(r => r.At)) Today.Add(new PickupRow(r.At.ToLocalTime().ToString("HH:mm", L.Culture), _names[r.StudentId], r.PersonName));
    }

    private async Task RunAsync(Func<Task> action)
    {
        Status = null;
        Error = await Guard.RunAsync(L, action);
    }
}

public sealed record StudentSummaryRow(Guid Id, string Name, string ClassName);
