using System.Net;
using System.Text;

namespace Taallam.Desktop.Core.Tests;

/// <summary>Scripted HTTP handler: routes "METHOD path" to a responder and records every request.</summary>
internal sealed class FakeHttp : HttpMessageHandler
{
    private readonly Dictionary<string, Func<HttpRequestMessage, string?, HttpResponseMessage>> _routes = new();
    public List<(HttpRequestMessage Request, string? Body)> Requests { get; } = [];

    /// <summary>Answers requests no exact route matches (paths with generated ids); null means 404.</summary>
    public Func<HttpRequestMessage, string?, HttpResponseMessage?>? Fallback { get; set; }

    public FakeHttp On(string route, Func<HttpRequestMessage, string?, HttpResponseMessage> responder)
    {
        _routes[route] = responder;
        return this;
    }

    public static HttpResponseMessage Json(string json, HttpStatusCode status = HttpStatusCode.OK) =>
        new(status) { Content = new StringContent(json, Encoding.UTF8, "application/json") };

    protected override async Task<HttpResponseMessage> SendAsync(HttpRequestMessage request, CancellationToken cancellationToken)
    {
        var body = request.Content is null ? null : await request.Content.ReadAsStringAsync(cancellationToken);
        Requests.Add((request, body));
        var key = $"{request.Method} {request.RequestUri!.AbsolutePath}";
        if (_routes.TryGetValue(key, out var responder)) return responder(request, body);
        return Fallback?.Invoke(request, body) ?? Json("""{"status":404}""", HttpStatusCode.NotFound);
    }
}
