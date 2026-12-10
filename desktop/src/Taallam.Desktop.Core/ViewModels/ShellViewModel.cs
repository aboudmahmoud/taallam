using CommunityToolkit.Mvvm.ComponentModel;
using CommunityToolkit.Mvvm.Input;
using Taallam.Desktop.Core.Api;
using Taallam.Desktop.Core.Auth;
using Taallam.Desktop.Core.Devices;
using Taallam.Desktop.Core.Localization;

namespace Taallam.Desktop.Core.ViewModels;

/// <summary>Root view model: shows the login screen or the home screen and owns the language switch.</summary>
public sealed partial class ShellViewModel : ObservableObject
{
    private readonly TaallamApi _api;
    private readonly TokenStore _tokens;
    private readonly IDocumentOpener _opener;
    private readonly CashierDevices? _devices;

    public ShellViewModel(TaallamApi api, TokenStore tokens, Localizer localizer, IDocumentOpener? opener = null, CashierDevices? devices = null)
    {
        _devices = devices;
        _api = api;
        _tokens = tokens;
        _opener = opener ?? new ShellDocumentOpener();
        L = localizer;
        _current = NewLogin();
        tokens.SessionEnded += (_, _) => Current = NewLogin();
    }

    public Localizer L { get; }

    [ObservableProperty]
    private ObservableObject _current;

    [RelayCommand]
    private void ToggleLanguage() => L.Toggle();

    private LoginViewModel NewLogin()
    {
        var login = new LoginViewModel(_api, _tokens, L, OnSignedInAsync);
        _ = login.LoadModeAsync();
        return login;
    }

    private async Task OnSignedInAsync()
    {
        var home = new HomeViewModel(_api, _tokens, L, _opener, devices: _devices);
        await home.LoadAsync();
        Current = home;
    }
}
