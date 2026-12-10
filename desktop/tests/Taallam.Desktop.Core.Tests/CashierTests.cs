using System.Net;
using System.Net.Http;
using System.Text.Json;
using Taallam.Desktop.Core.Api;
using Taallam.Desktop.Core.Auth;
using Taallam.Desktop.Core.Devices;
using Taallam.Desktop.Core.Finance;
using Taallam.Desktop.Core.Localization;
using Taallam.Desktop.Core.Printing;
using Taallam.Desktop.Core.ViewModels;

namespace Taallam.Desktop.Core.Tests;

public sealed class CashierTests
{
    private const string Student = "8d0c1a51-0101-4a6b-9c1d-0d5f0f3c7a01";
    private const string Shift = "8d0c1a51-0102-4a6b-9c1d-0d5f0f3c7a01";
    private const string Branch = "8d0c1a51-0103-4a6b-9c1d-0d5f0f3c7a01";
    private const string Me = "8d0c1a51-0104-4a6b-9c1d-0d5f0f3c7a01";
    private const string Receipt = "8d0c1a51-0105-4a6b-9c1d-0d5f0f3c7a01";

    private sealed class RecordingPrinter : IReceiptPrinter
    {
        public List<byte[]> Jobs { get; } = [];
        public Task PrintAsync(byte[] escPos, CancellationToken ct = default)
        {
            Jobs.Add(escPos);
            return Task.CompletedTask;
        }
    }

    private sealed class FakeRasterizer : IReceiptRasterizer
    {
        public List<ReceiptContent> Drawn { get; } = [];
        public MonoBitmap Render(ReceiptContent content)
        {
            Drawn.Add(content);
            return new MonoBitmap(8, 2, new byte[16]);
        }
    }

    private sealed class NoOpener : IDocumentOpener
    {
        public List<string> Opened { get; } = [];
        public Task OpenAsync(byte[] content, string fileName, CancellationToken ct = default)
        {
            Opened.Add(fileName);
            return Task.CompletedTask;
        }
    }

    private static Localizer Lang()
    {
        var l = new Localizer();
        l.SetLanguage("ar");
        return l;
    }

    private static TaallamApi Api(FakeHttp http, Localizer l)
    {
        var tokens = new TokenStore(TimeProvider.System);
        tokens.Save("demo", new TokenResponse("at", "rt", 600, "Bearer", null, false));
        return new TaallamApi(new HttpClient(http) { BaseAddress = new Uri("http://api.test/") }, tokens, l);
    }

    private static string Money(long minor) => $$"""{"amountMinor":{{minor}},"currency":"EGP"}""";

    private static FakeHttp Counter(bool online = true)
    {
        var http = new FakeHttp()
            .On("GET /api/v1/cashier-shifts", (_, _) => FakeHttp.Json($$"""[{"id":"{{Shift}}","branchId":"{{Branch}}","cashierId":"{{Me}}","status":"OPEN","openingFloat":{{Money(50000)}},"expectedCash":{{Money(50000)}}}]"""))
            .On("GET /api/v1/students", (_, _) => FakeHttp.Json($$"""{"items":[{"id":"{{Student}}","studentCode":"S-0001","fullName":{"ar":"مريم"},"hasMedicalAlert":false}]}"""))
            .On($"GET /api/v1/students/{Student}/ledger", (_, _) => FakeHttp.Json($$"""{"studentId":"{{Student}}","balance":{{Money(190000)}},"overdue":{{Money(100000)}}}"""))
            .On("GET /api/v1/invoices", (_, _) => FakeHttp.Json($$"""
                {"items":[
                {"id":"{{Guid.NewGuid()}}","number":"INV-2","studentId":"{{Student}}","dueOn":"2027-01-20","total":{{Money(90000)}},"paid":{{Money(0)}},"balance":{{Money(90000)}},"status":"OPEN"},
                {"id":"{{Guid.NewGuid()}}","number":"INV-1","studentId":"{{Student}}","dueOn":"2026-11-30","total":{{Money(100000)}},"paid":{{Money(0)}},"balance":{{Money(100000)}},"status":"OVERDUE"}]}
                """))
            .On("POST /api/v1/receipt-blocks", (_, _) => FakeHttp.Json("""{"prefix":"O-MAIN-2026-","from":41,"to":42}""", HttpStatusCode.Created))
            .On($"GET /api/v1/receipts/{Receipt}", (_, _) => new HttpResponseMessage(HttpStatusCode.OK)
            {
                Content = new ByteArrayContent(TestPng.Rgb(16, 4, (x, _) => x < 8 ? ((byte)0, (byte)0, (byte)0) : ((byte)255, (byte)255, (byte)255))),
            });
        PaymentsOnline(http, online);
        return http;
    }

