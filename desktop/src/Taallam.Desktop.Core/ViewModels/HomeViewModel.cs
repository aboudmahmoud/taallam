using System.Collections.ObjectModel;
using System.Net.Http;
using CommunityToolkit.Mvvm.ComponentModel;
using CommunityToolkit.Mvvm.Input;
using Taallam.Desktop.Core.Api;
using Taallam.Desktop.Core.Auth;
using Taallam.Desktop.Core.Devices;
using Taallam.Desktop.Core.Localization;

namespace Taallam.Desktop.Core.ViewModels;

public sealed record ContextItem(Guid AssignmentId, string Label);

/// <summary>The counter's devices, set up by the app: the offline cash book, the thermal printer and the receipt renderer.</summary>
public sealed record CashierDevices(Finance.OfflineCashBook? Book, Printing.IReceiptPrinter? Printer, Printing.IReceiptRasterizer? Rasterizer);

public sealed partial class SessionItem(UserSession session, string title, string lastSeen, IAsyncRelayCommand<SessionItem> revoke) : ObservableObject
{
    public Guid Id => session.Id;
    public string Title { get; } = title;
    public string LastSeen { get; } = lastSeen;
    public bool CanRevoke => !session.Current;
    public IAsyncRelayCommand<SessionItem> RevokeCommand { get; } = revoke;
}

/// <summary>Home: who is signed in, in which role (switchable) and on which devices (revocable).</summary>
public sealed partial class HomeViewModel(TaallamApi api, TokenStore tokens, Localizer localizer, IDocumentOpener opener, TimeProvider? clock = null, CashierDevices? devices = null) : ObservableObject
{
    private readonly TimeProvider _clock = clock ?? TimeProvider.System;

    public Localizer L { get; } = localizer;

    /// <summary>Front-office sections, present only when the active role may use them.</summary>
    [ObservableProperty] private StudentsViewModel? _students;
    [ObservableProperty] private AdmissionsViewModel? _admissions;
    [ObservableProperty] private GateKioskViewModel? _gate;
    [ObservableProperty] private StaffAttendanceViewModel? _staffAttendance;
    [ObservableProperty] private CashierViewModel? _cashier;
    [ObservableProperty] private TutoringDeskViewModel? _tutoring;
    [ObservableProperty] private PickupViewModel? _pickup;
    [ObservableProperty] private TillViewModel? _store;
    [ObservableProperty] private TillViewModel? _canteen;
    /// <summary>Whether the cashier's tab is in front; the tutoring desk opens it to collect an unpaid seat.</summary>
    [ObservableProperty] private bool _cashierOpen;
    [ObservableProperty] private ExamPrintingViewModel? _examPrinting;
    [ObservableProperty] private GradeEntryViewModel? _grades;
    [ObservableProperty] private ReportCardsViewModel? _reportCards;

    [ObservableProperty] private string _welcome = "";
    [ObservableProperty] private string _institution = "";
    [ObservableProperty] private string _institutionType = "";
    [ObservableProperty] private string _roleSummary = "";
    [ObservableProperty] [NotifyPropertyChangedFor(nameof(ShowsRoleCard))] private bool _hasRole;
    [ObservableProperty] [NotifyPropertyChangedFor(nameof(ShowsRoleCard))] private bool _canSwitchRole;
    [ObservableProperty] private ContextItem? _selectedContext;
    [ObservableProperty] private string? _error;

    public ObservableCollection<ContextItem> Contexts { get; } = [];
    public ObservableCollection<SessionItem> Sessions { get; } = [];

    /// <summary>There is something to say or choose about roles: none yet, or more than one.</summary>
    public bool ShowsRoleCard => !HasRole || CanSwitchRole;

    private bool _loading;

