using System.Net;
using System.Net.Http;
using System.Text.Json;
using Taallam.Desktop.Core.Api;
using Taallam.Desktop.Core.Auth;
using Taallam.Desktop.Core.Localization;
using Taallam.Desktop.Core.Printing;
using Taallam.Desktop.Core.ViewModels;

namespace Taallam.Desktop.Core.Tests;

public sealed class TillTests
{
    private const string Book = "8d0c1a51-0401-4a6b-9c1d-0d5f0f3c7a01";
    private const string Pen = "8d0c1a51-0402-4a6b-9c1d-0d5f0f3c7a01";
    private const string Student = "8d0c1a51-0403-4a6b-9c1d-0d5f0f3c7a01";
    private const string Sale = "8d0c1a51-0404-4a6b-9c1d-0d5f0f3c7a01";
    private static readonly Guid Branch = Guid.Parse("8d0c1a51-0405-4a6b-9c1d-0d5f0f3c7a01");

    private sealed class Printer : IReceiptPrinter, IReceiptRasterizer
    {
        public ReceiptContent? Drawn { get; private set; }
        public int Jobs { get; private set; }
        public bool Broken { get; init; }
        public Task PrintAsync(byte[] escPos, CancellationToken ct = default)
        {
            if (Broken) throw new IOException("paper");
            Jobs++;
            return Task.CompletedTask;
        }
        public MonoBitmap Render(ReceiptContent content)
        {
            Drawn = content;
            return new MonoBitmap(8, 2, new byte[16]);
        }
    }

    private static string Products(int bookPrice = 12050) => $$"""
        [{"id":"{{Book}}","sku":"BK1","barcode":"622100","name":{"ar":"كتاب"},"price":{"amountMinor":{{bookPrice}},"currency":"EGP"},"stock":4},
         {"id":"{{Pen}}","sku":"PN1","name":{"ar":"قلم"},"price":{"amountMinor":500,"currency":"EGP"},"stock":40}]
        """;

    private static TillViewModel Till(FakeHttp http, bool canteen, Printer? printer = null)
    {
        var l = new Localizer();
        l.SetLanguage("ar");
        var tokens = new TokenStore(TimeProvider.System);
        tokens.Save("demo", new TokenResponse("at", "rt", 600, "Bearer", null, false));
        var api = new TaallamApi(new HttpClient(http) { BaseAddress = new Uri("http://api.test/") }, tokens, l);
        return new TillViewModel(api, l, new CashierContext(Guid.NewGuid(), "هدى", "مدرسة", Branch), canteen, printer, printer);
    }

    private static string? Key(HttpRequestMessage r) => r.Headers.TryGetValues("Idempotency-Key", out var v) ? v.Single() : null;

    private static HttpResponseMessage Sold(string number = "\"R-7\"") =>
        FakeHttp.Json($$"""{"id":"{{Sale}}","lines":[],"method":"CASH","total":{"amountMinor":24100,"currency":"EGP"},"receiptNumber":{{number}},"at":"2030-01-01T10:00:00Z","voided":false}""", HttpStatusCode.Created);

    [Fact]
    public async Task A_lost_answer_is_retried_with_the_same_key_and_the_receipt_lists_the_goods()
    {
        var keys = new List<string?>();
        var http = new FakeHttp()
            .On("GET /api/v1/addons/inventory/products", (_, _) => FakeHttp.Json(Products()))
            .On("POST /api/v1/addons/pos/sales", (r, body) =>
            {
                keys.Add(Key(r));
                if (keys.Count == 1) throw new HttpRequestException("cut");
                using var b = JsonDocument.Parse(body!);
                Assert.Equal(Branch, b.RootElement.GetProperty("branchId").GetGuid());
                var line = b.RootElement.GetProperty("lines").EnumerateArray().Single();
                Assert.Equal(2, line.GetProperty("quantity").GetInt32());
                Assert.Equal(12050, line.GetProperty("unitPrice").GetProperty("amountMinor").GetInt64());
                return Sold();
            });
        var printer = new Printer();
        var till = Till(http, canteen: false, printer);
        await till.LoadAsync();
        Assert.False(till.SellCommand.CanExecute(null));
        till.Scan = "٦٢٢١٠٠"; // the barcode, typed with Arabic digits
        till.AddScannedCommand.Execute(null);
        till.AddProductCommand.Execute(till.Products[0]);
        Assert.Equal(24100, till.TotalMinor);

        await till.SellCommand.ExecuteAsync(null);
        Assert.NotNull(till.Error);
        Assert.Single(till.Lines);
        await till.SellCommand.ExecuteAsync(null);
        Assert.Null(till.Error);
        Assert.Contains("R-7", till.Status);
        Assert.Empty(till.Lines);
        Assert.Equal(keys[0], keys[1]);
        Assert.Equal(1, printer.Jobs);
        Assert.Contains("كتاب", Assert.Single(printer.Drawn!.Lines!));
    }

