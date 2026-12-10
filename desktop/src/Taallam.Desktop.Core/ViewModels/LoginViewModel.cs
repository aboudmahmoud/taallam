using System.Collections.ObjectModel;
using System.Net.Http;
using CommunityToolkit.Mvvm.ComponentModel;
using CommunityToolkit.Mvvm.Input;
using Taallam.Desktop.Core.Api;
using Taallam.Desktop.Core.Auth;
using Taallam.Desktop.Core.Localization;
using Taallam.Desktop.Core.Util;

namespace Taallam.Desktop.Core.ViewModels;

public enum LoginStep { Stage, Tenant, Phone, Code, Password }

public sealed record StageTenant(string Code, string Name);

public sealed record StageRole(QuickAccount Account, string Role, string Person);

/// <summary>Login: one button on a stage server (ADR-0024); otherwise institution code → phone OTP (default) or password (+TOTP when the account requires it).</summary>
public sealed partial class LoginViewModel(TaallamApi api, TokenStore tokens, Localizer localizer, Func<Task> onSignedIn) : ObservableObject
{
    public Localizer L { get; } = localizer;

    [ObservableProperty] [NotifyPropertyChangedFor(nameof(IsTenantStep), nameof(IsPhoneStep), nameof(IsCodeStep), nameof(IsPasswordStep), nameof(HasTenant), nameof(IsStageStep), nameof(CanGoBackToStage))]
    private LoginStep _step = LoginStep.Tenant;

    [ObservableProperty] private string _tenantCode = "";
    [ObservableProperty] private string _institutionName = "";
    [ObservableProperty] private string _phone = "";
    [ObservableProperty] private string _code = "";
    [ObservableProperty] private string _login = "";
    [ObservableProperty] private string _password = "";
    [ObservableProperty] private string _totpCode = "";
    [ObservableProperty] private bool _totpRequired;
    [ObservableProperty] private string _codeSentMessage = "";
    [ObservableProperty] private string? _error;

    [ObservableProperty] [NotifyCanExecuteChangedFor(nameof(ContinueCommand), nameof(SendCodeCommand), nameof(VerifyCommand), nameof(SignInCommand), nameof(EnterCommand), nameof(EnterAsCommand))]
    private bool _busy;

    /// <summary>The server does not protect its sign-in; the screen says so.</summary>
    [ObservableProperty] private bool _isBeta;
    [ObservableProperty] private StageTenant? _selectedStageTenant;

    private List<QuickAccount> _accounts = [];
    private Guid _challengeId;
    private string _destination = "";
    private Branding? _branding;

    public bool IsTenantStep => Step == LoginStep.Tenant;
    public bool IsPhoneStep => Step == LoginStep.Phone;
    public bool IsCodeStep => Step == LoginStep.Code;
    public bool IsPasswordStep => Step == LoginStep.Password;
    public bool HasTenant => Step is not (LoginStep.Tenant or LoginStep.Stage);
    public bool IsStageStep => Step == LoginStep.Stage;
    public bool CanGoBackToStage => _accounts.Count > 0 && Step != LoginStep.Stage;

    public ObservableCollection<StageTenant> StageTenants { get; } = [];

    /// <summary>The roles of the chosen institution besides the first, one account each.</summary>
    public ObservableCollection<StageRole> StageRoles { get; } = [];
    public string? PrimaryColor => _branding?.PrimaryColor;

    private bool NotBusy => !Busy;

    /// <summary>Asks the server which sign-in it offers. One that does not answer is treated as the ordinary kind.</summary>
    public async Task LoadModeAsync()
    {
        SignInMode mode;
        try
        {
            mode = await api.GetSignInModeAsync();
        }
        catch (Exception e) when (e is ApiException or HttpRequestException or TaskCanceledException)
        {
            return;
        }
        IsBeta = mode.Mode == "BETA";
        if (mode.Mode != "STAGE" || mode.Accounts.Count == 0 || Step != LoginStep.Tenant) return;
        _accounts = mode.Accounts;
        ShowStageAccounts();
        L.PropertyChanged += (_, e) => { if (e.PropertyName == nameof(Localizer.Language)) ShowStageAccounts(); };
        Step = LoginStep.Stage;
    }

    private void ShowStageAccounts()
    {
        var chosen = SelectedStageTenant?.Code;
        StageTenants.Clear();
        foreach (var t in _accounts.DistinctBy(a => a.TenantCode)) StageTenants.Add(new StageTenant(t.TenantCode, t.TenantName.Resolve(L.Language)));
        SelectedStageTenant = StageTenants.FirstOrDefault(t => t.Code == chosen) ?? StageTenants[0];
    }

