using System.Net;
using System.Text;
using System.Text.Json;
using Taallam.Desktop.Core.Api;
using Taallam.Desktop.Core.Auth;
using Taallam.Desktop.Core.Devices;
using Taallam.Desktop.Core.Localization;
using Taallam.Desktop.Core.ViewModels;

namespace Taallam.Desktop.Core.Tests;

public sealed class FrontOfficeTests
{
    private const string Branch = "8d0c1a51-0000-4a6b-9c1d-0d5f0f3c7a01";
    private const string Year = "8d0c1a51-0001-4a6b-9c1d-0d5f0f3c7a01";
    private const string Grade = "8d0c1a51-0002-4a6b-9c1d-0d5f0f3c7a01";
    private const string ClassA = "8d0c1a51-0003-4a6b-9c1d-0d5f0f3c7a01";
    private const string Open = "8d0c1a51-0004-4a6b-9c1d-0d5f0f3c7a01";
    private const string Accepted = "8d0c1a51-0005-4a6b-9c1d-0d5f0f3c7a01";
    private const string AppId = "8d0c1a51-0006-4a6b-9c1d-0d5f0f3c7a01";
    private const string Student = "8d0c1a51-0007-4a6b-9c1d-0d5f0f3c7a01";

    private sealed class RecordingOpener : IDocumentOpener
    {
        public List<(byte[] Content, string Name)> Opened { get; } = [];

        public Task OpenAsync(byte[] content, string fileName, CancellationToken ct = default)
        {
            Opened.Add((content, fileName));
            return Task.CompletedTask;
        }
    }

    private static TaallamApi Api(FakeHttp http, Localizer l)
    {
        var tokens = new TokenStore(TimeProvider.System);
        tokens.Save("demo", new TokenResponse("at", "rt", 600, "Bearer", null, false));
        return new TaallamApi(new HttpClient(http) { BaseAddress = new Uri("http://api.test/") }, tokens, l);
    }

    private static string App(string stage, string status) => $$$"""
        {"id":"{{{AppId}}}","number":"APP-26-00001","branchId":"{{{Branch}}}","academicYearId":"{{{Year}}}","targetGradeNodeId":"{{{Grade}}}",
         "applicant":{"branchId":"{{{Branch}}}","fullName":{"ar":"ليلى"},"birthDate":"2020-03-01","gender":"FEMALE"},
         "guardian":{"fullName":{"ar":"منى"},"phone":"+201012345678"},"stageId":"{{{stage}}}","status":"{{{status}}}","submittedAt":"2026-12-01T08:00:00Z","interviews":[]}
        """;

    [Fact]
    public async Task Search_shows_students_and_prints_the_signed_card()
    {
        var pdf = Encoding.ASCII.GetBytes("%PDF-1.7 card");
        var http = new FakeHttp()
            .On("GET /api/v1/students", (_, _) => FakeHttp.Json($$$"""{"items":[{"id":"{{{Student}}}","studentCode":"26MAIN00001","fullName":{"ar":"يوسف"},"className":{"ar":"الأول أ"},"hasMedicalAlert":true}],"nextCursor":null}"""))
            .On($"GET /api/v1/students/{Student}", (_, _) => FakeHttp.Json($$$"""
                {"id":"{{{Student}}}","branchId":"{{{Branch}}}","studentCode":"26MAIN00001","fullName":{"ar":"يوسف"},"birthDate":"2019-05-02","nationalIdMasked":"**********0023",
                 "guardians":[{"relation":"FATHER","isPrimary":true,"guardian":{"fullName":{"ar":"أحمد"},"phone":"+201012345678"}}],"siblings":[]}
                """))
            .On($"GET /api/v1/students/{Student}/id-card", (_, _) => new HttpResponseMessage(HttpStatusCode.OK) { Content = new ByteArrayContent(pdf) });
        var l = new Localizer();
        var opener = new RecordingOpener();
        var vm = new StudentsViewModel(Api(http, l), l, opener) { Query = " يوسف " };

        await vm.SearchCommand.ExecuteAsync(null);
        var row = Assert.Single(vm.Results);
        Assert.True(row.MedicalAlert);
        Assert.Equal("q=%D9%8A%D9%88%D8%B3%D9%81", http.Requests[0].Request.RequestUri!.Query.Split('&')[1]);

        vm.Selected = row;
        await WaitUntil(() => vm.Detail is not null);
        Assert.Contains("**********0023", vm.DetailFacts);
        Assert.Equal("أب", Assert.Single(vm.Guardians).Relation);

        await vm.PrintCardCommand.ExecuteAsync(null);
        var (content, name) = Assert.Single(opener.Opened);
        Assert.Equal(pdf, content);
        Assert.Equal("id-card-26MAIN00001.pdf", name);
        Assert.Contains("format=PDF", http.Requests[^1].Request.RequestUri!.Query);
        Assert.Null(vm.Error);
    }

