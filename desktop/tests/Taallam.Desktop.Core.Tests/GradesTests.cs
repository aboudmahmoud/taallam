using System.Net;
using System.Text.Json;
using Taallam.Desktop.Core.Api;
using Taallam.Desktop.Core.Auth;
using Taallam.Desktop.Core.Devices;
using Taallam.Desktop.Core.Localization;
using Taallam.Desktop.Core.ViewModels;

namespace Taallam.Desktop.Core.Tests;

/// <summary>Step 7.10: bulk grade entry and report card printing on the office PC.</summary>
public sealed class GradesTests
{
    private const string Assessment = "7d0c1a51-0001-4a6b-9c1d-0d5f0f3c7a01";
    private const string Ali = "7d0c1a51-0002-4a6b-9c1d-0d5f0f3c7a01";
    private const string Basma = "7d0c1a51-0003-4a6b-9c1d-0d5f0f3c7a01";
    private const string Camelia = "7d0c1a51-0004-4a6b-9c1d-0d5f0f3c7a01";
    private const string Branch = "7d0c1a51-0005-4a6b-9c1d-0d5f0f3c7a01";
    private const string Year = "7d0c1a51-0006-4a6b-9c1d-0d5f0f3c7a01";
    private const string Month = "7d0c1a51-0007-4a6b-9c1d-0d5f0f3c7a01";
    private const string ClassA = "7d0c1a51-0008-4a6b-9c1d-0d5f0f3c7a01";
    private const string ClassB = "7d0c1a51-0009-4a6b-9c1d-0d5f0f3c7a01";

    private sealed class RecordingOpener : IDocumentOpener
    {
        public List<string> Opened { get; } = [];

        public Task OpenAsync(byte[] content, string fileName, CancellationToken ct = default)
        {
            Opened.Add(fileName);
            return Task.CompletedTask;
        }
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

    private static string Row(string id, string name, string? value, int version, string? special = null) =>
        $$$"""{"markId":"{{{Guid.NewGuid()}}}","student":{"id":"{{{id}}}","studentCode":"S-{{{id[..4]}}}","fullName":{"ar":"{{{name}}}"},"hasMedicalAlert":false},"value":{{{value ?? "null"}}},"special":{{{(special is null ? "null" : $"\"{special}\"")}}},"version":{{{version}}},"source":"MANUAL"}""";

    private static string Sheet(string etag, params string[] rows) =>
        $$$"""{"assessment":{"id":"{{{Assessment}}}","teachingAssignmentId":"{{{Guid.NewGuid()}}}","categoryKey":"MONTHLY","gradingPeriodId":"{{{Month}}}","title":{"ar":"الشهري"},"maxMarks":20,"batchStatus":"DRAFT"},"status":"DRAFT","etag":{{{JsonSerializer.Serialize(etag)}}},"rows":[{{{string.Join(",", rows)}}}]}""";

    [Theory]
    [InlineData("17.5", true, 17.5, null)]
    [InlineData("١٧٫٥", true, 17.5, null)]
    [InlineData("۱۸", true, 18.0, null)]
    [InlineData("12,25", true, 12.25, null)]
    [InlineData("غ", true, null, "ABS")]
    [InlineData("abs", true, null, "ABS")]
    [InlineData("ع", true, null, "EXC")]
    [InlineData("غش", true, null, "CHEAT")]
    [InlineData("  ", true, null, null)]
    [InlineData("12.345", false, null, null)]
    [InlineData("-3", false, null, null)]
    [InlineData("عشرة", false, null, null)]
    public void Reads_marks_typed_in_either_language(string text, bool ok, double? value, string? special)
    {
        Assert.Equal(ok, GradeEntryViewModel.Parse(text, out var v, out var s));
        if (!ok) return;
        Assert.Equal(value is null ? null : (decimal?)value, v);
        Assert.Equal(special, s);
    }

