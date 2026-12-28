using System.Net;
using Taallam.Desktop.Core.Api;
using Taallam.Desktop.Core.Auth;
using Taallam.Desktop.Core.Localization;
using Taallam.Desktop.Core.ViewModels;

namespace Taallam.Desktop.Core.Tests;

public sealed class LoginFlowTests
{
    private const string Tokens = """{"accessToken":"at1","refreshToken":"rt1","expiresIn":600,"tokenType":"Bearer","tenantCode":"demo"}""";
    private const string Me = """
        {"user":{"id":"8d0c1a51-1111-4a6b-9c1d-0d5f0f3c7a01","displayName":"سارة","locale":"ar","status":"ACTIVE","mfaEnabled":false},
         "tenant":{"tenantCode":"demo","name":{"ar":"مدرسة النور"},"institutionType":"SCHOOL","currency":"EGP","timeZone":"Africa/Cairo"},
         "activeContext":{"assignmentId":"8d0c1a51-2222-4a6b-9c1d-0d5f0f3c7a01","roleKey":"owner","roleName":{"ar":"المالك"},"scopeType":"TENANT"},
         "contexts":[{"assignmentId":"8d0c1a51-2222-4a6b-9c1d-0d5f0f3c7a01","roleKey":"owner","roleName":{"ar":"المالك"},"scopeType":"TENANT"}],
         "permissions":["*"],"features":{}}
        """;

    private const string Accounts = """{"accounts":[{"tenantCode":"demo","tenantName":{"ar":"مدرسة النور"},"userId":"8d0c1a51-0001-4a6b-9c1d-0d5f0f3c7a01","displayName":"سارة","roleKey":"owner","roleName":{"ar":"المالك"}},{"tenantCode":"demo-center","tenantName":{"ar":"مركز التفوق"},"userId":"8d0c1a51-0002-4a6b-9c1d-0d5f0f3c7a01","displayName":"سارة","roleKey":"teacher","roleName":{"ar":"معلم"}}]}""";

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
            .On("POST /api/v1/auth/phone/accounts", (_, _) => FakeHttp.Json(Accounts))
            .On("POST /api/v1/auth/phone/request", (_, _) => FakeHttp.Json("""{"challengeId":"8d0c1a51-3333-4a6b-9c1d-0d5f0f3c7a01","expiresAt":"2030-01-01T00:00:00Z","resendAfterSeconds":60}""", HttpStatusCode.Accepted))
            .On("POST /api/v1/auth/token", (_, _) => FakeHttp.Json(Tokens))
            .On("GET /api/v1/auth/me", (_, _) => FakeHttp.Json(Me))
            .On("GET /api/v1/auth/sessions", (_, _) => FakeHttp.Json("""[{"id":"8d0c1a51-4444-4a6b-9c1d-0d5f0f3c7a01","deviceName":"PC","lastSeenAt":"2030-01-01T10:00:00Z","current":true}]"""));
        var (shell, _, _) = Create(http);
        var login = Assert.IsType<LoginViewModel>(shell.Current);

        Assert.True(login.IsPhoneStep);

        login.Phone = "٠١٠١٢٣٤٥٦٧٨";
        await login.SendCodeCommand.ExecuteAsync(null);
        Assert.True(login.IsCodeStep);
        Assert.Contains("\"phone\":\"\\u002B201012345678\"", http.Requests.Single(r => r.Request.RequestUri!.AbsolutePath.EndsWith("phone/request")).Body!.Replace("+", "\\u002B"));