    [Fact]
    public async Task A_changed_price_is_shown_before_it_is_charged()
    {
        var price = 12050;
        var http = new FakeHttp()
            .On("GET /api/v1/addons/inventory/products", (_, _) => FakeHttp.Json(Products(price)))
            .On("POST /api/v1/addons/pos/sales", (_, _) => FakeHttp.Json("""{"status":422,"code":"price-changed"}""", HttpStatusCode.UnprocessableEntity));
        var till = Till(http, canteen: false);
        await till.LoadAsync();
        till.AddProductCommand.Execute(till.Products[0]);
        price = 13000;
        await till.SellCommand.ExecuteAsync(null);
        Assert.NotNull(till.Error);
        Assert.Equal(13000, till.TotalMinor);
    }

    [Fact]
    public async Task A_sale_on_account_needs_the_student_and_prints_nothing()
    {
        string? sent = null;
        var http = new FakeHttp()
            .On("GET /api/v1/addons/inventory/products", (_, _) => FakeHttp.Json(Products()))
            .On("GET /api/v1/students", (_, _) => FakeHttp.Json($$"""{"items":[{"id":"{{Student}}","studentCode":"S1","fullName":{"ar":"ليلى"},"hasMedicalAlert":false}]}"""))
            .On("POST /api/v1/addons/pos/sales", (_, body) => { sent = body; return Sold("null"); });
        var printer = new Printer();
        var till = Till(http, canteen: false, printer);
        await till.LoadAsync();
        till.AddProductCommand.Execute(till.Products[1]);
        till.OnAccount = true;
        await till.SellCommand.ExecuteAsync(null);
        Assert.NotNull(till.Error);
        Assert.Null(sent);
        till.StudentQuery = "S1";
        await till.FindStudentCommand.ExecuteAsync(null);
        await till.SellCommand.ExecuteAsync(null);
        Assert.Null(till.Error);
        Assert.Contains("\"chargeToLedger\":true", sent);
        Assert.Contains(Student, sent);
        Assert.Equal(0, printer.Jobs);
        Assert.Null(till.Student);
        Assert.False(till.OnAccount);
    }

    [Fact]
    public async Task A_printer_fault_does_not_undo_the_sale_and_it_can_be_cancelled()
    {
        string? reason = null;
        var http = new FakeHttp()
            .On("GET /api/v1/addons/inventory/products", (_, _) => FakeHttp.Json(Products()))
            .On("POST /api/v1/addons/pos/sales", (_, _) => Sold())
            .On($"POST /api/v1/addons/pos/sales/{Sale}/void", (_, body) => { reason = body; return Sold(); });
        var till = Till(http, canteen: false, new Printer { Broken = true });
        await till.LoadAsync();
        till.AddProductCommand.Execute(till.Products[0]);
        await till.SellCommand.ExecuteAsync(null);
        Assert.Contains("R-7", till.Error);
        Assert.Contains("R-7", till.Status);
        Assert.False(till.CancelSaleCommand.CanExecute(null));
        till.CancelReason = "خطأ";
        await till.CancelSaleCommand.ExecuteAsync(null);
        Assert.NotNull(reason);
        Assert.Null(till.Error);
        Assert.Null(till.LastSale);
    }

    [Fact]
    public async Task The_canteen_charges_the_scanned_card_and_shows_why_it_refuses()
    {
        var refuse = true;
        string? sent = null;
        var http = new FakeHttp()
            .On("GET /api/v1/addons/canteen/products", (_, _) => FakeHttp.Json(Products()))
            .On("POST /api/v1/addons/canteen/card", (_, _) => FakeHttp.Json($$"""
                {"studentId":"{{Student}}","studentName":{"ar":"ليلى"},"balance":{"amountMinor":5000,"currency":"EGP"},"dailyLimit":{"amountMinor":2000,"currency":"EGP"},
                 "spentToday":{"amountMinor":500,"currency":"EGP"},"allergies":["فول سوداني"],"blockedProductIds":[],"recent":[]}
                """))
            .On("POST /api/v1/addons/canteen/purchases", (r, body) =>
            {
                sent = body;
                Assert.NotNull(Key(r));
                return refuse
                    ? FakeHttp.Json("""{"status":422,"code":"allergy-block"}""", HttpStatusCode.UnprocessableEntity)
                    : FakeHttp.Json($$"""{"saleId":"{{Sale}}","studentId":"{{Student}}","total":{"amountMinor":500,"currency":"EGP"},"balance":{"amountMinor":4500,"currency":"EGP"} }""", HttpStatusCode.Created);
            });
        var till = Till(http, canteen: true);
        await till.LoadAsync();
        till.AddProductCommand.Execute(till.Products[1]);
        Assert.False(till.SellCommand.CanExecute(null)); // no card yet
        till.Card = "qr-1";
        await till.ReadCardCommand.ExecuteAsync(null);
        Assert.Equal("ليلى", till.WalletName);
        Assert.Contains("15.00", till.WalletText); // what is left of today's limit
        Assert.Contains("فول سوداني", till.AllergyText);
        Assert.Equal("", till.Card);

        await till.SellCommand.ExecuteAsync(null);
        Assert.Contains("حساسية", till.Error);
        Assert.Single(till.Lines);
        refuse = false;
        await till.SellCommand.ExecuteAsync(null);
        Assert.Contains("qr-1", sent);
        Assert.Contains("45.00", till.Status);
        Assert.Null(till.Wallet);
    }
}