    [Fact]
    public async Task Pasted_column_fills_from_the_chosen_row_and_only_changed_rows_are_saved_with_the_etag()
    {
        var l = Lang("ar");
        var http = new FakeHttp()
            .On("GET /api/v1/assessments", (_, _) => FakeHttp.Json($$$"""[{"id":"{{{Assessment}}}","teachingAssignmentId":"{{{Guid.NewGuid()}}}","categoryKey":"MONTHLY","gradingPeriodId":"{{{Month}}}","title":{"ar":"الشهري"},"maxMarks":20,"batchStatus":"DRAFT","heldOn":"2026-12-01"}]"""))
            .On($"GET /api/v1/assessments/{Assessment}/marks", (_, _) => FakeHttp.Json(Sheet("\"3\"", Row(Ali, "علي", "15", 1), Row(Basma, "بسمة", null, 0), Row(Camelia, "كاميليا", null, 0))))
            .On($"PUT /api/v1/assessments/{Assessment}/marks", (_, _) => FakeHttp.Json(Sheet("\"4\"", Row(Ali, "علي", "15", 1), Row(Basma, "بسمة", "18", 1), Row(Camelia, "كاميليا", null, 1, "ABS"))));
        var vm = new GradeEntryViewModel(Api(http, l), l);
        await vm.LoadAsync();
        Assert.Single(vm.Assessments);
        await vm.OpenAsync(Guid.Parse(Assessment));
        Assert.True(vm.CanEdit);
        Assert.Equal(["بسمة", "علي", "كاميليا"], vm.Cells.Select(c => c.StudentName)); // name order

        // Copied from a spreadsheet: two lines, extra columns ignored; starts at Basma's row (the first).
        vm.SelectedCell = vm.Cells[0];
        vm.PasteText = "١٨\tبسمة\r\n15\tعلي\r\n";
        vm.FillPastedCommand.Execute(null);
        Assert.Equal("", vm.PasteText);
        vm.Cells[2].Text = "25";
        Assert.Equal(l.Format("Grades.OverMax", "20"), vm.Cells[2].Problem);
        await vm.SaveAsync();
        Assert.Equal(l["Grades.FixFirst"], vm.Error);
        Assert.DoesNotContain(http.Requests, r => r.Request.Method == HttpMethod.Put);

        vm.Cells[2].Text = "غ";
        Assert.Null(vm.Cells[2].Problem);
        Assert.Equal(2, vm.ChangedCount); // Ali's pasted 15 equals what was saved
        vm.Error = null;
        await vm.SaveAsync();

        Assert.Null(vm.Error);
        var put = http.Requests.Single(r => r.Request.Method == HttpMethod.Put);
        Assert.Equal("\"3\"", put.Request.Headers.GetValues("If-Match").Single());
        var sent = JsonDocument.Parse(put.Body!).RootElement.EnumerateArray().ToList();
        Assert.Equal([Basma, Camelia], sent.Select(e => e.GetProperty("studentId").GetString()));
        Assert.Equal(18m, sent[0].GetProperty("value").GetDecimal());
        Assert.Equal("ABS", sent[1].GetProperty("special").GetString());
        Assert.Equal(0, sent[0].GetProperty("baseVersion").GetInt64());
        Assert.Equal(0, vm.ChangedCount);
        Assert.Equal("غ", vm.Cells[2].Text);
    }

    [Fact]
    public async Task A_concurrent_save_keeps_own_edits_that_do_not_collide_and_flags_the_rest()
    {
        var l = Lang("en");
        var reloads = 0;
        var http = new FakeHttp()
            .On($"GET /api/v1/assessments/{Assessment}/marks", (_, _) => reloads++ == 0
                ? FakeHttp.Json(Sheet("\"3\"", Row(Ali, "Ali", "10", 1), Row(Basma, "Basma", "11", 1)))
                : FakeHttp.Json(Sheet("\"5\"", Row(Ali, "Ali", "12", 2), Row(Basma, "Basma", "11", 1)))) // someone changed Ali
            .On($"PUT /api/v1/assessments/{Assessment}/marks", (_, _) => FakeHttp.Json("""{"code":"stale-version","status":409}""", HttpStatusCode.Conflict));
        var vm = new GradeEntryViewModel(Api(http, l), l);
        await vm.OpenAsync(Guid.Parse(Assessment));
        vm.Cells.Single(c => c.StudentName == "Ali").Text = "14";
        vm.Cells.Single(c => c.StudentName == "Basma").Text = "19";
        await vm.SaveAsync();

        Assert.Equal(l["Grades.Conflict"], vm.Error);
        var ali = vm.Cells.Single(c => c.StudentName == "Ali");
        var basma = vm.Cells.Single(c => c.StudentName == "Basma");
        Assert.True(ali.Conflict);
        Assert.Equal("12", ali.Text); // the other person's value is shown…
        Assert.Equal(l.Format("Grades.ChangedElsewhere", "14"), ali.Problem); // …with what was typed here
        Assert.False(basma.Conflict);
        Assert.Equal("19", basma.Text);
        Assert.Equal(1, vm.ChangedCount);
    }

