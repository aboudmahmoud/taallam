using System.Buffers.Binary;
using System.IO.Compression;
using System.Text;

namespace Taallam.Desktop.Core.Tests;

/// <summary>Writes small RGB PNGs with a chosen filter per row, to exercise the decoder the way real encoders do.</summary>
internal static class TestPng
{
    public static byte[] Rgb(int width, int height, Func<int, int, (byte R, byte G, byte B)> pixel, Func<int, byte>? filterOfRow = null)
    {
        var stride = width * 3;
        var rows = new byte[height][];
        for (var y = 0; y < height; y++)
        {
            rows[y] = new byte[stride];
            for (var x = 0; x < width; x++)
            {
                var (r, g, b) = pixel(x, y);
                rows[y][x * 3] = r;
                rows[y][x * 3 + 1] = g;
                rows[y][x * 3 + 2] = b;
            }
        }
        using var raw = new MemoryStream();
        var prior = new byte[stride];
        for (var y = 0; y < height; y++)
        {
            var filter = filterOfRow?.Invoke(y) ?? 0;
            raw.WriteByte(filter);
            var line = rows[y];
            for (var i = 0; i < stride; i++)
            {
                int a = i >= 3 ? line[i - 3] : 0, b = prior[i], c = i >= 3 ? prior[i - 3] : 0;
                var predictor = filter switch
                {
                    0 => 0,
                    1 => a,
                    2 => b,
                    3 => (a + b) / 2,
                    _ => Paeth(a, b, c),
                };
                raw.WriteByte((byte)(line[i] - predictor));
            }
            prior = line;
        }
        using var compressed = new MemoryStream();
        using (var z = new ZLibStream(compressed, CompressionLevel.Optimal, leaveOpen: true)) raw.WriteTo(z);

        using var png = new MemoryStream();
        png.Write([0x89, 0x50, 0x4E, 0x47, 0x0D, 0x0A, 0x1A, 0x0A]);
        var header = new byte[13];
        BinaryPrimitives.WriteUInt32BigEndian(header, (uint)width);
        BinaryPrimitives.WriteUInt32BigEndian(header.AsSpan(4), (uint)height);
        header[8] = 8; // bit depth
        header[9] = 2; // RGB
        Chunk(png, "IHDR", header);
        Chunk(png, "IDAT", compressed.ToArray());
        Chunk(png, "IEND", []);
        return png.ToArray();
    }

    private static uint Crc(byte[] data)
    {
        var crc = 0xFFFFFFFFu;
        foreach (var b in data)
        {
            crc ^= b;
            for (var k = 0; k < 8; k++) crc = (crc & 1) != 0 ? 0xEDB88320u ^ (crc >> 1) : crc >> 1;
        }
        return ~crc;
    }

    private static int Paeth(int a, int b, int c)
    {
        int p = a + b - c, pa = Math.Abs(p - a), pb = Math.Abs(p - b), pc = Math.Abs(p - c);
        return pa <= pb && pa <= pc ? a : pb <= pc ? b : c;
    }

    private static void Chunk(Stream s, string type, byte[] data)
    {
        Span<byte> len = stackalloc byte[4];
        BinaryPrimitives.WriteUInt32BigEndian(len, (uint)data.Length);
        s.Write(len);
        var typed = Encoding.ASCII.GetBytes(type).Concat(data).ToArray();
        s.Write(typed);
        Span<byte> crc = stackalloc byte[4];
        BinaryPrimitives.WriteUInt32BigEndian(crc, Crc(typed));
        s.Write(crc);
    }
}
