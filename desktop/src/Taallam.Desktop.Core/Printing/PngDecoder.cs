using System.Buffers.Binary;
using System.IO.Compression;

namespace Taallam.Desktop.Core.Printing;

/// <summary>
/// Decodes the receipt PNGs the server renders (8-bit greyscale, grey+alpha, RGB or RGBA; not interlaced) to greyscale,
/// so the thermal printer path needs no imaging library. Transparent pixels are composed over white paper.
/// </summary>
public static class PngDecoder
{
    private static readonly byte[] Signature = [0x89, 0x50, 0x4E, 0x47, 0x0D, 0x0A, 0x1A, 0x0A];

    public static MonoBitmap Decode(byte[] png)
    {
        if (png.Length < 8 || !png.AsSpan(0, 8).SequenceEqual(Signature)) throw new InvalidDataException("Not a PNG image.");
        int width = 0, height = 0, colorType = -1;
        using var idat = new MemoryStream();
        var pos = 8;
        while (pos + 8 <= png.Length)
        {
            var length = (int)BinaryPrimitives.ReadUInt32BigEndian(png.AsSpan(pos));
            var type = System.Text.Encoding.ASCII.GetString(png, pos + 4, 4);
            if (length < 0 || pos + 12 + length > png.Length) throw new InvalidDataException("Truncated PNG chunk.");
            var data = png.AsSpan(pos + 8, length);
            switch (type)
            {
                case "IHDR":
                    width = (int)BinaryPrimitives.ReadUInt32BigEndian(data);
                    height = (int)BinaryPrimitives.ReadUInt32BigEndian(data[4..]);
                    var bitDepth = data[8];
                    colorType = data[9];
                    var interlace = data[12];
                    if (bitDepth != 8 || interlace != 0 || colorType is not (0 or 2 or 4 or 6))
                        throw new InvalidDataException($"Unsupported PNG format (depth {bitDepth}, colour {colorType}, interlace {interlace}).");
                    break;
                case "IDAT":
                    idat.Write(data);
                    break;
                case "IEND":
                    pos = png.Length;
                    continue;
            }
            pos += 12 + length;
        }
        if (width <= 0 || height <= 0 || colorType < 0) throw new InvalidDataException("PNG has no header.");
        if ((long)width * height > 20_000_000) throw new InvalidDataException("PNG is too large for a receipt.");

        var channels = colorType switch { 0 => 1, 2 => 3, 4 => 2, _ => 4 };
        var stride = width * channels;
        var raw = new byte[(stride + 1) * height];
        idat.Position = 0;
        using (var z = new ZLibStream(idat, CompressionMode.Decompress))
        {
            var read = 0;
            while (read < raw.Length)
            {
                var n = z.Read(raw, read, raw.Length - read);
                if (n == 0) throw new InvalidDataException("PNG image data is truncated.");
                read += n;
            }
        }

        var prior = new byte[stride];
        var line = new byte[stride];
        var output = new byte[width * height];
        for (var y = 0; y < height; y++)
        {
            var filter = raw[y * (stride + 1)];
            Array.Copy(raw, y * (stride + 1) + 1, line, 0, stride);
            Unfilter(filter, line, prior, channels);
            for (var x = 0; x < width; x++)
            {
                var p = x * channels;
                var (grey, alpha) = colorType switch
                {
                    0 => (line[p], (byte)255),
                    4 => (line[p], line[p + 1]),
                    2 => (MonoBitmap.Luma(line[p], line[p + 1], line[p + 2]), (byte)255),
                    _ => (MonoBitmap.Luma(line[p], line[p + 1], line[p + 2]), line[p + 3]),
                };
                // Over white paper: out = grey·a + 255·(1−a).
                output[y * width + x] = (byte)((grey * alpha + 255 * (255 - alpha) + 127) / 255);
            }
            (prior, line) = (line, prior);
        }
        return new MonoBitmap(width, height, output);
    }

    private static void Unfilter(byte filter, byte[] line, byte[] prior, int bpp)
    {
        switch (filter)
        {
            case 0:
                return;
            case 1:
                for (var i = bpp; i < line.Length; i++) line[i] += line[i - bpp];
                return;
            case 2:
                for (var i = 0; i < line.Length; i++) line[i] += prior[i];
                return;
            case 3:
                for (var i = 0; i < line.Length; i++) line[i] += (byte)(((i >= bpp ? line[i - bpp] : 0) + prior[i]) / 2);
                return;
            case 4:
                for (var i = 0; i < line.Length; i++)
                {
                    int a = i >= bpp ? line[i - bpp] : 0, b = prior[i], c = i >= bpp ? prior[i - bpp] : 0;
                    int p = a + b - c, pa = Math.Abs(p - a), pb = Math.Abs(p - b), pc = Math.Abs(p - c);
                    line[i] += (byte)(pa <= pb && pa <= pc ? a : pb <= pc ? b : c);
                }
                return;
            default:
                throw new InvalidDataException($"Unknown PNG filter {filter}.");
        }
    }
}