    private static void PaymentsOnline(FakeHttp http, bool online, string receiptNumber = "R-MAIN-2026-000007") =>
        http.On("POST /api/v1/payments", (_, body) =>
        {
            if (!online) throw new HttpRequestException("No route to host");
            var amount = JsonDocument.Parse(body!).RootElement.GetProperty("amount").GetProperty("amountMinor").GetInt64();
            var number = JsonDocument.Parse(body!).RootElement.TryGetProperty("offlineReceiptNumber", out var n) && n.ValueKind == JsonValueKind.String ? n.GetString() : receiptNumber;
            return FakeHttp.Json($$"""{"id":"{{Guid.NewGuid()}}","studentId":"{{Student}}","method":"CASH","amount":{{Money(amount)}},"status":"POSTED","receiptId":"{{Receipt}}","receiptNumber":"{{number}}"}""", HttpStatusCode.Created);
        });

    private static CashierViewModel Counter(FakeHttp http, OfflineCashBook? book, RecordingPrinter printer, FakeRasterizer? rasterizer = null, NoOpener? opener = null)
    {
        var l = Lang();
        var context = new CashierContext(Guid.Parse(Me), "سارة", "مدرسة النور", Guid.Parse(Branch));
        return new CashierViewModel(Api(http, l), l, opener ?? new NoOpener(), TimeProvider.System, context, book, printer, rasterizer ?? new FakeRasterizer());
    }

    [Fact]
    public async Task Collects_the_oldest_due_and_prints_the_server_receipt_on_the_thermal_printer()
    {
        var http = Counter();
        var printer = new RecordingPrinter();
        var vm = Counter(http, book: null, printer);
        await vm.LoadAsync();
        Assert.True(vm.ShiftOpen);

        vm.Query = "S-0001";
        await vm.SearchCommand.ExecuteAsync(null); // a single match opens the student
        Assert.Equal(["INV-1", "INV-2"], vm.Invoices.Select(i => i.Number));
        Assert.Equal("1900.00", vm.Amount);

        vm.Invoices[0].Selected = true;
        Assert.Equal("1000.00", vm.Amount);
        await vm.CollectCommand.ExecuteAsync(null);

        Assert.Null(vm.Error);
        Assert.Contains("R-MAIN-2026-000007", vm.Status);
        var post = http.Requests.Single(r => r.Request.Method == HttpMethod.Post && r.Request.RequestUri!.AbsolutePath == "/api/v1/payments");
        Assert.True(Guid.TryParse(post.Request.Headers.GetValues("Idempotency-Key").Single(), out _));
        var body = JsonDocument.Parse(post.Body!).RootElement;
        Assert.Equal(100000, body.GetProperty("amount").GetProperty("amountMinor").GetInt64());
        Assert.Equal(Shift, body.GetProperty("shiftId").GetString());

        var job = Assert.Single(printer.Jobs);
        Assert.Equal(new byte[] { 0x1B, 0x40, 0x1B, 0x70 }, job[..4]); // reset, then open the cash drawer
        Assert.Equal(new byte[] { 0x1D, 0x76, 0x30, 0x00, 2, 0, 4, 0, 0xFF, 0x00 }, job[7..17]); // 16×4 image: left half black
    }

