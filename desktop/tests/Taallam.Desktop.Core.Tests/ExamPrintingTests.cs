using System.Net;
using System.Text.Json;
using Taallam.Desktop.Core.Api;
using Taallam.Desktop.Core.Auth;
using Taallam.Desktop.Core.Devices;
using Taallam.Desktop.Core.Localization;
using Taallam.Desktop.Core.ViewModels;

namespace Taallam.Desktop.Core.Tests;

public sealed class ExamPrintingTests
{
    private const string Branch = "8d0c1a51-0001-4a6b-9c1d-0d5f0f3c7a01";
    private const string Year = "8d0c1a51-0002-4a6b-9c1d-0d5f0f3c7a01";
    private const string Grade1 = "8d0c1a51-0003-4a6b-9c1d-0d5f0f3c7a01";
    private const string Grade2 = "8d0c1a51-0004-4a6b-9c1d-0d5f0f3c7a01";
    private const string ClassG1 = "8d0c1a51-0005-4a6b-9c1d-0d5f0f3c7a01";
    private const string ClassG2 = "8d0c1a51-0006-4a6b-9c1d-0d5f0f3c7a01";
    private const string ExamMath = "8d0c1a51-0007-4a6b-9c1d-0d5f0f3c7a01";
    private const string ExamScience = "8d0c1a51-0008-4a6b-9c1d-0d5f0f3c7a01";
    private const string RoomA = "8d0c1a51-0009-4a6b-9c1d-0d5f0f3c7a01";

    private sealed class RecordingOpener : IDocumentOpener
    {
        public List<(string FileName, byte[] Content)> Opened { get; } = [];

