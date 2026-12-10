namespace Taallam.Desktop.Core.Printing;

/// <summary>What a receipt made on this PC shows (an offline payment, or a store sale with its goods); the UI layer draws it (with proper Arabic shaping) into a 576-dot image.</summary>
public sealed record ReceiptContent(
    string Institution, string Title, string Number, string Date, string Student, string Amount, string Method, string Cashier, string Note, bool RightToLeft,
    IReadOnlyList<string>? Lines = null);

public interface IReceiptRasterizer
{
    MonoBitmap Render(ReceiptContent content);
}
