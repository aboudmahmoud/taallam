namespace Taallam.Desktop.Core.Printing;

/// <summary>
/// ESC/POS commands for 80 mm thermal printers. The receipt is sent as a raster image (GS v 0) rather than as text:
/// printer code pages cannot shape Arabic (joined letters, right-to-left), so text would print broken (AT-4.5).
/// </summary>
public static class EscPos
{
    /// <summary>Printable width of an 80 mm head at 203 dpi.</summary>
    public const int PaperDots = 576;

    /// <summary>Rows per GS v 0 command; small bands keep within the input buffer of common printers.</summary>
    public const int BandRows = 128;

    private static readonly byte[] Initialize = [0x1B, 0x40];
    private static readonly byte[] FeedAndCut = [0x1B, 0x64, 0x04, 0x1D, 0x56, 0x42, 0x00];
    // ESC p m t1 t2: pulse drawer pin 2 for 50 ms on, 500 ms off.
    private static readonly byte[] DrawerKick = [0x1B, 0x70, 0x00, 0x19, 0xFA];

    /// <summary>Encodes a whole receipt: reset, the image in bands, feed and partial cut, optionally opening the cash drawer.</summary>
    public static byte[] Receipt(MonoBitmap image, bool openDrawer, byte threshold = 128)
    {
        if (image.Width > PaperDots) throw new ArgumentException($"The image is wider than {PaperDots} dots.", nameof(image));
        using var output = new MemoryStream();
        output.Write(Initialize);
        if (openDrawer) output.Write(DrawerKick);
        var bytesPerRow = (image.Width + 7) / 8;
        for (var top = 0; top < image.Height; top += BandRows)
        {
            var rows = Math.Min(BandRows, image.Height - top);
            output.Write([0x1D, 0x76, 0x30, 0x00, (byte)(bytesPerRow & 0xFF), (byte)(bytesPerRow >> 8), (byte)(rows & 0xFF), (byte)(rows >> 8)]);
            var band = new byte[bytesPerRow * rows];
            for (var y = 0; y < rows; y++)
            {
                for (var x = 0; x < image.Width; x++)
                {
                    // A dark pixel is a burnt dot; the most significant bit is the leftmost dot.
                    if (image[x, top + y] < threshold) band[y * bytesPerRow + x / 8] |= (byte)(0x80 >> (x % 8));
                }
            }
            output.Write(band);
        }
        output.Write(FeedAndCut);
        return output.ToArray();
    }
}
