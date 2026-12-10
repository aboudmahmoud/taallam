using System.Runtime.CompilerServices;
using Taallam.Desktop.Core.Printing;

namespace Taallam.Desktop.Core.Tests;

public sealed class ReceiptPrintingTests
{
    /// <summary>
    /// A receipt-like test card at the printer's full width: a frame, a thick rule, a diagonal and blocks of "glyphs"
    /// in grey levels either side of the threshold. Drawn from integer maths only, so it is the same on every machine.
    /// </summary>
    private static (byte R, byte G, byte B) Card(int x, int y)
    {
        var frame = x < 4 || x >= 572 || y < 4 || y >= 236;
        var rule = y is >= 60 and < 66;
        var diagonal = Math.Abs(x - y * 2) < 3;
        var glyph = y is >= 90 and < 130 && (x / 24) % 2 == 0 && (x % 24) < 18;
        var light = y is >= 150 and < 190 && x is >= 100 and < 476; // 0xA0 grey: above the threshold → paper
        var dark = y is >= 195 and < 225 && x is >= 100 and < 476;  // 0x60 grey: below the threshold → printed
        if (frame || rule || diagonal || glyph) return (0, 0, 0);
        if (light) return (0xA0, 0xA0, 0xA0);
        if (dark) return (0x60, 0x60, 0x60);
        return (255, 255, 255);
    }

    private static string GoldenPath([CallerFilePath] string source = "") => Path.Combine(Path.GetDirectoryName(source)!, "Golden", "receipt-80mm.escpos");

    /// <summary>
    /// AT-4.5: an 80 mm receipt goes to the printer as a raster image (Arabic is shaped before it reaches the printer).
    /// The bytes must match the reviewed golden file exactly; set UPDATE_GOLDEN=1 to rewrite it after an intended change.
    /// </summary>
    [Fact]
    public void Thermal_receipt_matches_the_golden_file()
    {
        var png = TestPng.Rgb(EscPos.PaperDots, 240, Card, y => (byte)(y % 5));
        var bytes = EscPos.Receipt(PngDecoder.Decode(png), openDrawer: true);
        var path = GoldenPath();
        if (Environment.GetEnvironmentVariable("UPDATE_GOLDEN") == "1")
        {
            Directory.CreateDirectory(Path.GetDirectoryName(path)!);
            File.WriteAllBytes(path, bytes);
        }
        Assert.True(File.Exists(path), $"Golden file missing: {path}");
        Assert.Equal(File.ReadAllBytes(path), bytes);
    }

    [Fact]
    public void Raster_commands_are_well_formed()
    {
        var image = PngDecoder.Decode(TestPng.Rgb(EscPos.PaperDots, 240, Card));
        var bytes = EscPos.Receipt(image, openDrawer: true);

        Assert.Equal(new byte[] { 0x1B, 0x40, 0x1B, 0x70, 0x00, 0x19, 0xFA }, bytes[..7]);
        Assert.Equal(new byte[] { 0x1B, 0x64, 0x04, 0x1D, 0x56, 0x42, 0x00 }, bytes[^7..]);
        // Two bands: 128 rows then 112 rows, each 72 bytes (576 dots) wide.
        var first = 7;
        Assert.Equal(new byte[] { 0x1D, 0x76, 0x30, 0x00, 72, 0, 128, 0 }, bytes[first..(first + 8)]);
        var second = first + 8 + 72 * 128;
        Assert.Equal(new byte[] { 0x1D, 0x76, 0x30, 0x00, 72, 0, 112, 0 }, bytes[second..(second + 8)]);
        Assert.Equal(second + 8 + 72 * 112 + 7, bytes.Length);

        byte Row(int y, int byteIndex) => y < 128 ? bytes[first + 8 + y * 72 + byteIndex] : bytes[second + 8 + (y - 128) * 72 + byteIndex];
        Assert.Equal(0xFF, Row(0, 0));            // frame: top-left corner printed
        Assert.Equal(0x0F, Row(20, 71) & 0x0F);   // frame: last four dots of the right edge
        Assert.Equal(0x00, Row(170, 20));         // light grey stays paper
        Assert.Equal(0xFF, Row(210, 20));         // dark grey is printed
    }

    [Fact]
    public void Decoder_handles_every_png_filter_and_rejects_bad_input()
    {
        (byte, byte, byte) Gradient(int x, int y) => ((byte)(x * 7 + y), (byte)(x * 3), (byte)(255 - y * 5));
        var plain = PngDecoder.Decode(TestPng.Rgb(37, 23, Gradient));
        var filtered = PngDecoder.Decode(TestPng.Rgb(37, 23, Gradient, y => (byte)(y % 5)));
        Assert.Equal(plain.Luminance, filtered.Luminance);
        var (r, g, b) = Gradient(10, 5);
        Assert.Equal(MonoBitmap.Luma(r, g, b), filtered[10, 5]);

        Assert.Throws<InvalidDataException>(() => PngDecoder.Decode([1, 2, 3]));
        var truncated = TestPng.Rgb(37, 23, Gradient)[..60];
        Assert.Throws<InvalidDataException>(() => PngDecoder.Decode(truncated));
    }

    [Fact]
    public void Printer_addresses_are_parsed()
    {
        Assert.Null(ReceiptPrinters.FromAddress(""));
        Assert.IsType<NetworkReceiptPrinter>(ReceiptPrinters.FromAddress("tcp://192.168.1.50:9100"));
        Assert.IsType<SharedReceiptPrinter>(ReceiptPrinters.FromAddress(@"\\localhost\Thermal"));
        Assert.Throws<ArgumentException>(() => ReceiptPrinters.FromAddress("COM3"));
    }

    [Fact]
    public void Money_is_parsed_and_shown_without_floating_point()
    {
        Assert.Equal(150050, Api.Money.ParseMinor("1,500.5"));
        Assert.Equal(150025, Api.Money.ParseMinor("١٥٠٠٫٢٥"));
        Assert.Null(Api.Money.ParseMinor("12.345"));
        Assert.Null(Api.Money.ParseMinor("-3"));
        Assert.Equal("1,234,567.05", new Api.Money(123456705).Plain());
        Assert.Equal("1,500.00 ج.م", new Api.Money(150000).Display("ar"));
    }
}
