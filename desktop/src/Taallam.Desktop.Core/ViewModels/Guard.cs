using System.Net.Http;
using Taallam.Desktop.Core.Api;
using Taallam.Desktop.Core.Localization;

namespace Taallam.Desktop.Core.ViewModels;

internal static class Guard
{
    /// <summary>Runs <paramref name="action"/> and returns a localized error message, or null when it succeeded.</summary>
    public static async Task<string?> RunAsync(Localizer l, Func<Task> action)
    {
        try
        {
            await action();
            return null;
        }
        catch (ApiException e)
        {
            return l.Get($"Error.{e.Code}", e.Detail ?? l["Error.unknown"]);
        }
        catch (HttpRequestException)
        {
            return l["Error.network"];
        }
    }
}
