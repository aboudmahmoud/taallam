using System.Net.Http;
using CommunityToolkit.Mvvm.ComponentModel;
using CommunityToolkit.Mvvm.Input;
using Taallam.Desktop.Core.Api;
using Taallam.Desktop.Core.Auth;
using Taallam.Desktop.Core.Localization;
using Taallam.Desktop.Core.Util;

namespace Taallam.Desktop.Core.ViewModels;

public enum LoginStep { Tenant, Phone, Code, Password }

/// <summary>Login: institution code → phone OTP (default) or password (+TOTP when the account requires it).</summary>
public sealed partial class LoginViewModel(TaallamApi api, TokenStore tokens, Localizer localizer, Func<Task> onSignedIn) : ObservableObject
{
    public Localizer L { get; } = localizer;

    [ObservableProperty] [NotifyPropertyChangedFor(nameof(IsTenantStep), nameof(IsPhoneStep), nameof(IsCodeStep), nameof(IsPasswordStep), nameof(HasTenant))]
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

    [ObservableProperty] [NotifyCanExecuteChangedFor(nameof(ContinueCommand), nameof(SendCodeCommand), nameof(VerifyCommand), nameof(SignInCommand))]
    private bool _busy;

    private Guid _challengeId;
    private string _destination = "";
    private Branding? _branding;

    public bool IsTenantStep => Step == LoginStep.Tenant;
    public bool IsPhoneStep => Step == LoginStep.Phone;
    public bool IsCodeStep => Step == LoginStep.Code;
    public bool IsPasswordStep => Step == LoginStep.Password;
    public bool HasTenant => Step != LoginStep.Tenant;
    public string? PrimaryColor => _branding?.PrimaryColor;

    private bool NotBusy => !Busy;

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
        CodeSentMessage = L.Format("CodeSentTo", normalized);
        Code = "";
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
