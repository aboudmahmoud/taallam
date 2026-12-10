namespace Taallam.Desktop.Core.Api;

// School store and canteen (M34), schemas Product, PosSale, CanteenWallet and CanteenPurchase.

public sealed record Product(Guid Id, string Sku, string? Barcode, LocalizedText Name, string? Category, Money Price, int? Stock);

public sealed record SaleLine(Guid ProductId, int Quantity, Money UnitPrice);

public sealed record PosSaleWrite(Guid? BranchId, Guid? StudentId, IReadOnlyList<SaleLine> Lines, string Method, string? Reference, bool ChargeToLedger);

public sealed record PosSale(Guid Id, Money Total, string? ReceiptNumber, DateTimeOffset At, bool Voided);

public sealed record CanteenPurchaseWrite(string StudentQr, IReadOnlyList<SaleLine> Lines);

public sealed record CanteenPurchase(Guid SaleId, Guid StudentId, Money Total, Money Balance);

public sealed record CanteenWallet(
    Guid StudentId, LocalizedText? StudentName, Money Balance, Money? DailyLimit, Money SpentToday, List<string> Allergies, List<Guid> BlockedProductIds);