    private IEnumerable<QuickAccount> RolesOf(StageTenant? tenant) => _accounts.Where(a => a.TenantCode == tenant?.Code).DistinctBy(a => a.RoleKey);

    partial void OnSelectedStageTenantChanged(StageTenant? value)
    {
        StageRoles.Clear();
        foreach (var a in RolesOf(value).Skip(1)) StageRoles.Add(new StageRole(a, L.Get($"Role.{a.RoleKey}", a.RoleName.Resolve(L.Language)), a.DisplayName));
    }

    /// <summary>The one button: the institution's first account, its owner.</summary>
    [RelayCommand(CanExecute = nameof(NotBusy))]
    private Task EnterAsync() => EnterAsync(RolesOf(SelectedStageTenant).First());

    [RelayCommand(CanExecute = nameof(NotBusy))]
    private Task EnterAsAsync(StageRole role) => EnterAsync(role.Account);

    private Task EnterAsync(QuickAccount account) => RunAsync(async () =>
    {
        var pair = await api.TokenAsync(new TokenRequest("quick", account.TenantCode, DeviceName: DeviceName, UserId: account.UserId));
        TenantCode = account.TenantCode;
        await CompleteAsync(pair);
    });

    [RelayCommand]
    private void BackToStage() { ChangeTenant(); Step = LoginStep.Stage; }

    [RelayCommand(CanExecute = nameof(NotBusy))]
    private Task ContinueAsync() => RunAsync(async () =>
    {
        var code = TenantCode.Trim().ToLowerInvariant();
        _branding = await api.GetBrandingAsync(code);
        TenantCode = code;
        InstitutionName = _branding.Name.Resolve(L.Language);
        OnPropertyChanged(nameof(PrimaryColor));
        Step = LoginStep.Phone;
    });

    [RelayCommand]
    private void UsePassword() { Error = null; Step = LoginStep.Password; }

    [RelayCommand]
    private void UsePhone() { Error = null; Step = LoginStep.Phone; }

    [RelayCommand]
    private void ChangeTenant() { Error = null; _branding = null; InstitutionName = ""; Step = LoginStep.Tenant; }

    [RelayCommand(CanExecute = nameof(NotBusy))]
    private Task SendCodeAsync() => RunAsync(async () =>
    {
        var normalized = Util.Phone.Normalize(Phone);
        if (normalized is null)
        {
            Error = L["Error.invalid-phone"];
            return;
        }
        var challenge = await api.RequestOtpAsync(TenantCode, normalized);
        _challengeId = challenge.ChallengeId;
        _destination = normalized;
        CodeSentMessage = challenge.Code is null ? L.Format("CodeSentTo", normalized) : L["CodeFilledIn"];
        Code = challenge.Code ?? "";
        Step = LoginStep.Code;
    });

    [RelayCommand(CanExecute = nameof(NotBusy))]
    private Task VerifyAsync() => RunAsync(async () =>
    {
        var pair = await api.TokenAsync(new TokenRequest("otp", TenantCode, ChallengeId: _challengeId, Code: Phone_DigitsOnly(Code), DeviceName: DeviceName));
        await CompleteAsync(pair);
    });

    [RelayCommand(CanExecute = nameof(NotBusy))]
    private Task SignInAsync() => RunAsync(async () =>
    {
        var login = Util.Phone.Normalize(Login) ?? Login.Trim();
        var totp = string.IsNullOrWhiteSpace(TotpCode) ? null : TotpCode.Trim();
        try
        {
            var pair = await api.TokenAsync(new TokenRequest("password", TenantCode, login, Password, totp, DeviceName: DeviceName));
            await CompleteAsync(pair);
        }
        catch (ApiException e) when (e.Code is "mfa-required" or "mfa-invalid")
        {
            TotpRequired = true;
            throw;
        }
    });

    internal string Destination => _destination;

    private static string DeviceName => $"Ta'allam Desktop ({Environment.MachineName})";

    private static string Phone_DigitsOnly(string s) => new(Util.Phone.ToLatinDigits(s).Where(char.IsAsciiDigit).ToArray());

    private async Task CompleteAsync(TokenResponse pair)
    {
        tokens.Save(TenantCode, pair);
        Password = "";
        await onSignedIn();
    }

    private async Task RunAsync(Func<Task> action)
    {
        Busy = true;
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
        finally
        {
            Busy = false;
        }
    }
}