    public async Task LoadAsync()
    {
        _loading = true;
        try
        {
            var me = await api.GetMeAsync();
            var lang = L.Language;
            Welcome = L.Format("Welcome", me.User.DisplayName);
            Institution = me.Tenant.Name.Resolve(lang);
            InstitutionType = L.Get($"Institution.{me.Tenant.InstitutionType}", me.Tenant.InstitutionType);
            HasRole = me.Contexts.Count > 0;
            CanSwitchRole = me.Contexts.Count > 1;
            Contexts.Clear();
            foreach (var c in me.Contexts) Contexts.Add(new ContextItem(c.AssignmentId, RoleLabel(c)));
            SelectedContext = Contexts.FirstOrDefault(c => c.AssignmentId == me.ActiveContext?.AssignmentId);
            var permissions = me.Permissions.Contains("*") ? L["AllPermissions"] : L.Format("PermissionCount", me.Permissions.Count);
            RoleSummary = me.ActiveContext is null ? "" : $"{RoleLabel(me.ActiveContext)} · {permissions}";
            Students = Permissions.Allows(me.Permissions, "people:student:view") ? new StudentsViewModel(api, L, opener) : null;
            Admissions = Permissions.Allows(me.Permissions, "admissions:application:view") ? new AdmissionsViewModel(api, L) : null;
            if (Admissions is not null) await Admissions.LoadAsync();
            Gate = Permissions.Allows(me.Permissions, "attendance:record:scan")
                ? new GateKioskViewModel(api, L, _clock, Permissions.Allows(me.Permissions, "people:student:view"))
                : null;
            var canCheck = Permissions.Allows(me.Permissions, "attendance:staff:check");
            var canViewStaff = Permissions.Allows(me.Permissions, "attendance:staff:view") && Permissions.Allows(me.Permissions, "people:staff:view");
            StaffAttendance = canCheck || canViewStaff ? new StaffAttendanceViewModel(api, L, _clock, canCheck, canViewStaff) : null;
            if (StaffAttendance is not null) await StaffAttendance.LoadAsync();
            var canCollect = Permissions.Allows(me.Permissions, "finance:payment:collect");
            var canSell = Permissions.Allows(me.Permissions, "addons:pos:sell") && Permissions.Allows(me.Permissions, "addons:inventory:view") && me.Features?.GetValueOrDefault("inventory") == true;
            var canServe = Permissions.Allows(me.Permissions, "addons:canteen:sell") && Permissions.Allows(me.Permissions, "addons:canteen:view") && me.Features?.GetValueOrDefault("canteen") == true;
            (Cashier, Store, Canteen) = (null, null, null);
            if ((canCollect || canSell || canServe) && await FirstBranchAsync() is { } branch)
            {
                var context = new CashierContext(me.User.Id, me.User.DisplayName, me.Tenant.Name.Resolve(lang), branch.Id);
                if (canCollect) Cashier = new CashierViewModel(api, L, opener, _clock, context, devices?.Book, devices?.Printer, devices?.Rasterizer);
                if (canSell) Store = new TillViewModel(api, L, context, canteen: false, devices?.Printer, devices?.Rasterizer);
                if (canServe) Canteen = new TillViewModel(api, L, context, canteen: true);
                if (Cashier is not null) await Cashier.LoadAsync();
                if (Store is not null) await Store.LoadAsync();
                if (Canteen is not null) await Canteen.LoadAsync();
            }
            Tutoring = Permissions.Allows(me.Permissions, "tutoring:booking:check-in") && me.Features?.GetValueOrDefault("tutoring") == true
                ? new TutoringDeskViewModel(api, L, Cashier is null ? null : CollectAsync)
                : null;
            if (Tutoring is not null) await Tutoring.LoadAsync();
            Pickup = Permissions.Allows(me.Permissions, "nursery:pickup:verify") && Permissions.Allows(me.Permissions, "people:student:view") && me.Features?.GetValueOrDefault("nursery") == true
                ? new PickupViewModel(api, L, _clock)
                : null;
            if (Pickup is not null) await Pickup.LoadAsync();
            ExamPrinting = Permissions.Allows(me.Permissions, "exams:exam:print") ? new ExamPrintingViewModel(api, L, opener) : null;
            if (ExamPrinting is not null) await ExamPrinting.LoadAsync();
            Grades = Permissions.Allows(me.Permissions, "grading:mark:enter") ? new GradeEntryViewModel(api, L) : null;
            if (Grades is not null) await Grades.LoadAsync();
            var canIssue = Permissions.Allows(me.Permissions, "grading:report-card:generate");
            ReportCards = canIssue || (Permissions.Allows(me.Permissions, "grading:report-card:view") && Permissions.Allows(me.Permissions, "grading:mark:enter"))
                ? new ReportCardsViewModel(api, L, opener, canIssue)
                : null;
            if (ReportCards is not null) await ReportCards.LoadAsync();
            await LoadSessionsAsync(me.Tenant.TimeZone);
        }
        finally
        {
            _loading = false;
        }
    }

    /// <summary>The counter works in the first branch the user can see; without one (or if it cannot be read) there is no counter.</summary>
    private async Task<Branch?> FirstBranchAsync()
    {
        try
        {
            return (await api.GetBranchesAsync()).FirstOrDefault();
        }
        catch (ApiException)
        {
            return null;
        }
    }

    private Task CollectAsync(Guid payerId, string name)
    {
        if (Cashier is not { } cashier) return Task.CompletedTask;
        CashierOpen = true;
        return cashier.OpenPayerAsync(payerId, name);
    }

    private async Task LoadSessionsAsync(string timeZone)
    {
        var zone = TimeZoneInfo.TryFindSystemTimeZoneById(timeZone, out var tz) ? tz : TimeZoneInfo.Utc;
        var revoke = new AsyncRelayCommand<SessionItem>(RevokeAsync);
        Sessions.Clear();
        foreach (var s in await api.GetSessionsAsync())
        {
            var title = s.Current ? L["ThisDevice"] : string.IsNullOrWhiteSpace(s.DeviceName) ? L["UnknownDevice"] : s.DeviceName!;
            var seen = TimeZoneInfo.ConvertTime(s.LastSeenAt, zone).ToString("g", L.Culture);
            Sessions.Add(new SessionItem(s, title, L.Format("LastSeen", seen), revoke));
        }
    }

    private string RoleLabel(RoleContext c) => L.Get($"Role.{c.RoleKey}", c.RoleName.Resolve(L.Language));

    partial void OnSelectedContextChanged(ContextItem? value)
    {
        if (_loading || value is null) return;
        _ = SwitchAsync(value.AssignmentId);
    }

    private async Task SwitchAsync(Guid assignmentId)
    {
        await GuardAsync(async () =>
        {
            var pair = await api.SwitchContextAsync(assignmentId);
            tokens.Save(tokens.TenantCode!, pair);
            await LoadAsync();
        });
    }

    private Task RevokeAsync(SessionItem? item) => item is null ? Task.CompletedTask : GuardAsync(async () =>
    {
        await api.RevokeSessionAsync(item.Id);
        Sessions.Remove(item);
    });

    [RelayCommand]
    private Task LogoutAsync() => api.LogoutAsync();

    private async Task GuardAsync(Func<Task> action)
    {
        Error = null;
        try
        {
            await action();
        }
        catch (ApiException e)
        {
            Error = L.Get($"Error.{e.Code}", L["Error.unknown"]);
        }
        catch (HttpRequestException)
        {
            Error = L["Error.network"];
        }
    }
}