    [Fact]
    public async Task Admissions_desk_registers_accepts_and_enrolls()
    {
        var stage = Open;
        var status = "OPEN";
        var http = new FakeHttp()
            .On("GET /api/v1/branches", (_, _) => FakeHttp.Json($$$"""[{"id":"{{{Branch}}}","code":"MAIN","name":{"ar":"الرئيسي"}}]"""))
            .On("GET /api/v1/academic-years", (_, _) => FakeHttp.Json($$$"""[{"id":"{{{Year}}}","branchId":"{{{Branch}}}","name":{"ar":"2026/2027"},"startsOn":"2026-09-01","endsOn":"2027-06-30","status":"ACTIVE"}]"""))
            .On("GET /api/v1/admissions/stages", (_, _) => FakeHttp.Json($$$"""[{"id":"{{{Open}}}","key":"new","name":{"ar":"جديد"},"ordinal":1,"terminal":false},{"id":"{{{Accepted}}}","key":"accepted","name":{"ar":"مقبول"},"ordinal":5,"terminal":false}]"""))
            .On("GET /api/v1/structure/nodes", (_, _) => FakeHttp.Json($$$"""[{"id":"8d0c1a51-0009-4a6b-9c1d-0d5f0f3c7a01","code":"PRI","name":{"ar":"ابتدائي"},"children":[{"id":"{{{Grade}}}","code":"G1","name":{"ar":"الأول"},"children":[]}]}]"""))
            .On("GET /api/v1/classes", (_, _) => FakeHttp.Json($$$"""[{"id":"{{{ClassA}}}","gradeNodeId":"{{{Grade}}}","academicYearId":"{{{Year}}}","code":"G1-A","name":{"ar":"الأول أ"},"capacity":30,"enrolledCount":12}]"""))
            .On("GET /api/v1/admissions/applications", (_, _) => FakeHttp.Json($$$"""{"items":[{{{App(stage, status)}}}],"nextCursor":null}"""))
            .On("POST /api/v1/admissions/applications", (_, _) => FakeHttp.Json(App(Open, "OPEN"), HttpStatusCode.Created))
            .On($"POST /api/v1/admissions/applications/{AppId}/transition", (_, _) => { stage = Accepted; status = "ACCEPTED"; return FakeHttp.Json(App(stage, status)); })
            .On($"POST /api/v1/admissions/applications/{AppId}/enroll", (_, _) => FakeHttp.Json($$$"""{"id":"{{{Student}}}","branchId":"{{{Branch}}}","studentCode":"26MAIN00002","fullName":{"ar":"ليلى"}}"""));
        var l = new Localizer();
        var vm = new AdmissionsViewModel(Api(http, l), l);
        await vm.LoadAsync();
        Assert.True(vm.Ready);
        Assert.Equal("الأول", Assert.Single(vm.Grades).Label); // only leaves (grades), not stages

        // Missing fields are caught before calling the server.
        await vm.SubmitCommand.ExecuteAsync(null);
        Assert.Equal(l["FillRequired"], vm.Error);

        vm.ApplicantName = "ليلى";
        vm.BirthDate = new DateTimeOffset(2020, 3, 1, 0, 0, 0, TimeSpan.Zero);
        vm.Female = true;
        vm.Grade = vm.Grades[0];
        vm.GuardianPhone = "01012345678";
        await vm.SubmitCommand.ExecuteAsync(null);
        Assert.Null(vm.Error);
        Assert.Contains("APP-26-00001", vm.Status);
        using (var body = JsonDocument.Parse(http.Requests.Last(r => r.Request.Method == HttpMethod.Post).Body!))
        {
            Assert.Equal("FEMALE", body.RootElement.GetProperty("applicant").GetProperty("gender").GetString());
            Assert.Equal("2020-03-01", body.RootElement.GetProperty("applicant").GetProperty("birthDate").GetString());
            Assert.Equal(Branch, body.RootElement.GetProperty("applicant").GetProperty("branchId").GetString());
        }
        Assert.Equal("", vm.ApplicantName); // form cleared for the next family

        vm.Selected = vm.Applications[0];
        Assert.True(vm.CanAccept);
        Assert.False(vm.CanEnroll);
        await vm.AcceptCommand.ExecuteAsync(null);
        Assert.True(vm.CanEnroll);
        Assert.Equal("الأول أ (12/30)", Assert.Single(vm.Classes).Label);

        vm.TargetClass = vm.Classes[0];
        await vm.EnrollCommand.ExecuteAsync(null);
        Assert.Null(vm.Error);
        Assert.Contains("26MAIN00002", vm.Status);
        Assert.Contains(ClassA, http.Requests.Last(r => r.Request.RequestUri!.AbsolutePath.EndsWith("/enroll")).Body);
    }

    [Fact]
    public async Task Server_problem_codes_become_localized_messages()
    {
        var http = new FakeHttp().On("GET /api/v1/students", (_, _) => FakeHttp.Json("""{"status":403,"code":"forbidden"}""", HttpStatusCode.Forbidden));
        var l = new Localizer();
        var vm = new StudentsViewModel(Api(http, l), l, new RecordingOpener());
        await vm.SearchCommand.ExecuteAsync(null);
        Assert.Equal("ليس لديك صلاحية لهذا الإجراء", vm.Error);
    }

    [Theory]
    [InlineData("*", "people:student:view", true)]
    [InlineData("people:*", "people:student:view", true)]
    [InlineData("people:*:view", "people:student:view", true)]
    [InlineData("people:*:view", "people:student:update", false)]
    [InlineData("admissions:*", "people:student:view", false)]
    [InlineData("people:student:view", "people:student:view", true)]
    public void Permission_matching_follows_the_server(string granted, string required, bool expected) =>
        Assert.Equal(expected, Permissions.Matches(granted, required));

    private static async Task WaitUntil(Func<bool> condition)
    {
        for (var i = 0; i < 200 && !condition(); i++) await Task.Delay(10);
        Assert.True(condition());
    }
}
