using System.Net;
using System.Text.Json;
using Taallam.Desktop.Core.Api;
using Taallam.Desktop.Core.Auth;
using Taallam.Desktop.Core.Devices;
using Taallam.Desktop.Core.Localization;
using Taallam.Desktop.Core.ViewModels;

namespace Taallam.Desktop.Core.Tests;

public sealed class TutoringDeskTests
{
    private const string Session1 = "8d0c1a51-0201-4a6b-9c1d-0d5f0f3c7a01";
    private const string Session2 = "8d0c1a51-0202-4a6b-9c1d-0d5f0f3c7a01";
    private const string Offering = "8d0c1a51-0203-4a6b-9c1d-0d5f0f3c7a01";
    private const string PaidSeat = "8d0c1a51-0204-4a6b-9c1d-0d5f0f3c7a01";
    private const string UnpaidSeat = "8d0c1a51-0205-4a6b-9c1d-0d5f0f3c7a01";
    private const string Learner = "8d0c1a51-0206-4a6b-9c1d-0d5f0f3c7a01";
    private const string Me = "8d0c1a51-0207-4a6b-9c1d-0d5f0f3c7a01";

    private sealed class NoOpener : IDocumentOpener
    {
        public Task OpenAsync(byte[] content, string fileName, CancellationToken ct = default) => Task.CompletedTask;
    }

    private static Localizer Lang()
    {
        var l = new Localizer();
        l.SetLanguage("ar");
        return l;
    }

    private static (TaallamApi Api, TokenStore Tokens) Api(FakeHttp http, Localizer l)
    {
        var tokens = new TokenStore(TimeProvider.System);
        tokens.Save("demo", new TokenResponse("at", "rt", 600, "Bearer", null, false));
        return (new TaallamApi(new HttpClient(http) { BaseAddress = new Uri("http://api.test/") }, tokens, l), tokens);
    }

    private static string Seat(string id, string session, string status, bool paid, string name) =>
        $$"""{"id":"{{id}}","sessionId":"{{session}}","learnerId":"{{Learner}}","status":"{{status}}","learnerName":"{{name}}","paid":{{(paid ? "true" : "false")}},"invoiceId":"{{Me}}","price":{"amountMinor":15000,"currency":"EGP"} }""";

    private static FakeHttp Server(string features = """{"tutoring":true}""")
    {
        var attended = false;
        return new FakeHttp()
            .On("GET /api/v1/tutoring/offerings", (_, _) => FakeHttp.Json($$"""
                [{"id":"{{Offering}}","title":{"ar":"رياضيات"},"upcomingSessions":[
                {"id":"{{Session2}}","startsAt":"2030-01-08T15:00:00Z","endsAt":"2030-01-08T16:30:00Z"},
                {"id":"{{Session1}}","startsAt":"2030-01-01T15:00:00Z","endsAt":"2030-01-01T16:30:00Z"}]}]
                """))
            .On("GET /api/v1/tutoring/bookings", (r, _) => FakeHttp.Json(r.RequestUri!.Query.Contains(Session1, StringComparison.Ordinal)
                ? $"[{Seat(PaidSeat, Session1, attended ? "ATTENDED" : "CONFIRMED", true, "يوسف")},{Seat(UnpaidSeat, Session1, "CONFIRMED", false, "مريم")},{Seat(Offering, Session1, "CANCELLED", false, "علي")}]"
                : "[]"))
            .On("POST /api/v1/tutoring/check-ins", (_, body) =>
            {
                using var b = JsonDocument.Parse(body!);
                if (b.RootElement.TryGetProperty("qrPayload", out var qr) && qr.GetString() == "TQ1.unpaid")
                    return FakeHttp.Json("""{"status":422,"code":"payment-due"}""", HttpStatusCode.UnprocessableEntity);
                attended = true;
                return FakeHttp.Json(Seat(PaidSeat, Session1, "ATTENDED", true, "يوسف"));
            })
            .On("GET /api/v1/auth/me", (_, _) => FakeHttp.Json($$"""
                {"user":{"id":"{{Me}}","displayName":"سارة","status":"ACTIVE","locale":"ar","mfaEnabled":false},
                "tenant":{"tenantCode":"demo","name":{"ar":"مركز النور"},"institutionType":"TUTORING","currency":"EGP","timeZone":"Africa/Cairo"},
                "contexts":[],"permissions":["tutoring:booking:check-in","finance:payment:collect"],"features":{{features}}}
                """))
            .On("GET /api/v1/auth/sessions", (_, _) => FakeHttp.Json("[]"))
            .On("GET /api/v1/branches", (_, _) => FakeHttp.Json($$"""[{"id":"{{Offering}}","code":"MAIN","name":{"ar":"الرئيسي"} }]"""))
            .On("GET /api/v1/cashier-shifts", (_, _) => FakeHttp.Json("[]"))
            .On($"GET /api/v1/students/{Learner}/ledger", (_, _) => FakeHttp.Json($$"""{"studentId":"{{Learner}}","balance":{"amountMinor":15000,"currency":"EGP"},"overdue":{"amountMinor":0,"currency":"EGP"} }"""))
            .On("GET /api/v1/invoices", (_, _) => FakeHttp.Json($$"""
                {"items":[{"id":"{{Me}}","number":"INV-9","studentId":"{{Learner}}","dueOn":"2030-01-01","total":{"amountMinor":15000,"currency":"EGP"},"paid":{"amountMinor":0,"currency":"EGP"},"balance":{"amountMinor":15000,"currency":"EGP"},"status":"OPEN"}]}
                """));
    }

