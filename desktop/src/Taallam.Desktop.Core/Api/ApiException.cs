using System.Net;

namespace Taallam.Desktop.Core.Api;

/// <summary>A non-success answer from the API. <see cref="Code"/> is the stable problem code used to pick a localized message.</summary>
public sealed class ApiException(HttpStatusCode status, string code, string? detail) : Exception(detail ?? code)
{
    public HttpStatusCode Status { get; } = status;
    public string Code { get; } = code;

    /// <summary>The server's human-readable explanation, used when no localized message exists for <see cref="Code"/>.</summary>
    public string? Detail { get; } = detail;
}
