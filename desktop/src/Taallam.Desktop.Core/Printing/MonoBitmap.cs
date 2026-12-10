namespace Taallam.Desktop.Core.Printing;

/// <summary>An 8-bit greyscale image (0 = black, 255 = white), row-major. The common form between rendering and printing.</summary>
public sealed class MonoBitmap
{
    public MonoBitmap(int width, int height, byte[] luminance)
    {
        if (width <= 0 || height <= 0) throw new ArgumentOutOfRangeException(nameof(width), "The image is empty.");
        if (luminance.Length != width * height) throw new ArgumentException("Pixel count does not match the size.", nameof(luminance));
        Width = width;
        Height = height;
        Luminance = luminance;
    }

    public int Width { get; }
    public int Height { get; }
    public byte[] Luminance { get; }

    public byte this[int x, int y] => Luminance[y * Width + x];

    /// <summary>ITU-R BT.601 luma in integers, so the same pixels always give the same grey on every machine.</summary>
    public static byte Luma(byte r, byte g, byte b) => (byte)((299 * r + 587 * g + 114 * b + 500) / 1000);
}
