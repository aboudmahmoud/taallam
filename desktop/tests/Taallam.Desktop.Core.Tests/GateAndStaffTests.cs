using System.Net;
using System.Text.Json;
using Taallam.Desktop.Core.Api;
using Taallam.Desktop.Core.Auth;
using Taallam.Desktop.Core.Localization;
using Taallam.Desktop.Core.ViewModels;

namespace Taallam.Desktop.Core.Tests;

public sealed class GateAndStaffTests
{
    private const string Student = "8d0c1a51-0007-4a6b-9c1d-0d5f0f3c7a01";
    private const string Staff = "8d0c1a51-0008-4a6b-9c1d-0d5f0f3c7a01";

    private sealed class ManualClock(DateTimeOffset start) : TimeProvider
    {
        public DateTimeOffset Now { get; set; } = start;
        public override DateTimeOffset GetUtcNow() => Now;
    }

    private static Localizer Lang(string language)
    {
        var l = new Localizer();
        l.SetLanguage(language);
        return l;
    }

    private static TaallamApi Api(FakeHttp http, Localizer l)
    {
        var tokens = new TokenStore(TimeProvider.System);
        tokens.Save("demo", new TokenResponse("at", "rt", 600, "Bearer", null, false));
        return new TaallamApi(new HttpClient(http) { BaseAddress = new Uri("http://api.test/") }, tokens, l);
    }

    private static string Record(string status, int? late = null) =>
        $$$"""{"id":"{{{Guid.NewGuid()}}}","studentId":"{{{Student}}}","status":"{{{status}}}","minutesLate":{{{(late?.ToString() ?? "null")}}},"source":"QR","version":1}""";

    private static FakeHttp Student_lookup(FakeHttp http) =>
        http.On($"GET /api/v1/students/{Student}", (_, _) => FakeHttp.Json($$$"""{"id":"{{{Student}}}","branchId":"{{{Staff}}}","fullName":{"ar":"يوسف","en":"Youssef"}}"""));

    [Fact]
    public async Task Scan_shows_the_student_and_a_double_read_counts_once()
    {
        var l = Lang("ar");
        var http = Student_lookup(new FakeHttp().On("POST /api/v1/attendance/scan", (_, _) => FakeHttp.Json(Record("LATE", 12))));
        var clock = new ManualClock(new DateTimeOffset(2026, 12, 10, 6, 20, 0, TimeSpan.Zero));
        var gate = new GateKioskViewModel(Api(http, l), l, clock, canLookUpStudents: true) { Input = "  TA1.payload.sig \n" };

        await gate.ScanCommand.ExecuteAsync(null);
        Assert.Equal("", gate.Input);
        Assert.Equal("يوسف", gate.Last!.Name);
        Assert.Equal("متأخر 12 دقيقة", gate.Last.Result);
        Assert.Equal(ScanKind.Late, gate.Last.Kind);
        using var body = JsonDocument.Parse(http.Requests.First(r => r.Request.RequestUri!.AbsolutePath == "/api/v1/attendance/scan").Body!);
        Assert.Equal("TA1.payload.sig", body.RootElement.GetProperty("qrPayload").GetString());
        Assert.Equal("IN", body.RootElement.GetProperty("direction").GetString());

        // The scanner fires twice: the second read within the window is not sent.
        clock.Now = clock.Now.AddSeconds(5);
        gate.Input = "TA1.payload.sig";
        await gate.ScanCommand.ExecuteAsync(null);
        Assert.Equal(ScanKind.Repeated, gate.Last!.Kind);
        Assert.Equal(1, http.Requests.Count(r => r.Request.RequestUri!.AbsolutePath == "/api/v1/attendance/scan"));

        // Leaving is a separate event; the name comes from the cache.
        gate.Departure = true;
        gate.Input = "TA1.payload.sig";
        await gate.ScanCommand.ExecuteAsync(null);
        Assert.Equal(2, http.Requests.Count(r => r.Request.RequestUri!.AbsolutePath == "/api/v1/attendance/scan"));
        Assert.Equal(1, http.Requests.Count(r => r.Request.RequestUri!.AbsolutePath.StartsWith("/api/v1/students/")));
        Assert.Equal(3, gate.Recent.Count);
    }