    [Fact]
    public async Task A_transfer_needs_a_reference_before_anything_is_sent()
    {
        var http = Counter();
        var vm = Counter(http, null, new RecordingPrinter());
        await vm.LoadAsync();
        vm.Query = "S-0001";
        await vm.SearchCommand.ExecuteAsync(null);
        vm.MethodIndex = Array.IndexOf(CashierViewModel.Methods, "TRANSFER");
        Assert.True(vm.NeedsReference);
        await vm.CollectCommand.ExecuteAsync(null);
        Assert.Equal("أدخل مرجع العملية", vm.Error);
        Assert.DoesNotContain(http.Requests, r => r.Request.Method == HttpMethod.Post && r.Request.RequestUri!.AbsolutePath == "/api/v1/payments");
    }

    [Fact]
    public async Task Cash_taken_offline_uses_reserved_numbers_and_is_sent_once_the_server_is_back()
    {
        var http = Counter();
        var store = new MemorySecureStore();
        var book = new OfflineCashBook(store);
        var printer = new RecordingPrinter();
        var rasterizer = new FakeRasterizer();
        var vm = Counter(http, book, printer, rasterizer);
        await vm.LoadAsync();
        await vm.ReserveNumbersCommand.ExecuteAsync(null);
        Assert.Equal(2, vm.NumbersLeft);
        var reserve = JsonDocument.Parse(http.Requests.Single(r => r.Request.RequestUri!.AbsolutePath == "/api/v1/receipt-blocks").Body!).RootElement;
        Assert.Equal(book.DeviceId, reserve.GetProperty("deviceId").GetString());

        vm.Query = "S-0001";
        await vm.SearchCommand.ExecuteAsync(null);
        PaymentsOnline(http, online: false);
        vm.Amount = "250";
        await vm.CollectCommand.ExecuteAsync(null);

        Assert.Null(vm.Error);
        Assert.Contains("O-MAIN-2026-000041", vm.Status);
        Assert.Equal(1, vm.PendingCount);
        Assert.Equal(1, vm.NumbersLeft);
        Assert.Equal("O-MAIN-2026-000041", Assert.Single(rasterizer.Drawn).Number);
        Assert.Single(printer.Jobs);
        var failedAttemptKey = http.Requests.Last(r => r.Request.RequestUri!.AbsolutePath == "/api/v1/payments").Request.Headers.GetValues("Idempotency-Key").Single();

        // The book survives a restart of the app.
        var reopened = new OfflineCashBook(store);
        Assert.Equal(book.DeviceId, reopened.DeviceId);
        Assert.Single(reopened.Pending);

        // Closing the shift waits until the offline cash is on the server.
        await vm.CloseShiftCommand.ExecuteAsync(null);
        Assert.Equal("أرسل المدفوعات المسجلة دون اتصال قبل إغلاق الوردية", vm.Error);

        PaymentsOnline(http, online: true);
        await vm.SyncCommand.ExecuteAsync(null);
        Assert.Equal(0, vm.PendingCount);
        var sent = http.Requests.Last(r => r.Request.RequestUri!.AbsolutePath == "/api/v1/payments");
        Assert.Equal(failedAttemptKey, sent.Request.Headers.GetValues("Idempotency-Key").Single());
        var body = JsonDocument.Parse(sent.Body!).RootElement;
        Assert.Equal("O-MAIN-2026-000041", body.GetProperty("offlineReceiptNumber").GetString());
        Assert.Equal(25000, body.GetProperty("amount").GetProperty("amountMinor").GetInt64());
        Assert.Equal(JsonValueKind.String, body.GetProperty("collectedAt").ValueKind);
        Assert.Empty(book.Failures);
    }

