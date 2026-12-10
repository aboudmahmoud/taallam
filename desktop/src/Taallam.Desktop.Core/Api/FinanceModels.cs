using System.Globalization;

namespace Taallam.Desktop.Core.Api;

/// <summary>Money as the API sends it (ADR-0010): integer minor units and an ISO currency; never a floating-point value.</summary>
public sealed record Money(long AmountMinor, string Currency = "EGP")
{
    /// <summary>"1,234.50": grouped major units and exactly two decimals, built from integers only.</summary>
    public string Plain()
    {
        var abs = Math.Abs(AmountMinor);
        var text = (abs / 100).ToString("#,0", CultureInfo.InvariantCulture) + "." + (abs % 100).ToString("00", CultureInfo.InvariantCulture);
        return AmountMinor < 0 ? "-" + text : text;
    }

    public string Display(string language) => language == "ar" && Currency == "EGP" ? $"{Plain()} ج.م" : $"{Currency} {Plain()}";

    /// <summary>Parses what a cashier types ("1500", "1,500.5", "١٥٠٠٫٥٠") into piastres; null when it is not a valid amount.</summary>
    public static long? ParseMinor(string? text)
    {
        if (string.IsNullOrWhiteSpace(text)) return null;
        var chars = text.Trim().Select(c => c is >= '٠' and <= '٩' ? (char)('0' + (c - '٠')) : c == '٫' ? '.' : c)
            .Where(c => c != ',' && c != '٬' && !char.IsWhiteSpace(c)).ToArray();
        var s = new string(chars);
        var dot = s.IndexOf('.');
        var whole = dot < 0 ? s : s[..dot];
        var frac = dot < 0 ? "" : s[(dot + 1)..];
        if (whole.Length == 0 || frac.Length > 2 || !whole.All(char.IsAsciiDigit) || !frac.All(char.IsAsciiDigit)) return null;
        if (!long.TryParse(whole, NumberStyles.None, CultureInfo.InvariantCulture, out var major) || major > long.MaxValue / 100 - 1) return null;
        return major * 100 + (frac.Length == 0 ? 0 : long.Parse(frac.PadRight(2, '0'), CultureInfo.InvariantCulture));
    }
}

public sealed record Invoice(Guid Id, string? Number, Guid StudentId, DateOnly DueOn, Money Total, Money Paid, Money Balance, string Status);

public sealed record DueAmount(DateOnly DueOn, Money Amount);

public sealed record StudentLedger(Guid StudentId, Money Balance, Money Overdue, DueAmount? NextDue);

public sealed record CashierShift(
    Guid Id, Guid BranchId, Guid CashierId, string Status, Money OpeningFloat,
    Money? ExpectedCash = null, Money? CountedCash = null, Money? Variance = null);

public sealed record OpenShiftRequest(Guid BranchId, Money OpeningFloat);

public sealed record Denomination(long ValueMinor, int Count);

public sealed record CloseShiftRequest(List<Denomination> Denominations);

public sealed record PaymentWrite(
    Guid StudentId, string Method, Money Amount, Guid? ShiftId = null, string? Reference = null,
    string? OfflineReceiptNumber = null, DateTimeOffset? CollectedAt = null);

public sealed record Payment(Guid Id, Guid StudentId, string Method, Money Amount, string Status, Guid? ReceiptId = null, string? ReceiptNumber = null);

public sealed record ReceiptBlockRequest(Guid ShiftId, string DeviceId, int Size);

public sealed record ReceiptBlock(string Prefix, long From, long To);