        login.Code = "123456";
        await login.VerifyCommand.ExecuteAsync(null);
        // Two institutions know the number: the person chooses.
        Assert.True(login.IsChooseStep);
        await login.OpenCommand.ExecuteAsync(login.Choices[0]);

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
        var http = new FakeHttp();
        var (shell, _, _) = Create(http);
        var login = (LoginViewModel)shell.Current;
        login.Phone = "123";
        await login.SendCodeCommand.ExecuteAsync(null);
        Assert.Equal("رقم الهاتف غير صحيح", login.Error);
        Assert.DoesNotContain(http.Requests, r => r.Request.RequestUri!.AbsolutePath.EndsWith("phone/request"));
    }

    [Fact]
    public async Task Password_needs_only_a_phone_and_server_errors_map_to_messages()
    {
        var http = new FakeHttp()
            .On("POST /api/v1/auth/token", (_, _) => FakeHttp.Json("""{"status":401,"code":"account-locked","detail":"locked"}""", HttpStatusCode.Unauthorized));
        var (shell, _, _) = Create(http);
        var login = (LoginViewModel)shell.Current;
        login.UsePasswordCommand.Execute(null);
        login.Login = "acc01";
        login.Password = "x";
        await login.SignInCommand.ExecuteAsync(null);
        Assert.Equal("رقم الهاتف غير صحيح", login.Error);
        login.Login = "01012345678";
        await login.SignInCommand.ExecuteAsync(null);
        Assert.Contains("\"tenantCode\":null", http.Requests.Single(r => r.Request.RequestUri!.AbsolutePath.EndsWith("auth/token")).Body!);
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
        login.Login = "01012345678";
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
        Assert.Equal("Continue", shell.L["Continue"]);
    }

    private const string Stage = """
        {"mode":"STAGE","accounts":[
          {"tenantCode":"demo","tenantName":{"ar":"مدرسة النور"},"userId":"8d0c1a51-0001-4a6b-9c1d-0d5f0f3c7a01","displayName":"سارة","roleKey":"owner","roleName":{"ar":"المالك"}},
          {"tenantCode":"demo","tenantName":{"ar":"مدرسة النور"},"userId":"8d0c1a51-0002-4a6b-9c1d-0d5f0f3c7a01","displayName":"هدى","roleKey":"accountant","roleName":{"ar":"محاسب"}},
          {"tenantCode":"demo","tenantName":{"ar":"مدرسة النور"},"userId":"8d0c1a51-0003-4a6b-9c1d-0d5f0f3c7a01","displayName":"علي","roleKey":"accountant","roleName":{"ar":"محاسب"}},
          {"tenantCode":"demo-nursery","tenantName":{"ar":"حضانة البراعم"},"userId":"8d0c1a51-0004-4a6b-9c1d-0d5f0f3c7a01","displayName":"منى","roleKey":"owner","roleName":{"ar":"المالك"}}]}
        """;

    [Fact]
    public async Task Stage_signs_in_with_one_button_and_offers_one_account_per_role()
    {
        var http = new FakeHttp()
            .On("GET /api/v1/public/sign-in-mode", (_, _) => FakeHttp.Json(Stage))
            .On("POST /api/v1/auth/token", (_, _) => FakeHttp.Json(Tokens))
            .On("GET /api/v1/auth/me", (_, _) => FakeHttp.Json(Me))
            .On("GET /api/v1/auth/sessions", (_, _) => FakeHttp.Json("[]"));
        var (shell, _, tokens) = Create(http);
        var login = (LoginViewModel)shell.Current;
        await login.LoadModeAsync();
        Assert.True(login.IsStageStep);
        Assert.Equal(["مدرسة النور", "حضانة البراعم"], login.StageTenants.Select(t => t.Name));
        Assert.Equal("هدى", Assert.Single(login.StageRoles).Person);

        login.SelectedStageTenant = login.StageTenants[1];
        Assert.Empty(login.StageRoles);
        await login.EnterCommand.ExecuteAsync(null);
        Assert.IsType<HomeViewModel>(shell.Current);
        Assert.Equal("demo-nursery", tokens.TenantCode);
        var body = http.Requests.Single(r => r.Request.RequestUri!.AbsolutePath.EndsWith("auth/token")).Body!;
        Assert.Contains("\"grantType\":\"quick\"", body);
        Assert.Contains("8d0c1a51-0004", body);
    }

    [Fact]
    public async Task Beta_fills_in_the_code_it_was_given()
    {
        var http = new FakeHttp()
            .On("GET /api/v1/public/sign-in-mode", (_, _) => FakeHttp.Json("""{"mode":"BETA","accounts":[]}"""))
            .On("POST /api/v1/auth/phone/request", (_, _) => FakeHttp.Json("""{"challengeId":"8d0c1a51-3333-4a6b-9c1d-0d5f0f3c7a01","expiresAt":"2030-01-01T00:00:00Z","resendAfterSeconds":0,"code":"482913"}""", HttpStatusCode.Accepted));
        var (shell, _, _) = Create(http);
        var login = (LoginViewModel)shell.Current;
        await login.LoadModeAsync();
        Assert.True(login.IsBeta);
        Assert.True(login.IsPhoneStep);
        login.Phone = "01012345678";
        await login.SendCodeCommand.ExecuteAsync(null);
        Assert.Equal("482913", login.Code);
    }
}
