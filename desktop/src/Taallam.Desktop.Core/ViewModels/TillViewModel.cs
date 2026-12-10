using System.Collections.ObjectModel;
using System.Globalization;
using System.Net.Http;
using CommunityToolkit.Mvvm.ComponentModel;
using CommunityToolkit.Mvvm.Input;
using Taallam.Desktop.Core.Api;
using Taallam.Desktop.Core.Localization;
using Taallam.Desktop.Core.Printing;

namespace Taallam.Desktop.Core.ViewModels;

public sealed record ProductRow(Product Product, string Name, string Price, string Stock);

public sealed partial class TillLine(Product product, string name, string language) : ObservableObject
{
    public Product Product { get; } = product;
    public string Name { get; } = name;

    [ObservableProperty]
    [NotifyPropertyChangedFor(nameof(Total))]
    private int _quantity = 1;

    public long TotalMinor => Product.Price.AmountMinor * Quantity;
    public string Total => (Product.Price with { AmountMinor = TotalMinor }).Display(language);
}

/// <summary>
/// The till of the school store or the canteen (M34). Products are added by barcode or from the list. The store takes money
/// through the cashier's open shift (or puts the sale on a student's account) and prints a receipt; the canteen charges the
/// wallet of the card that was scanned. The server decides: prices, stock, limits and allergies are checked there, so
/// nothing is sold without a connection.
/// </summary>
public sealed partial class TillViewModel(
    TaallamApi api, Localizer localizer, CashierContext context, bool canteen, IReceiptPrinter? printer = null, IReceiptRasterizer? rasterizer = null) : ObservableObject
{
    // One key per sale: a retry after a lost answer reuses it, so the server never sells or charges twice.
    private string? _attemptKey;
    private List<Product> _products = [];

    public Localizer L { get; } = localizer;
    public bool IsCanteen { get; } = canteen;
    public bool IsStore => !IsCanteen;
    public ObservableCollection<ProductRow> Products { get; } = [];
    public ObservableCollection<TillLine> Lines { get; } = [];
    public IReadOnlyList<string> MethodLabels => CashierViewModel.Methods.Select(m => L.Get($"Method.{m}", m)).ToList();

    [ObservableProperty] private string _scan = "";
    [ObservableProperty] private string? _status;
    [ObservableProperty] private string? _error;

    // Store
    [ObservableProperty]
    [NotifyPropertyChangedFor(nameof(NeedsReference))]
    private int _methodIndex;
    [ObservableProperty] private string _reference = "";
    [ObservableProperty] private string _studentQuery = "";
    [ObservableProperty]
    [NotifyPropertyChangedFor(nameof(NeedsReference))]
    private bool _onAccount;
    [ObservableProperty]
    [NotifyPropertyChangedFor(nameof(StudentName))]
    private StudentSummary? _student;

    // Canteen
    [ObservableProperty] private string _card = "";
    [ObservableProperty]
    [NotifyPropertyChangedFor(nameof(WalletName), nameof(WalletText), nameof(AllergyText))]
    [NotifyCanExecuteChangedFor(nameof(SellCommand))]
    private CanteenWallet? _wallet;
    private string _cardOfWallet = "";

    /// <summary>The sale just made, while it can still be cancelled here.</summary>
    [ObservableProperty]
    [NotifyCanExecuteChangedFor(nameof(CancelSaleCommand))]
    private Guid? _lastSale;
    [ObservableProperty]
    [NotifyCanExecuteChangedFor(nameof(CancelSaleCommand))]
    private string _cancelReason = "";

    public string Method => CashierViewModel.Methods[Math.Clamp(MethodIndex, 0, CashierViewModel.Methods.Length - 1)];
    public bool NeedsReference => IsStore && !OnAccount && Method is "CARD" or "TRANSFER" or "CHEQUE";
    public string StudentName => Student is { } s ? $"{s.FullName.Resolve(L.Language)} ({s.StudentCode})" : "";
    public long TotalMinor => Lines.Sum(l => l.TotalMinor);
    public string TotalText => new Money(TotalMinor, Lines.FirstOrDefault()?.Product.Price.Currency ?? "EGP").Display(L.Language);
    public string WalletName => Wallet?.StudentName?.Resolve(L.Language) ?? "";
    public string WalletText => Wallet is not { } w ? "" : w.DailyLimit is { } limit
        ? L.Format("Till.WalletLimited", w.Balance.Display(L.Language), (limit with { AmountMinor = Math.Max(0, limit.AmountMinor - w.SpentToday.AmountMinor) }).Display(L.Language))
        : L.Format("Till.Wallet", w.Balance.Display(L.Language));
    public string AllergyText => Wallet is { Allergies.Count: > 0 } w ? L.Format("Till.Allergies", string.Join(" · ", w.Allergies)) : "";

    public Task LoadAsync() => RunAsync(LoadProductsAsync);

    private async Task LoadProductsAsync()
    {
        _products = await api.GetProductsAsync(IsCanteen);
        ShowProducts();
        // A price may have changed since a product was added: the cart always shows what will be charged.
        foreach (var old in Lines.ToList())
        {
            var now = _products.FirstOrDefault(p => p.Id == old.Product.Id);
            var at = Lines.IndexOf(old);
            if (now is null) Lines.RemoveAt(at);
            else if (now.Price != old.Product.Price) Lines[at] = new TillLine(now, old.Name, L.Language) { Quantity = old.Quantity };
        }
        Changed();
    }

    private void ShowProducts()
    {
        var q = Scan.Trim();
        Products.Clear();
        foreach (var p in _products)
        {
            var name = p.Name.Resolve(L.Language);
            if (q.Length > 0 && !name.Contains(q, StringComparison.CurrentCultureIgnoreCase) && !p.Sku.Contains(q, StringComparison.OrdinalIgnoreCase) && p.Barcode != q) continue;
            Products.Add(new ProductRow(p, name, p.Price.Display(L.Language), p.Stock is { } n ? L.Format("Till.Stock", n) : ""));
        }
    }

    partial void OnScanChanged(string value) => ShowProducts();

    /// <summary>Enter in the scan box: a barcode or product code adds it; a name adds it when only one product matches.</summary>
    [RelayCommand]
    private void AddScanned()
    {
        var code = Util.Phone.ToLatinDigits(Scan).Trim();
        if (code.Length == 0) return;
        var product = _products.FirstOrDefault(p => p.Barcode == code || string.Equals(p.Sku, code, StringComparison.OrdinalIgnoreCase)) ?? (Products.Count == 1 ? Products[0].Product : null);
        Status = null;
        Error = product is null ? L.Format("Till.Unknown", code) : null;
        if (product is null) return;
        Add(product);
        Scan = "";
    }

    [RelayCommand]
    private void AddProduct(ProductRow? row)
    {
        if (row is not null) Add(row.Product);
    }

    private void Add(Product product)
    {
        if (Lines.FirstOrDefault(l => l.Product.Id == product.Id) is { } line) line.Quantity++;
        else Lines.Add(new TillLine(product, product.Name.Resolve(L.Language), L.Language));
        Changed();
    }

    [RelayCommand]
    private void TakeOne(TillLine? line)
    {
        if (line is null) return;
        if (line.Quantity > 1) line.Quantity--;
        else Lines.Remove(line);
        Changed();
    }

    private void Changed()
    {
        _attemptKey = null;
        OnPropertyChanged(nameof(TotalMinor));
        OnPropertyChanged(nameof(TotalText));
        SellCommand.NotifyCanExecuteChanged();
    }

    partial void OnMethodIndexChanged(int value) => _attemptKey = null;
    partial void OnOnAccountChanged(bool value) => _attemptKey = null;
    partial void OnStudentChanged(StudentSummary? value) => _attemptKey = null;
    partial void OnReferenceChanged(string value) => _attemptKey = null;

    /// <summary>The student a store sale is for; needed only to put it on their account.</summary>
    [RelayCommand]
    private Task FindStudentAsync() => RunAsync(async () =>
    {
        Student = null;
        if (StudentQuery.Trim().Length < 2) return;
        var page = await api.SearchStudentsAsync(StudentQuery, 2);
        if (page.Items.Count == 1) Student = page.Items[0];
        else Error = L[page.Items.Count == 0 ? "Till.NoStudent" : "Till.ManyStudents"];
    });

    /// <summary>The scanner types the card's code and Enter.</summary>
    [RelayCommand]
    private Task ReadCardAsync() => RunAsync(async () =>
    {
        var card = Card.Trim();
        Card = "";
        Wallet = null;
        _attemptKey = null;
        if (card.Length == 0) return;
        Wallet = await api.ReadCanteenCardAsync(card);
        _cardOfWallet = card;
    });

    private bool CanSell => Lines.Count > 0 && TotalMinor > 0 && (IsStore || Wallet is not null);

    [RelayCommand(CanExecute = nameof(CanSell))]
    private Task SellAsync() => IsCanteen ? SellFromWalletAsync() : SellForMoneyAsync();

    private async Task SellFromWalletAsync()
    {
        var wallet = Wallet!;
        var lines = WriteLines();
        var key = _attemptKey ??= Guid.NewGuid().ToString();
        await RunSaleAsync(async () =>
        {
            var done = await api.BuyFromCanteenAsync(new CanteenPurchaseWrite(_cardOfWallet, lines), key);
            Sold(done.SaleId);
            Status = L.Format("Till.Charged", done.Total.Display(L.Language), wallet.StudentName?.Resolve(L.Language) ?? "", done.Balance.Display(L.Language));
            // The next purchase starts with the next card.
            Wallet = null;
        });
    }

    private async Task SellForMoneyAsync()
    {
        Status = null;
        if (OnAccount && Student is null)
        {
            Error = L["Till.AccountNeedsStudent"];
            return;
        }
        if (NeedsReference && string.IsNullOrWhiteSpace(Reference))
        {
            Error = L["Error.reference-required"];
            return;
        }
        var items = Lines.Select(l => $"{l.Quantity} × {l.Name} — {l.Total}").ToList();
        var (method, onAccount, student) = (Method, OnAccount, Student);
        // For a student the sale belongs to the student's branch, which the server knows.
        var sale = new PosSaleWrite(student is null ? context.BranchId : null, student?.Id, WriteLines(), method, NeedsReference ? Reference.Trim() : null, onAccount);
        var key = _attemptKey ??= Guid.NewGuid().ToString();
        PosSale? done = null;
        await RunSaleAsync(async () =>
        {
            done = await api.SellAsync(sale, key);
            Sold(done.Id);
            (Reference, StudentQuery, Student, OnAccount) = ("", "", null, false);
            Status = done.ReceiptNumber is { } n ? L.Format("Till.Sold", n, done.Total.Display(L.Language)) : L.Format("Till.SoldOnAccount", done.Total.Display(L.Language));
        });
        if (done?.ReceiptNumber is { } number) await PrintAsync(done, number, method, student, items);
    }

    private List<SaleLine> WriteLines() => Lines.Select(l => new SaleLine(l.Product.Id, l.Quantity, l.Product.Price)).ToList();

    private void Sold(Guid id)
    {
        LastSale = id;
        CancelReason = "";
        Lines.Clear();
        Changed();
    }

    private async Task PrintAsync(PosSale sale, string number, string method, StudentSummary? student, IReadOnlyList<string> items)
    {
        if (printer is null || rasterizer is null) return;
        var content = new ReceiptContent(
            context.Institution, L["Cashier.ReceiptTitle"], number, sale.At.ToLocalTime().ToString("yyyy-MM-dd HH:mm", CultureInfo.InvariantCulture),
            student is null ? "" : $"{student.FullName.Resolve(L.Language)} ({student.StudentCode})", sale.Total.Display(L.Language), L.Get($"Method.{method}", method),
            context.CashierName, "", L.IsRightToLeft, items);
        try
        {
            await printer.PrintAsync(EscPos.Receipt(rasterizer.Render(content), openDrawer: method == "CASH"));
        }
        catch (Exception e) when (e is IOException or System.Net.Sockets.SocketException or OperationCanceledException or UnauthorizedAccessException)
        {
            // The sale stands; only the slip failed.
            Error = L.Format("Till.PrintFailed", number);
        }
    }

    private bool CanCancelSale => LastSale is not null && !string.IsNullOrWhiteSpace(CancelReason);

    /// <summary>Takes back the sale just made: goods return to stock and the money, wallet or account is put right.</summary>
    [RelayCommand(CanExecute = nameof(CanCancelSale))]
    private Task CancelSaleAsync() => RunAsync(async () =>
    {
        await api.VoidSaleAsync(IsCanteen, LastSale!.Value, CancelReason.Trim());
        LastSale = null;
        CancelReason = "";
        Status = L["Till.Cancelled"];
        await LoadProductsAsync();
    });

    /// <summary>A sale, then fresh stock. A refusal keeps the cart; a lost answer also keeps the key, so pressing again is safe.</summary>
    private async Task RunSaleAsync(Func<Task> sell)
    {
        Status = null;
        Error = null;
        try
        {
            await sell();
        }
        catch (ApiException e)
        {
            Error = L.Get($"Error.{e.Code}", e.Detail ?? L["Error.unknown"]);
        }
        catch (HttpRequestException)
        {
            Error = L["Till.NoAnswer"];
            return;
        }
        // Not through RunAsync: its messages must not replace what the sale just said.
        if (await Guard.RunAsync(L, LoadProductsAsync) is { } stale) Error ??= stale;
    }

    private async Task RunAsync(Func<Task> action)
    {
        Status = null;
        Error = null;
        if (await Guard.RunAsync(L, action) is { } failed) Error = failed;
    }
}