    [Fact]
    public async Task Issues_then_prints_one_pdf_per_class_and_retries_a_failed_class()
    {
        var l = Lang("ar");
        var polls = 0;
        var missingB = true;
        var http = new FakeHttp()
            .On("GET /api/v1/branches", (_, _) => FakeHttp.Json($$$"""[{"id":"{{{Branch}}}","code":"MAIN","name":{"ar":"الرئيسي"}}]"""))
            .On("GET /api/v1/academic-years", (_, _) => FakeHttp.Json($$$"""[{"id":"{{{Year}}}","branchId":"{{{Branch}}}","name":{"ar":"2026/2027"},"startsOn":"2026-09-01","endsOn":"2027-06-30","status":"ACTIVE"}]"""))
            .On($"GET /api/v1/academic-years/{Year}/grading-periods", (_, _) => FakeHttp.Json($$$"""[{"id":"{{{Month}}}","kind":"MONTH","name":{"ar":"أكتوبر"},"startsOn":"2026-10-01","endsOn":"2026-10-31"}]"""))
            .On("GET /api/v1/classes", (_, _) => FakeHttp.Json($$$"""
                [{"id":"{{{ClassA}}}","gradeNodeId":"{{{Guid.NewGuid()}}}","academicYearId":"{{{Year}}}","code":"G1-A","name":{"ar":"الأول أ"},"capacity":30,"enrolledCount":2},
                 {"id":"{{{ClassB}}}","gradeNodeId":"{{{Guid.NewGuid()}}}","academicYearId":"{{{Year}}}","code":"G1-B","name":{"ar":"الأول ب"},"capacity":30,"enrolledCount":2}]
                """))
            .On("POST /api/v1/report-cards", (_, _) => FakeHttp.Json("""{"id":"11111111-1111-1111-1111-111111111111","kind":"grading.report-cards","status":"RUNNING","progress":0}""", HttpStatusCode.Accepted))
            .On("GET /api/v1/jobs/11111111-1111-1111-1111-111111111111", (_, _) => FakeHttp.Json(
                $$$"""{"id":"11111111-1111-1111-1111-111111111111","kind":"grading.report-cards","status":"{{{(polls++ == 0 ? "RUNNING" : "SUCCEEDED")}}}","progress":{{{(polls == 1 ? 50 : 100)}}}}"""))
            .On("GET /api/v1/report-cards/print", (req, _) => req.RequestUri!.Query.Contains(ClassB) && missingB
                ? FakeHttp.Json("""{"code":"no-report-cards","status":422}""", HttpStatusCode.UnprocessableEntity)
                : new HttpResponseMessage(HttpStatusCode.OK) { Content = new ByteArrayContent("%PDF-1.7"u8.ToArray()) });
        var opener = new RecordingOpener();
        var vm = new ReportCardsViewModel(Api(http, l), l, opener, canIssue: true, delay: (_, _) => Task.CompletedTask);
        await vm.LoadAsync();
        Assert.Null(vm.Error);
        Assert.Equal(Month, vm.Period!.Period.Id.ToString());
        Assert.True(vm.IssueFirst);

        await vm.PrintCommand.ExecuteAsync(null);
        Assert.Equal(l["Cards.ChooseSomething"], vm.Error);

        foreach (var c in vm.Classes) c.IsSelected = true;
        vm.English = true;
        await vm.PrintCommand.ExecuteAsync(null);

        var issue = JsonDocument.Parse(http.Requests.Single(r => r.Request.RequestUri!.AbsolutePath == "/api/v1/report-cards" && r.Request.Method == HttpMethod.Post).Body!).RootElement;
        Assert.Equal(Month, issue.GetProperty("gradingPeriodId").GetString());
        Assert.Equal([ClassA, ClassB], issue.GetProperty("classIds").EnumerateArray().Select(e => e.GetString()));
        Assert.Equal("en", issue.GetProperty("locale").GetString());
        Assert.Equal(100, vm.IssueProgress);
        Assert.Equal([PrintState.Done, PrintState.Failed], vm.Queue.Select(r => r.State));
        Assert.Equal(l["Error.no-report-cards"], vm.Queue[1].Message);
        Assert.Equal(["شهادات-الأول أ.pdf"], opener.Opened);

        missingB = false;
        await vm.RetryFailedCommand.ExecuteAsync(null);
        Assert.Equal([PrintState.Done, PrintState.Done], vm.Queue.Select(r => r.State));
        Assert.Equal(["شهادات-الأول أ.pdf", "شهادات-الأول ب.pdf"], opener.Opened);
        Assert.Single(http.Requests, r => r.Request.Method == HttpMethod.Post); // a retry does not issue again
    }
}