    [Fact]
    public async Task Offline_scans_are_kept_and_sent_later_with_their_original_time()
    {
        var l = Lang("en");
        var online = false;
        var http = Student_lookup(new FakeHttp().On("POST /api/v1/attendance/scan", (_, body) =>
        {
            if (!online) throw new HttpRequestException("no route to host");
            return body!.Contains("forged") ? FakeHttp.Json("""{"code":"invalid-card"}""", HttpStatusCode.UnprocessableEntity) : FakeHttp.Json(Record("PRESENT"));
        }));
        var clock = new ManualClock(new DateTimeOffset(2026, 12, 10, 5, 55, 0, TimeSpan.Zero));
        var gate = new GateKioskViewModel(Api(http, l), l, clock, canLookUpStudents: true) { Input = "TA1.a.sig" };

        await gate.ScanCommand.ExecuteAsync(null);
        Assert.Equal(ScanKind.Queued, gate.Last!.Kind);
        Assert.True(gate.HasPending);
        clock.Now = clock.Now.AddMinutes(1);
        gate.Input = "TA1.forged.sig";
        await gate.ScanCommand.ExecuteAsync(null);
        Assert.Equal(2, gate.PendingCount);
        Assert.Equal("2 waiting to be sent", gate.PendingText);

        online = true;
        clock.Now = clock.Now.AddMinutes(30);
        await gate.RetryCommand.ExecuteAsync(null);
        Assert.Equal(0, gate.PendingCount);
        Assert.False(gate.HasPending);
        var sent = http.Requests.Where(r => r.Request.RequestUri!.AbsolutePath == "/api/v1/attendance/scan" && r.Body is not null).Select(r => JsonDocument.Parse(r.Body!)).ToList();
        // Sent with the time each card was read, not the time the connection came back.
        Assert.Equal(new DateTimeOffset(2026, 12, 10, 5, 55, 0, TimeSpan.Zero), sent[^2].RootElement.GetProperty("scannedAt").GetDateTimeOffset());
        Assert.Equal(new DateTimeOffset(2026, 12, 10, 5, 56, 0, TimeSpan.Zero), sent[^1].RootElement.GetProperty("scannedAt").GetDateTimeOffset());
        Assert.Equal("Invalid card", gate.Recent[0].Result);
        Assert.Equal("Youssef", gate.Recent[1].Name);
        Assert.Equal("Present", gate.Recent[1].Result);
    }

    [Fact]
    public async Task Staff_check_in_reports_the_time_and_refreshes_the_office_list()
    {
        var l = Lang("en");
        var checkIn = new DateTimeOffset(2026, 12, 10, 5, 45, 0, TimeSpan.Zero);
        var http = new FakeHttp()
            .On("POST /api/v1/staff-attendance", (_, _) => FakeHttp.Json($$$"""{"id":"{{{Guid.NewGuid()}}}","staffId":"{{{Staff}}}","onDate":"2026-12-10","checkIn":"{{{checkIn:O}}}","status":"PRESENT"}"""))
            .On("GET /api/v1/staff-attendance", (_, _) => FakeHttp.Json($$$"""[{"id":"{{{Guid.NewGuid()}}}","staffId":"{{{Staff}}}","onDate":"2026-12-10","checkIn":"{{{checkIn:O}}}","status":"LATE"}]"""))
            .On("GET /api/v1/staff", (_, _) => FakeHttp.Json($$$"""{"items":[{"id":"{{{Staff}}}","staffCode":"S1","fullName":{"ar":"سلمى","en":"Salma"}}]}"""));
        var vm = new StaffAttendanceViewModel(Api(http, l), l, new ManualClock(checkIn), canCheck: true, canViewAll: true);

        await vm.CheckInCommand.ExecuteAsync(null);
        Assert.Null(vm.Error);
        Assert.Equal($"Checked in at {checkIn.ToLocalTime():HH:mm}", vm.Status);
        var row = Assert.Single(vm.Today);
        Assert.Equal("Salma", row.Name);
        Assert.Equal("Late", row.Status);
        Assert.Equal("—", row.CheckOut);
        using var body = JsonDocument.Parse(http.Requests.First(r => r.Request.Method == HttpMethod.Post).Body!);
        Assert.Equal("IN", body.RootElement.GetProperty("direction").GetString());
        var query = http.Requests.First(r => r.Request.Method == HttpMethod.Get && r.Request.RequestUri!.AbsolutePath == "/api/v1/staff-attendance").Request.RequestUri!.Query;
        Assert.Contains($"from={DateOnly.FromDateTime(checkIn.ToLocalTime().DateTime):yyyy-MM-dd}", query);
    }
}