        public Task OpenAsync(byte[] content, string fileName, CancellationToken ct = default)
        {
            Opened.Add((fileName, content));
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

    private static string Exam(string id, string title, string grade) =>
        $$$"""{"id":"{{{id}}}","title":{"ar":"{{{title}}}"},"subjectId":"{{{Guid.NewGuid()}}}","gradeNodeId":"{{{grade}}}","status":"APPROVED","variantCount":3,"questionCount":20,"totalMarks":29,"heldOn":"2026-12-20"}""";

    /// <summary>A school with two approved exams (grades 1 and 2), a class per grade and one exam room.</summary>
    private static FakeHttp School(FakeHttp http) => http
        .On("GET /api/v1/exams", (_, _) => FakeHttp.Json($$$"""{"items":[{{{Exam(ExamMath, "رياضيات الصف الأول", Grade1)}}},{{{Exam(ExamScience, "علوم الصف الثاني", Grade2)}}}],"nextCursor":null}"""))
        .On("GET /api/v1/branches", (_, _) => FakeHttp.Json($$$"""[{"id":"{{{Branch}}}","code":"MAIN","name":{"ar":"الفرع الرئيسي"}}]"""))
        .On("GET /api/v1/academic-years", (_, _) => FakeHttp.Json($$$"""[{"id":"{{{Year}}}","branchId":"{{{Branch}}}","name":{"ar":"2026/2027"},"startsOn":"2026-09-01","endsOn":"2027-06-30","status":"ACTIVE"}]"""))
        .On("GET /api/v1/classes", (_, _) => FakeHttp.Json($$$"""
            [{"id":"{{{ClassG1}}}","gradeNodeId":"{{{Grade1}}}","academicYearId":"{{{Year}}}","code":"G1-A","name":{"ar":"الأول أ"},"capacity":30,"enrolledCount":20},
             {"id":"{{{ClassG2}}}","gradeNodeId":"{{{Grade2}}}","academicYearId":"{{{Year}}}","code":"G2-A","name":{"ar":"الثاني أ"},"capacity":30,"enrolledCount":20}]
            """))
        .On("GET /api/v1/rooms", (_, _) => FakeHttp.Json($$$"""[{"id":"{{{RoomA}}}","branchId":"{{{Branch}}}","code":"H1","name":{"ar":"لجنة 1"},"kind":"HALL","capacity":40}]"""));

    /// <summary>Print jobs: each POST makes a job that is RUNNING on the first poll and done on the second.</summary>
    private static FakeHttp Jobs(FakeHttp http, Func<string, string, bool>? fails = null)
    {
        var jobs = new Dictionary<string, (string Exam, string Doc, int Polls)>();
        foreach (var exam in new[] { ExamMath, ExamScience })
        {
            http.On($"POST /api/v1/exams/{exam}/print", (_, body) =>
            {
                var doc = JsonDocument.Parse(body!).RootElement.GetProperty("document").GetString()!;
                var id = Guid.NewGuid().ToString();
                jobs[id] = (exam, doc, 0);
                return FakeHttp.Json($$$"""{"id":"{{{id}}}","kind":"assessment.print","status":"RUNNING","progress":0}""", HttpStatusCode.Accepted);
            });
        }
        return new RoutingJobs(http, jobs, fails ?? ((_, _) => false)).Http;
    }

    /// <summary>Answers job polls and file lookups for any id (FakeHttp routes are exact paths, so these are added per call).</summary>
    private sealed class RoutingJobs
    {
        public FakeHttp Http { get; }

        public RoutingJobs(FakeHttp http, Dictionary<string, (string Exam, string Doc, int Polls)> jobs, Func<string, string, bool> fails)
        {
            Http = http;
            http.Fallback = (request, _) =>
            {
                var path = request.RequestUri!.AbsolutePath;
                if (path.StartsWith("/api/v1/jobs/", StringComparison.Ordinal))
                {
                    var id = path["/api/v1/jobs/".Length..];
                    var j = jobs[id];
                    jobs[id] = j with { Polls = j.Polls + 1 };
                    if (j.Polls == 0) return FakeHttp.Json($$$"""{"id":"{{{id}}}","kind":"assessment.print","status":"RUNNING","progress":40}""");
                    return fails(j.Exam, j.Doc)
                        ? FakeHttp.Json($$$"""{"id":"{{{id}}}","kind":"assessment.print","status":"FAILED","progress":40,"error":{"code":"renderer-unavailable"}}""")
                        : FakeHttp.Json($$$"""{"id":"{{{id}}}","kind":"assessment.print","status":"SUCCEEDED","progress":100,"resultFileId":"{{{id}}}"}""");
                }
                if (path.StartsWith("/api/v1/files/", StringComparison.Ordinal) && path.EndsWith("/content", StringComparison.Ordinal))
                {
                    return new HttpResponseMessage(HttpStatusCode.OK) { Content = new ByteArrayContent("%PDF-1.7"u8.ToArray()) };
                }
                if (path.StartsWith("/api/v1/files/", StringComparison.Ordinal))
                {
                    var id = path["/api/v1/files/".Length..];
                    var j = jobs[id];
                    // The signed link names another host on purpose: the client must stay on its own API.
                    return FakeHttp.Json($$$"""{"id":"{{{id}}}","fileName":"{{{j.Doc}}}-{{{j.Exam[..8]}}}.pdf","mime":"application/pdf","status":"READY","downloadUrl":"https://elsewhere.example/api/v1/files/{{{id}}}/content?t=x&exp=9&sig=s"}""");
                }
                return null;
            };
        }
    }

    private static ExamPrintingViewModel Printer(FakeHttp http, Localizer l, IDocumentOpener opener) =>
        new(Api(http, l), l, opener, delay: (_, _) => Task.CompletedTask);

    [Fact]
    public async Task Prints_every_exam_and_document_in_order_and_opens_each_file()
    {
        var l = Lang("ar");
        var http = Jobs(School(new FakeHttp()));
        var opener = new RecordingOpener();
        var vm = Printer(http, l, opener);
        await vm.LoadAsync();

        Assert.Null(vm.Error);
        Assert.Equal(["رياضيات الصف الأول", "علوم الصف الثاني"], vm.Exams.Select(e => e.Label));
        Assert.Equal("20 سؤال · 3 نموذج", vm.Exams[0].Detail!.Split(" · ")[0] + " · " + vm.Exams[0].Detail!.Split(" · ")[1]);
        Assert.Equal(["الأول أ", "الثاني أ"], vm.Classes.Select(c => c.Label));
        Assert.Equal("40 مقعد", vm.Rooms.Single().Detail);
        Assert.True(vm.Documents.Single(d => d.Value == "EXAM").IsSelected);

        foreach (var e in vm.Exams) e.IsSelected = true;
        vm.Documents.Single(d => d.Value == "ANSWER_KEY").IsSelected = true;
        vm.Documents.Single(d => d.Value == "BUBBLE_SHEETS").IsSelected = true;
        foreach (var c in vm.Classes) c.IsSelected = true;
        await vm.PrintCommand.ExecuteAsync(null);

        Assert.Equal(6, vm.Queue.Count);
        Assert.All(vm.Queue, r => Assert.Equal(PrintState.Done, r.State));
        Assert.Equal(6, opener.Opened.Count);
        Assert.Equal(["EXAM", "ANSWER_KEY", "BUBBLE_SHEETS", "EXAM", "ANSWER_KEY", "BUBBLE_SHEETS"], opener.Opened.Select(o => o.FileName.Split('-')[0]));
        Assert.Equal("تم 6 من 6", vm.Status);

        // Bubble sheets of each exam carry only the classes of that exam's grade.
        var sheets = http.Requests.Where(r => r.Request.Method == HttpMethod.Post && r.Body!.Contains("BUBBLE_SHEETS")).ToList();
        Assert.Equal(2, sheets.Count);
        Assert.Contains(ClassG1, sheets.Single(r => r.Request.RequestUri!.AbsolutePath.Contains(ExamMath)).Body);
        Assert.DoesNotContain(ClassG2, sheets.Single(r => r.Request.RequestUri!.AbsolutePath.Contains(ExamMath)).Body);
        Assert.Contains(ClassG2, sheets.Single(r => r.Request.RequestUri!.AbsolutePath.Contains(ExamScience)).Body);

        // Downloads use the signed path on the client's own API host, never the host named in the response.
        var downloads = http.Requests.Where(r => r.Request.RequestUri!.AbsolutePath.EndsWith("/content", StringComparison.Ordinal)).ToList();
        Assert.Equal(6, downloads.Count);
        Assert.All(downloads, d => Assert.Equal("api.test", d.Request.RequestUri!.Host));
        Assert.All(downloads, d => Assert.Equal("?t=x&exp=9&sig=s", d.Request.RequestUri!.Query));
    }

    [Fact]
    public async Task A_failed_document_does_not_stop_the_batch_and_can_be_retried()
    {
        var l = Lang("en");
        var failing = true;
        var http = Jobs(School(new FakeHttp()), (exam, doc) => failing && exam == ExamMath && doc == "EXAM");
        var opener = new RecordingOpener();
        var vm = Printer(http, l, opener);
        await vm.LoadAsync();
        foreach (var e in vm.Exams) e.IsSelected = true;

        await vm.PrintCommand.ExecuteAsync(null);
        Assert.Equal([PrintState.Failed, PrintState.Done], vm.Queue.Select(r => r.State));
        Assert.Equal("PDF rendering is unavailable right now", vm.Queue[0].Message);
        Assert.Equal("1 of 2 done · 1 failed", vm.Status);
        Assert.Single(opener.Opened);

        failing = false;
        await vm.RetryFailedCommand.ExecuteAsync(null);
        Assert.All(vm.Queue, r => Assert.Equal(PrintState.Done, r.State));
        Assert.Equal(2, opener.Opened.Count);
        Assert.Equal(3, http.Requests.Count(r => r.Request.Method == HttpMethod.Post));
    }

    [Fact]
    public async Task Documents_that_need_classes_or_rooms_are_skipped_with_the_reason()
    {
        var l = Lang("en");
        var http = Jobs(School(new FakeHttp()));
        var vm = Printer(http, l, new RecordingOpener());
        await vm.LoadAsync();
        vm.Exams[0].IsSelected = true;
        vm.Documents.Single(d => d.Value == "EXAM").IsSelected = false;
        vm.Documents.Single(d => d.Value == "SEATING_PLAN").IsSelected = true;
        vm.Documents.Single(d => d.Value == "BUBBLE_SHEETS").IsSelected = true;
        // A grade-2 class does not count for the grade-1 exam.
        vm.Classes.Single(c => c.Value == Guid.Parse(ClassG2)).IsSelected = true;

        await vm.PrintCommand.ExecuteAsync(null);
        Assert.All(vm.Queue, r => Assert.Equal(PrintState.Skipped, r.State));
        Assert.Equal("No class of this exam's grade is chosen", vm.Queue[0].Message);
        Assert.DoesNotContain(http.Requests, r => r.Request.Method == HttpMethod.Post);

        // Unnamed sheets need no class; the seating plan still needs a room.
        vm.BlankSheets = 5;
        vm.Classes.Single(c => c.Value == Guid.Parse(ClassG1)).IsSelected = true;
        await vm.PrintCommand.ExecuteAsync(null);
        Assert.Equal([PrintState.Done, PrintState.Skipped], vm.Queue.Select(r => r.State)); // bubble sheets, then the seating plan
        Assert.Equal("Choose at least one exam room", vm.Queue[1].Message);
        using var body = JsonDocument.Parse(http.Requests.Single(r => r.Request.Method == HttpMethod.Post).Body!);
        Assert.Equal(5, body.RootElement.GetProperty("blankSheets").GetInt32());
        Assert.True(body.RootElement.GetProperty("mixClasses").GetBoolean());
    }

    [Fact]
    public async Task Nothing_selected_asks_for_a_choice()
    {
        var l = Lang("ar");
        var vm = Printer(Jobs(School(new FakeHttp())), l, new RecordingOpener());
        await vm.LoadAsync();
        await vm.PrintCommand.ExecuteAsync(null);
        Assert.Equal("اختر امتحانًا ومستندًا واحدًا على الأقل", vm.Error);
        Assert.Empty(vm.Queue);
    }
}
