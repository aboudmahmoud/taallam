using System.Collections.ObjectModel;
using System.Net.Http;
using CommunityToolkit.Mvvm.ComponentModel;
using CommunityToolkit.Mvvm.Input;
using Taallam.Desktop.Core.Api;
using Taallam.Desktop.Core.Devices;
using Taallam.Desktop.Core.Finance;
using Taallam.Desktop.Core.Localization;
using Taallam.Desktop.Core.Printing;

namespace Taallam.Desktop.Core.ViewModels;

public sealed partial class InvoiceRow(Invoice invoice, string language) : ObservableObject
{
    public Invoice Invoice { get; } = invoice;
    public string Number => Invoice.Number ?? "";
    public string DueOn => Invoice.DueOn.ToString("yyyy-MM-dd", System.Globalization.CultureInfo.InvariantCulture);
    public string Balance { get; } = invoice.Balance.Display(language);
    public bool Overdue => Invoice.Status == "OVERDUE";
    [ObservableProperty] private bool _selected;
}

public sealed partial class DenominationRow(long valueMinor, string label) : ObservableObject
{
    public long ValueMinor { get; } = valueMinor;
    public string Label { get; } = label;
    [ObservableProperty] private string _count = "";
    public int CountValue => int.TryParse(Count, out var n) && n > 0 ? n : 0;
}

/// <summary>Everything the cashier's counter needs from outside: the signed-in cashier, the branch and the devices.</summary>
public sealed record CashierContext(Guid UserId, string CashierName, string Institution, Guid BranchId);

