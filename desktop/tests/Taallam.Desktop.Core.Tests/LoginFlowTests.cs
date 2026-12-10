using System.Net;
using Taallam.Desktop.Core.Api;
using Taallam.Desktop.Core.Auth;
using Taallam.Desktop.Core.Localization;
using Taallam.Desktop.Core.ViewModels;

namespace Taallam.Desktop.Core.Tests;

public sealed class LoginFlowTests
{
    private const string Branding = """{"tenantCode":"demo","name":{"ar":"مدرسة النور","en":"Al Nour School"},"primaryColor":"#0F6E56","defaultLocale":"ar","loginMethods":["PHONE_OTP"]}""";
    private const string Tokens = """{"accessToken":"at1","refreshToken":"rt1","expiresIn":600,"tokenType":"Bearer"}""";
    private const string Me = """
        {"user":{"id":"8d0c1a51-1111-4a6b-9c1d-0d5f0f3c7a01","displayName":"سارة","locale":"ar","status":"ACTIVE","mfaEnabled":false},
         "tenant":{"tenantCode":"demo","name":{"ar":"مدرسة النور"},"institutionType":"SCHOOL","currency":"EGP","timeZone":"Africa/Cairo"},
         "activeContext":{"assignmentId":"8d0c1a51-2222-4a6b-9c1d-0d5f0f3c7a01","roleKey":"owner","roleName":{"ar":"المالك"},"scopeType":"TENANT"},
         "contexts":[{"assignmentId":"8d0c1a51-2222-4a6b-9c1d-0d5f0f3c7a01","roleKey":"owner","roleName":{"ar":"المالك"},"scopeType":"TENANT"}],
         "permissions":["*"],"features":{}}
        """;

    private static (ShellViewModel Shell, FakeHttp Http, TokenStore Tokens) Create(FakeHttp http)
    {
        var localizer = new Localizer();
        var tokens = new TokenStore(TimeProvider.System);
        var api = new TaallamApi(new HttpClient(http) { BaseAddress = new Uri("http://api.test/") }, tokens, localizer);
        return (new ShellViewModel(api, tokens, localizer), http, tokens);
    }

    [Fact]
    public async Task Otp_login_reaches_home_in_arabic()
    {
        var http = new FakeHttp()
            .On("GET /api/v1/public/tenants/demo/branding", (_, _) => FakeHttp.Json(Branding))
            .On("POST /api/v1/auth/otp/request", (_, _) => FakeHttp.Json("""{"challengeId":"8d0c1a51-3333-4a6b-9c1d-0d5f0f3c7a01","expiresAt":"2030-01-01T00:00:00Z","resendAfterSeconds":60}""", HttpStatusCode.Accepted))
            .On("POST /api/v1/auth/token", (_, _) => FakeHttp.Json(Tokens))
            .On("GET /api/v1/auth/me", (_, _) => FakeHttp.Json(Me))
            .On("GET /api/v1/auth/sessions", (_, _) => FakeHttp.Json("""[{"id":"8d0c1a51-4444-4a6b-9c1d-0d5f0f3c7a01","deviceName":"PC","lastSeenAt":"2030-01-01T10:00:00Z","current":true}]"""));
        var (shell, _, _) = Create(http);
        var login = Assert.IsType<LoginViewModel>(shell.Current);

        login.TenantCode = " DEMO ";
        await login.ContinueCommand.ExecuteAsync(null);
        Assert.Equal("مدرسة النور", login.InstitutionName);
        Assert.True(login.IsPhoneStep);

        login.Phone = "٠١٠١٢٣٤٥٦٧٨";
        await login.SendCodeCommand.ExecuteAsync(null);
        Assert.True(login.IsCodeStep);
        Assert.Contains("\"destination\":\"\\u002B201012345678\"", http.Requests.Single(r => r.Request.RequestUri!.AbsolutePath.EndsWith("otp/request")).Body!.Replace("+", "\\u002B"));

        login.Code = "123456";
        await login.VerifyCommand.ExecuteAsync(null);

        var home = Assert.IsType<HomeViewModel>(shell.Current);
        Assert.Equal("مرحبًا، سارة", home.Welcome);
        Assert.Equal("مالك المؤسسة · كل الصلاحيات", home.RoleSummary);
        Assert.Single(home.Sessions);
        var meRequest = http.Requests.Single(r => r.Request.RequestUri!.AbsolutePath == "/api/v1/auth/me").Request;
        Assert.Equal("Bearer at1", meRequest.Headers.Authorization!.ToString());
        Assert.Equal("ar", meRequest.Headers.AcceptLanguage.Single().Value);
    }

    [Fact]
    public async Task Invalid_phone_shows_localized_error_without_calling_the_server()
    {
        var http = new FakeHttp().On("GET /api/v1/public/tenants/demo/branding", (_, _) => FakeHttp.Json(Branding));
        var (shell, _, _) = Create(http);
        var login = (LoginViewModel)shell.Current;
        login.TenantCode = "demo";
        await login.ContinueCommand.ExecuteAsync(null);
        login.Phone = "123";
        await login.SendCodeCommand.ExecuteAsync(null);
        Assert.Equal("رقم الهاتف غير صحيح", login.Error);
        Assert.DoesNotContain(http.Requests, r => r.Request.RequestUri!.AbsolutePath.EndsWith("otp/request"));
    }

    [Fact]
    public async Task Unknown_tenant_and_server_errors_map_to_messages()
    {
        var http = new FakeHttp()
            .On("POST /api/v1/auth/token", (_, _) => FakeHttp.Json("""{"status":401,"code":"account-locked","detail":"locked"}""", HttpStatusCode.Unauthorized));
        var (shell, _, _) = Create(http);
        var login = (LoginViewModel)shell.Current;
        login.TenantCode = "nope";
        await login.ContinueCommand.ExecuteAsync(null);
        Assert.Equal("لا توجد مؤسسة بهذا الرمز", login.Error);

        login.UsePasswordCommand.Execute(null);
        login.Login = "acc01";
        login.Password = "x";
        await login.SignInCommand.ExecuteAsync(null);
        Assert.Equal("الحساب مقفل مؤقتًا، حاول لاحقًا", login.Error);
    }

    [Fact]
    public async Task Mfa_required_reveals_the_totp_field()
    {
        var http = new FakeHttp()
            .On("POST /api/v1/auth/token", (_, _) => FakeHttp.Json("""{"status":401,"code":"mfa-required"}""", HttpStatusCode.Unauthorized));
        var (shell, _, _) = Create(http);
        var login = (LoginViewModel)shell.Current;
        login.UsePasswordCommand.Execute(null);
        await login.SignInCommand.ExecuteAsync(null);
        Assert.True(login.TotpRequired);
        Assert.Equal("أدخل رمز المصادقة الثنائية", login.Error);
    }

    [Fact]
    public void Language_switch_changes_direction_and_text()
    {
        var (shell, _, _) = Create(new FakeHttp());
        Assert.True(shell.L.IsRightToLeft);
        shell.ToggleLanguageCommand.Execute(null);
        Assert.False(shell.L.IsRightToLeft);
        Assert.Equal("Institution code", shell.L["TenantCode"]);
    }
}