    [Fact]
    public async Task A_lost_answer_replayed_with_another_number_is_kept_for_review()
    {
        var http = Counter();
        var book = new OfflineCashBook(new MemorySecureStore());
        book.AddBlock(Guid.Parse(Shift), new ReceiptBlock("O-MAIN-2026-", 1, 5));
        book.Record("key-1", Guid.Parse(Shift), Guid.Parse(Student), "مريم", new Money(10000), DateTimeOffset.UtcNow);
        // The first attempt had in fact been posted online: the server replays it with its own receipt number.
        http.On("POST /api/v1/payments", (_, _) => FakeHttp.Json(
            $$"""{"id":"{{Guid.NewGuid()}}","studentId":"{{Student}}","method":"CASH","amount":{{Money(10000)}},"status":"POSTED","receiptNumber":"R-MAIN-2026-000003"}""", HttpStatusCode.Created));

        var result = await book.SyncAsync(Api(http, Lang()), TestContext.Current.CancellationToken);

        Assert.Equal(new SyncResult(0, 1, 0), result);
        Assert.Equal("receipt-number-replaced", Assert.Single(book.Failures).Code);
    }

    [Fact]
    public async Task A_refused_offline_payment_is_kept_and_the_rest_still_go()
    {
        var http = Counter();
        var book = new OfflineCashBook(new MemorySecureStore());
        book.AddBlock(Guid.Parse(Shift), new ReceiptBlock("O-MAIN-2026-", 1, 2));
        book.Record("k1", Guid.Parse(Shift), Guid.Parse(Student), "مريم", new Money(10000), DateTimeOffset.UtcNow);
        book.Record("k2", Guid.Parse(Shift), Guid.Parse(Student), "مريم", new Money(20000), DateTimeOffset.UtcNow);
        Assert.Null(book.Record("k3", Guid.Parse(Shift), Guid.Parse(Student), "مريم", new Money(1), DateTimeOffset.UtcNow));
        http.On("POST /api/v1/payments", (req, body) => req.Headers.GetValues("Idempotency-Key").Single() == "k1"
            ? FakeHttp.Json("""{"status":422,"code":"overpayment"}""", HttpStatusCode.UnprocessableEntity)
            : FakeHttp.Json($$"""{"id":"{{Guid.NewGuid()}}","studentId":"{{Student}}","method":"CASH","amount":{{Money(20000)}},"status":"POSTED","receiptNumber":"O-MAIN-2026-000002"}""", HttpStatusCode.Created));

        var result = await book.SyncAsync(Api(http, Lang()), TestContext.Current.CancellationToken);

        Assert.Equal(new SyncResult(1, 1, 0), result);
        Assert.Equal("overpayment", Assert.Single(book.Failures).Code);
        Assert.Equal(0, book.Remaining(Guid.Parse(Shift)));
    }

    [Fact]
    public async Task Closing_the_shift_sends_the_drawer_count()
    {
        var http = Counter();
        http.On($"POST /api/v1/cashier-shifts/{Shift}/close", (_, _) => FakeHttp.Json(
            $$"""{"id":"{{Shift}}","branchId":"{{Branch}}","cashierId":"{{Me}}","status":"CLOSED","openingFloat":{{Money(50000)}},"expectedCash":{{Money(50000)}},"countedCash":{{Money(49500)}},"variance":{{Money(-500)}}}"""));
        var vm = Counter(http, new OfflineCashBook(new MemorySecureStore()), new RecordingPrinter());
        await vm.LoadAsync();
        vm.Drawer.Single(d => d.ValueMinor == 20_000).Count = "2";
        vm.Drawer.Single(d => d.ValueMinor == 5_000).Count = "1";
        vm.Drawer.Single(d => d.ValueMinor == 2_000).Count = "2";
        Assert.Contains("490.00", vm.CountedText);
        Assert.Contains("-10.00", vm.CountedText);

        await vm.CloseShiftCommand.ExecuteAsync(null);

        Assert.False(vm.ShiftOpen);
        var body = JsonDocument.Parse(http.Requests.Last().Body!).RootElement.GetProperty("denominations");
        Assert.Equal(3, body.GetArrayLength());
        Assert.Equal(20000, body[0].GetProperty("valueMinor").GetInt64());
        Assert.Equal(2, body[0].GetProperty("count").GetInt32());
        Assert.Contains("-5.00", vm.Status);
    }
}