/// <summary>
/// The cashier's counter (R20): open a shift with a float, find the student, collect against the oldest dues (or the
/// invoices ticked), print the receipt on the 80 mm printer (or A4), and close the shift by counting the drawer.
/// When the server cannot be reached, cash is still taken against receipt numbers reserved for this PC and sent later.
/// </summary>
public sealed partial class CashierViewModel(
    TaallamApi api,
    Localizer localizer,
    IDocumentOpener opener,
    TimeProvider clock,
    CashierContext context,
    OfflineCashBook? book = null,
    IReceiptPrinter? printer = null,
    IReceiptRasterizer? rasterizer = null) : ObservableObject
{
    public static readonly long[] Denominations = [20_000, 10_000, 5_000, 2_000, 1_000, 500, 100, 50, 25];
    public static readonly string[] Methods = ["CASH", "CARD", "TRANSFER", "WALLET", "CHEQUE"];
    private const int BlockSize = 50;

    // One key per collection attempt: a retry after a lost answer reuses it, so the server never takes the money twice.
    private string? _attemptKey;

    public Localizer L { get; } = localizer;
    public ObservableCollection<StudentSummary> Results { get; } = [];
    public ObservableCollection<InvoiceRow> Invoices { get; } = [];
    public ObservableCollection<DenominationRow> Drawer { get; } =
        new(Denominations.Select(v => new DenominationRow(v, new Money(v).Display(localizer.Language))));
    /// <summary>Localized method names, in the order of <see cref="Methods"/>, for a picker bound to <see cref="MethodIndex"/>.</summary>
    public IReadOnlyList<string> MethodLabels => Methods.Select(m => L.Get($"Method.{m}", m)).ToList();

    public int MethodIndex
    {
        get => Array.IndexOf(Methods, Method);
        set { if (value >= 0 && value < Methods.Length) Method = Methods[value]; }
    }

    [ObservableProperty]
    [NotifyPropertyChangedFor(nameof(ShiftOpen), nameof(ShiftText))]
    private CashierShift? _shift;

    public bool ShiftOpen => Shift?.Status == "OPEN";
    public string ShiftText => Shift is { } s && ShiftOpen
        ? L.Format("Cashier.ShiftOpen", s.OpeningFloat.Display(L.Language), (s.ExpectedCash ?? s.OpeningFloat).Display(L.Language))
        : L["Cashier.NoShift"];

    [ObservableProperty] private string _openingFloat = "0";
    [ObservableProperty] private string _query = "";
    [ObservableProperty] private StudentSummary? _student;
    [ObservableProperty] private string _balance = "";
    [ObservableProperty] private string _overdue = "";
    [ObservableProperty] private string _amount = "";
    [ObservableProperty] private string _method = "CASH";
    [ObservableProperty] private string _reference = "";
    [ObservableProperty] private string? _status;
    [ObservableProperty] private string? _error;
    [ObservableProperty] private Payment? _lastPayment;

    [ObservableProperty]
    [NotifyPropertyChangedFor(nameof(OfflineText), nameof(HasPending))]
    private int _pendingCount;

    [ObservableProperty]
    [NotifyPropertyChangedFor(nameof(OfflineText))]
    private long _numbersLeft;

    public bool HasPending => PendingCount > 0;
    public bool OfflineEnabled => book is not null && printer is not null && rasterizer is not null;
    public string OfflineText => L.Format("Cashier.Offline", NumbersLeft, PendingCount);

    public bool NeedsReference => Method is "CARD" or "TRANSFER" or "CHEQUE";
    partial void OnMethodChanged(string value)
    {
        OnPropertyChanged(nameof(NeedsReference));
        OnPropertyChanged(nameof(MethodIndex));
    }

    public string CountedText
    {
        get
        {
            var counted = Drawer.Sum(d => d.ValueMinor * d.CountValue);
            var expected = (Shift?.ExpectedCash ?? Shift?.OpeningFloat)?.AmountMinor ?? 0;
            return L.Format("Cashier.Counted", new Money(counted).Display(L.Language), new Money(counted - expected).Display(L.Language));
        }
    }

    public async Task LoadAsync()
    {
        await GuardAsync(async () =>
        {
            var today = DateOnly.FromDateTime(clock.GetLocalNow().DateTime);
            var shifts = await api.GetShiftsAsync(context.BranchId, today);
            Shift = shifts.FirstOrDefault(s => s.Status == "OPEN" && s.CashierId == context.UserId);
            foreach (var d in Drawer) d.PropertyChanged += (_, _) => OnPropertyChanged(nameof(CountedText));
            RefreshOffline();
            if (book?.Pending.Count > 0) await SyncAsync();
        });
    }

    [RelayCommand]
    private Task OpenShiftAsync() => GuardAsync(async () =>
    {
        var minor = Money.ParseMinor(OpeningFloat) ?? throw new FormatException();
        Shift = await api.OpenShiftAsync(new OpenShiftRequest(context.BranchId, new Money(minor)));
        if (OfflineEnabled) await ReserveNumbersAsync();
    });

    [RelayCommand]
    private Task CloseShiftAsync() => GuardAsync(async () =>
    {
        if (Shift is not { } shift) return;
        if (book?.Pending.Any(p => p.ShiftId == shift.Id) == true)
        {
            Error = L["Cashier.SyncBeforeClose"];
            return;
        }
        var counts = Drawer.Where(d => d.CountValue > 0).Select(d => new Denomination(d.ValueMinor, d.CountValue)).ToList();
        var closed = await api.CloseShiftAsync(shift.Id, new CloseShiftRequest(counts));
        book?.ReleaseShift(shift.Id);
        Shift = closed;
        Status = L.Format("Cashier.Closed",
            closed.ExpectedCash?.Display(L.Language) ?? "—", closed.CountedCash?.Display(L.Language) ?? "—", closed.Variance?.Display(L.Language) ?? "—");
        foreach (var d in Drawer) d.Count = "";
        RefreshOffline();
    });

    /// <summary>Asks the server for a block of receipt numbers this PC may use if the connection drops.</summary>
    [RelayCommand]
    private Task ReserveNumbersAsync() => GuardAsync(async () =>
    {
        if (book is null || Shift is not { } shift || !ShiftOpen) return;
        var block = await api.ReserveReceiptBlockAsync(new ReceiptBlockRequest(shift.Id, book.DeviceId, BlockSize));
        book.AddBlock(shift.Id, block);
        RefreshOffline();
    });

    [RelayCommand]
    private Task SearchAsync() => GuardAsync(async () =>
    {
        Results.Clear();
        if (Query.Trim().Length < 2) return;
        var page = await api.SearchStudentsAsync(Query, 20);
        foreach (var s in page.Items) Results.Add(s);
        // A barcode or exact code match opens the student directly.
        if (page.Items.Count == 1) await SelectAsync(page.Items[0]);
    });

    [RelayCommand]
    private Task SelectAsync(StudentSummary? student) => GuardAsync(async () =>
    {
        if (student is null) return;
        Student = student;
        _attemptKey = null;
        LastPayment = null;
        Status = null;
        await LoadAccountAsync(student.Id);
    });

    /// <summary>Opens the account of someone who is not in the student search, such as an external tutoring learner.</summary>
    public Task OpenPayerAsync(Guid payerId, string name) =>
        SelectAsync(new StudentSummary(payerId, null, new LocalizedText(name), null, null, null, false));

    private async Task LoadAccountAsync(Guid studentId)
    {
        var ledger = await api.GetLedgerAsync(studentId);
        var invoices = await api.GetInvoicesAsync(studentId);
        Balance = ledger.Balance.Display(L.Language);
        Overdue = ledger.Overdue.Display(L.Language);
        Invoices.Clear();
        foreach (var i in invoices.Items.Where(i => i.Status is not ("PAID" or "VOID") && i.Balance.AmountMinor > 0).OrderBy(i => i.DueOn))
        {
            var row = new InvoiceRow(i, L.Language);
            row.PropertyChanged += (_, e) => { if (e.PropertyName == nameof(InvoiceRow.Selected)) SuggestAmount(); };
            Invoices.Add(row);
        }
        SuggestAmount();
    }

    private void SuggestAmount()
    {
        _attemptKey = null;
        var chosen = Invoices.Where(r => r.Selected).ToList();
        var total = (chosen.Count > 0 ? chosen : Invoices.ToList()).Sum(r => r.Invoice.Balance.AmountMinor);
        Amount = total > 0 ? new Money(total).Plain().Replace(",", "", StringComparison.Ordinal) : "";
    }

    partial void OnAmountChanged(string value) => _attemptKey = null;

    [RelayCommand]
    private async Task CollectAsync()
    {
        Error = null;
        Status = null;
        if (Student is not { } student) return;
        if (Money.ParseMinor(Amount) is not (> 0 and var minor))
        {
            Error = L["Cashier.InvalidAmount"];
            return;
        }
        if (NeedsReference && string.IsNullOrWhiteSpace(Reference))
        {
            Error = L["Error.reference-required"];
            return;
        }
        var amount = new Money(minor);
        var key = _attemptKey ??= Guid.NewGuid().ToString();
        try
        {
            var payment = await api.RecordPaymentAsync(new PaymentWrite(student.Id, Method, amount, Shift?.Id, NullIfBlank(Reference)), key);
            _attemptKey = null;
            LastPayment = payment;
            Reference = "";
            Status = L.Format("Cashier.Collected", payment.ReceiptNumber ?? "", amount.Display(L.Language));
            await PrintAsync(payment, thermal: printer is not null);
            await LoadAccountAsync(student.Id);
            if (Shift is { } s) Shift = (await api.GetShiftsAsync(context.BranchId, DateOnly.FromDateTime(clock.GetLocalNow().DateTime))).FirstOrDefault(x => x.Id == s.Id) ?? s;
        }
        catch (HttpRequestException)
        {
            if (Method == "CASH" && OfflineEnabled && Shift is { } shift && ShiftOpen)
                await CollectOfflineAsync(key, shift, student, amount);
            else
                Error = L["Error.network"];
        }
        catch (ApiException e)
        {
            Error = L.Get($"Error.{e.Code}", e.Detail ?? L["Error.unknown"]);
        }
    }

    private async Task CollectOfflineAsync(string key, CashierShift shift, StudentSummary student, Money amount)
    {
        var name = student.FullName.Resolve(L.Language);
        var payment = book!.Record(key, shift.Id, student.Id, name, amount, clock.GetUtcNow());
        if (payment is null)
        {
            Error = L["Cashier.NoNumbers"];
            return;
        }
        _attemptKey = null;
        RefreshOffline();
        Status = L.Format("Cashier.CollectedOffline", payment.ReceiptNumber, amount.Display(L.Language));
        var content = new ReceiptContent(
            context.Institution, L["Cashier.ReceiptTitle"], payment.ReceiptNumber,
            TimeZoneInfo.ConvertTime(payment.CollectedAt, TimeZoneInfo.Local).ToString("yyyy-MM-dd HH:mm", System.Globalization.CultureInfo.InvariantCulture),
            $"{name} ({student.StudentCode})", amount.Display(L.Language), L.Get("Method.CASH", "CASH"), context.CashierName,
            L["Cashier.OfflineNote"], L.IsRightToLeft);
        try
        {
            await printer!.PrintAsync(EscPos.Receipt(rasterizer!.Render(content), openDrawer: true));
        }
        catch (Exception e) when (e is IOException or System.Net.Sockets.SocketException or OperationCanceledException or UnauthorizedAccessException)
        {
            Error = L.Format("Cashier.PrintFailed", payment.ReceiptNumber);
        }
    }

    [RelayCommand]
    private Task PrintA4Async() => LastPayment is { } p ? GuardAsync(() => PrintAsync(p, thermal: false)) : Task.CompletedTask;

    [RelayCommand]
    private Task ReprintAsync() => LastPayment is { } p ? GuardAsync(() => PrintAsync(p, thermal: printer is not null)) : Task.CompletedTask;

    private async Task PrintAsync(Payment payment, bool thermal)
    {
        if (payment.ReceiptId is not { } receiptId) return;
        var bytes = await api.GetReceiptAsync(receiptId, thermal);
        if (!thermal)
        {
            await opener.OpenAsync(bytes, $"{payment.ReceiptNumber}.pdf");
            return;
        }
        try
        {
            await printer!.PrintAsync(EscPos.Receipt(PngDecoder.Decode(bytes), openDrawer: payment.Method == "CASH"));
        }
        catch (Exception e) when (e is IOException or System.Net.Sockets.SocketException or OperationCanceledException or UnauthorizedAccessException or InvalidDataException)
        {
            // The payment stands; only the slip failed. The cashier can reprint or print A4.
            Error = L.Format("Cashier.PrintFailed", payment.ReceiptNumber ?? "");
        }
    }

    /// <summary>Sends cash taken offline; safe to repeat. Refused payments stay listed for the accountant.</summary>
    [RelayCommand]
    private async Task SyncAsync()
    {
        if (book is null) return;
        try
        {
            var result = await book.SyncAsync(api);
            if (result.Sent > 0 || result.Failed > 0) Status = L.Format("Cashier.Synced", result.Sent, result.Failed, result.Left);
        }
        catch (ApiException e)
        {
            Error = L.Get($"Error.{e.Code}", L["Error.unknown"]);
        }
        RefreshOffline();
    }

    private void RefreshOffline()
    {
        PendingCount = book?.Pending.Count ?? 0;
        NumbersLeft = book is not null && Shift is { } s ? book.Remaining(s.Id) : 0;
    }

    private static string? NullIfBlank(string s) => string.IsNullOrWhiteSpace(s) ? null : s.Trim();

    private async Task GuardAsync(Func<Task> action)
    {
        Error = null;
        try
        {
            await action();
        }
        catch (ApiException e)
        {
            Error = L.Get($"Error.{e.Code}", e.Detail ?? L["Error.unknown"]);
        }
        catch (HttpRequestException)
        {
            Error = L["Error.network"];
        }
        catch (FormatException)
        {
            Error = L["Cashier.InvalidAmount"];
        }
    }
}
