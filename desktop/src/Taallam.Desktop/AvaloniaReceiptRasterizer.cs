using System.Runtime.InteropServices;
using Avalonia;
using Avalonia.Controls;
using Avalonia.Layout;
using Avalonia.Media;
using Avalonia.Media.Imaging;
using Avalonia.Platform;
using Taallam.Desktop.Core.Printing;

namespace Taallam.Desktop;

/// <summary>
/// Draws an offline receipt with Avalonia's text engine, which shapes Arabic (joined letters, right-to-left), into a
/// 576-dot-wide greyscale image for the ESC/POS printer. Online receipts come pre-rendered from the server instead.
/// </summary>
public sealed class AvaloniaReceiptRasterizer : IReceiptRasterizer
{
    public MonoBitmap Render(ReceiptContent c)
    {
        var flow = c.RightToLeft ? FlowDirection.RightToLeft : FlowDirection.LeftToRight;
        TextBlock Line(string text, double size, FontWeight weight = FontWeight.Normal, TextAlignment align = TextAlignment.Start) => new()
        {
            Text = text, FontSize = size, FontWeight = weight, TextAlignment = align, TextWrapping = TextWrapping.Wrap,
            Foreground = Brushes.Black, FlowDirection = flow, Margin = new Thickness(0, 2),
        };
        var panel = new StackPanel
        {
            Width = EscPos.PaperDots, Background = Brushes.White, Margin = new Thickness(0), FlowDirection = flow,
            Children =
            {
                Line(c.Institution, 30, FontWeight.Bold, TextAlignment.Center),
                Line(c.Title, 24, FontWeight.SemiBold, TextAlignment.Center),
                new Border { Height = 2, Background = Brushes.Black, Margin = new Thickness(0, 6) },
                Line(c.Number, 26, FontWeight.Bold, TextAlignment.Center),
                Line(c.Date, 22),
                Line(c.Student, 24),
                Line(c.Method, 22),
                Line(c.Amount, 34, FontWeight.Bold, TextAlignment.Center),
                Line(c.Cashier, 20),
                new Border { Height = 2, Background = Brushes.Black, Margin = new Thickness(0, 6) },
                Line(c.Note, 20, FontWeight.Normal, TextAlignment.Center),
            },
        };
        // The goods of a store sale, above the method and the total.
        foreach (var (text, i) in (c.Lines ?? []).Select((t, i) => (t, i))) panel.Children.Insert(6 + i, Line(text, 22));
        panel.Measure(new Size(EscPos.PaperDots, double.PositiveInfinity));
        panel.Arrange(new Rect(0, 0, EscPos.PaperDots, panel.DesiredSize.Height));
        var size = new PixelSize(EscPos.PaperDots, Math.Max(1, (int)Math.Ceiling(panel.DesiredSize.Height)));

        using var bitmap = new RenderTargetBitmap(size, new Vector(96, 96));
        bitmap.Render(panel);
        var stride = size.Width * 4;
        var buffer = Marshal.AllocHGlobal(stride * size.Height);
        try
        {
            bitmap.CopyPixels(new PixelRect(size), buffer, stride * size.Height, stride);
            var bgra = new byte[stride * size.Height];
            Marshal.Copy(buffer, bgra, 0, bgra.Length);
            var grey = new byte[size.Width * size.Height];
            for (var i = 0; i < grey.Length; i++)
            {
                byte b = bgra[i * 4], g = bgra[i * 4 + 1], r = bgra[i * 4 + 2], a = bgra[i * 4 + 3];
                var luma = MonoBitmap.Luma(r, g, b);
                // Premultiplied pixels over white paper.
                grey[i] = (byte)Math.Min(255, luma + 255 - a);
            }
            return new MonoBitmap(size.Width, size.Height, grey);
        }
        finally
        {
            Marshal.FreeHGlobal(buffer);
        }
    }
}