    [Fact]
    public async Task Opens_on_the_next_session_and_checks_in_by_code()
    {
        var l = Lang();
        var http = Server();
        var desk = new TutoringDeskViewModel(Api(http, l).Api, l);
        await desk.LoadAsync();
        Assert.Equal(Guid.Parse(Session1), desk.Session!.Id);
        Assert.Equal(["يوسف", "مريم"], desk.Seats.Select(s => s.Name));
        Assert.True(desk.Seats[0].CanCheckIn);
        Assert.False(desk.Seats[1].CanCheckIn);
        Assert.False(desk.Seats[1].CanCollect); // no cashier's counter for this user

        desk.Input = " TQ1.ok \n";
        await desk.ScanCommand.ExecuteAsync(null);
        Assert.Equal("", desk.Input);
        Assert.Null(desk.Error);
        Assert.Contains("يوسف", desk.Status);
        Assert.Equal("ATTENDED", desk.Seats[0].Booking.Status);

        desk.Input = "TQ1.unpaid";
        await desk.ScanCommand.ExecuteAsync(null);
        Assert.Null(desk.Status);
        Assert.Contains("الخزينة", desk.Error);
    }

    [Fact]
    public async Task An_unpaid_seat_opens_the_learners_account_at_the_cashier()
    {
        var l = Lang();
        var (api, tokens) = Api(Server(), l);
        var home = new HomeViewModel(api, tokens, l, new NoOpener());
        await home.LoadAsync();
        var row = home.Tutoring!.Seats.Single(s => s.CanCollect);

        await home.Tutoring.CollectCommand.ExecuteAsync(row);

        Assert.True(home.CashierOpen);
        Assert.Equal("مريم", home.Cashier!.Student!.FullName.Ar);
        Assert.Equal("INV-9", Assert.Single(home.Cashier.Invoices).Number);
        Assert.Equal("150.00", home.Cashier.Amount);
    }

    [Fact]
    public async Task There_is_no_desk_where_tutoring_is_off()
    {
        var l = Lang();
        var (api, tokens) = Api(Server("{}"), l);
        var home = new HomeViewModel(api, tokens, l, new NoOpener());
        await home.LoadAsync();
        Assert.Null(home.Tutoring);
        Assert.NotNull(home.Cashier);
    }
}
