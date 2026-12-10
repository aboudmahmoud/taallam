using System.Net;
using System.Text.Json;
using Taallam.Desktop.Core.Api;
using Taallam.Desktop.Core.Auth;
using Taallam.Desktop.Core.Localization;
using Taallam.Desktop.Core.ViewModels;

namespace Taallam.Desktop.Core.Tests;

public sealed class PickupTests
{
    private const string Child = "8d0c1a51-0301-4a6b-9c1d-0d5f0f3c7a01";
    private const string Aunt = "8d0c1a51-0302-4a6b-9c1d-0d5f0f3c7a01";
    private const string Uncle = "8d0c1a51-0303-4a6b-9c1d-0d5f0f3c7a01";
    private const string Photo = "8d0c1a51-0304-4a6b-9c1d-0d5f0f3c7a01";

    private static (PickupViewModel Desk, FakeHttp Http) Desk(string people)
    {
        var l = new Localizer();
        l.SetLanguage("ar");
        var tokens = new TokenStore(TimeProvider.System);
        tokens.Save("demo", new TokenResponse("at", "rt", 600, "Bearer", null, false));
        var released = false;
        var http = new FakeHttp()
            .On("GET /api/v1/students", (_, _) => FakeHttp.Json($$"""{"items":[{"id":"{{Child}}","fullName":{"ar":"ليلى"},"hasMedicalAlert":false}]}"""))
            .On("GET /api/v1/nursery/pickup-authorizations", (_, _) => FakeHttp.Json(people))
            .On($"POST /api/v1/nursery/pickup-authorizations/{Aunt}/code", (_, _) => FakeHttp.Json("""{"expiresAt":"2030-01-01T10:10:00Z","code":null}""", HttpStatusCode.Created))
            .On($"GET /api/v1/files/{Photo}", (_, _) => FakeHttp.Json($$"""{"id":"{{Photo}}","fileName":"a.jpg","status":"READY","downloadUrl":"/api/v1/files/{{Photo}}/content?sig=x"}"""))
            .On($"GET /api/v1/files/{Photo}/content", (_, _) => new HttpResponseMessage(HttpStatusCode.OK) { Content = new ByteArrayContent([1, 2, 3]) })
            .On("POST /api/v1/nursery/pickups", (_, body) =>
            {
                using var b = JsonDocument.Parse(body!);
                if (b.RootElement.GetProperty("method").GetString() == "OTP" && b.RootElement.GetProperty("code").GetString() != "123456")
                    return FakeHttp.Json("""{"status":403,"code":"wrong-code"}""", HttpStatusCode.Forbidden);
                released = true;
                return FakeHttp.Json(Row(), HttpStatusCode.Created);
            })
            .On("GET /api/v1/nursery/pickups", (_, _) => FakeHttp.Json(released ? $"[{Row()}]" : "[]"));
        return (new PickupViewModel(new TaallamApi(new HttpClient(http) { BaseAddress = new Uri("http://api.test/") }, tokens, l), l, TimeProvider.System), http);
    }

    private static string Row() => $$"""{"id":"{{Photo}}","studentId":"{{Child}}","personName":"سعاد","method":"OTP","at":"2030-01-01T10:00:00Z"}""";

    private static string Person(string id, string name, string photo = "null") => $$"""{"id":"{{id}}","studentId":"{{Child}}","fullName":"{{name}}","phone":"+201001234567","photoFileId":{{photo}},"source":"ADDED"}""";

    private static async Task ChooseAsync(PickupViewModel desk)
    {
        await desk.LoadAsync();
        await desk.SearchCommand.ExecuteAsync(null);
        desk.Child = desk.Children.Single();
        await desk.Loading;
    }

    [Fact]
    public async Task A_wrong_code_keeps_the_child_and_the_right_one_releases()
    {
        var (desk, http) = Desk($"[{Person(Aunt, "سعاد")}]");
        await ChooseAsync(desk);
        Assert.False(desk.SendCodeCommand.CanExecute(null));
        desk.Person = desk.People.Single();
        Assert.False(desk.ConfirmPhotoCommand.CanExecute(null)); // no photo, so a match cannot be claimed
        await desk.SendCodeCommand.ExecuteAsync(null);
        Assert.NotNull(desk.Status);

        desk.Code = "٠٠٠٠٠٠";
        await desk.VerifyCodeCommand.ExecuteAsync(null);
        Assert.Contains("لا تسلّم", desk.Error);
        Assert.NotNull(desk.Child);
        Assert.Contains("\"code\":\"000000\"", http.Requests.Last(r => r.Request.RequestUri!.AbsolutePath.EndsWith("/pickups", StringComparison.Ordinal)).Body);

        desk.Code = "123456";
        await desk.VerifyCodeCommand.ExecuteAsync(null);
        Assert.Null(desk.Error);
        Assert.Contains("سعاد", desk.Status);
        Assert.Null(desk.Child);
        Assert.Empty(desk.People);
        Assert.Equal("ليلى", Assert.Single(desk.Today).Child);
    }

    [Fact]
    public async Task A_photo_is_confirmed_only_once_it_is_shown_and_belongs_to_the_chosen_person()
    {
        var (desk, _) = Desk($"[{Person(Aunt, "سعاد", $"\"{Photo}\"")},{Person(Uncle, "كريم")}]");
        await ChooseAsync(desk);
        desk.Person = desk.People[0];
        await desk.Loading;
        Assert.True(desk.ConfirmPhotoCommand.CanExecute(null));
        desk.Person = desk.People[1];
        Assert.Null(desk.Photo);
        Assert.False(desk.ConfirmPhotoCommand.CanExecute(null));
        desk.Person = desk.People[0];
        await desk.Loading;
        await desk.ConfirmPhotoCommand.ExecuteAsync(null);
        Assert.Null(desk.Error);
        Assert.Single(desk.Today);
    }

    [Fact]
    public async Task With_nobody_authorized_there_is_no_way_to_release()
    {
        var (desk, _) = Desk("[]");
        await ChooseAsync(desk);
        Assert.True(desk.Nobody);
        Assert.False(desk.VerifyCodeCommand.CanExecute(null));
        Assert.False(desk.ConfirmPhotoCommand.CanExecute(null));
    }

    [Fact]
    public void An_institutions_star_does_not_cover_the_platform()
    {
        Assert.False(Permissions.Allows(["*"], "platform:tenant:view"));
        Assert.True(Permissions.Allows(["platform:*"], "platform:tenant:view"));
        Assert.True(Permissions.Allows(["*"], "people:student:view"));
    }
}
