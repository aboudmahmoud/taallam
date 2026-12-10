using System.Text.Json;
using Avalonia;
using Avalonia.Controls.ApplicationLifetimes;
using Avalonia.Markup.Xaml;
using Taallam.Desktop.Core.Api;
using Taallam.Desktop.Core.Auth;
using Taallam.Desktop.Core.Finance;
using Taallam.Desktop.Core.Printing;
using Taallam.Desktop.Core.Localization;
using Taallam.Desktop.Core.ViewModels;

namespace Taallam.Desktop;

public sealed class App : Application
{
    public override void Initialize() => AvaloniaXamlLoader.Load(this);

    public override void OnFrameworkInitializationCompleted()
    {
        if (ApplicationLifetime is IClassicDesktopStyleApplicationLifetime desktop)
        {
            var localizer = new Localizer();
            var tokens = new TokenStore(TimeProvider.System);
            var http = new HttpClient { BaseAddress = new Uri(ReadApiBaseUrl()), Timeout = TimeSpan.FromSeconds(30) };
            var api = new TaallamApi(http, tokens, localizer);
            desktop.MainWindow = new MainWindow { DataContext = new ShellViewModel(api, tokens, localizer, devices: CashierDevices()) };
        }
        base.OnFrameworkInitializationCompleted();
    }

    /// <summary>
    /// The counter's printer comes from "ReceiptPrinter" in appsettings.json (tcp://host:9100 or \\pc\share). Offline cash
    /// needs that printer and Windows protected storage for the book; without either, the counter works online only.
    /// </summary>
    private static CashierDevices CashierDevices()
    {
        var printer = ReceiptPrinters.FromAddress(ReadSetting("ReceiptPrinter"));
        var book = OperatingSystem.IsWindows() ? new OfflineCashBook(new DpapiFileStore(DpapiFileStore.DefaultPath)) : null;
        return new CashierDevices(book, printer, new AvaloniaReceiptRasterizer());
    }

    private static string? ReadSetting(string name)
    {
        var path = Path.Combine(AppContext.BaseDirectory, "appsettings.json");
        if (!File.Exists(path)) return null;
        using var doc = JsonDocument.Parse(File.ReadAllText(path));
        return doc.RootElement.TryGetProperty(name, out var value) && value.ValueKind == JsonValueKind.String ? value.GetString() : null;
    }

    /// <summary>The API address comes from appsettings.json next to the executable, or TAALLAM_API_URL.</summary>
    private static string ReadApiBaseUrl()
    {
        var fromEnv = Environment.GetEnvironmentVariable("TAALLAM_API_URL");
        if (!string.IsNullOrWhiteSpace(fromEnv)) return fromEnv.EndsWith('/') ? fromEnv : fromEnv + "/";
        var path = Path.Combine(AppContext.BaseDirectory, "appsettings.json");
        using var doc = JsonDocument.Parse(File.ReadAllText(path));
        return doc.RootElement.GetProperty("ApiBaseUrl").GetString()!;
    }
}
