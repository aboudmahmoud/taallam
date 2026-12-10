using System.Globalization;
using Avalonia.Data.Converters;
using Avalonia.Media;

namespace Taallam.Desktop;

/// <summary>Maps Localizer.IsRightToLeft to the window's FlowDirection so the whole UI mirrors for Arabic.</summary>
public sealed class FlowDirectionConverter : IValueConverter
{
    public static readonly FlowDirectionConverter Instance = new();

    public object Convert(object? value, Type targetType, object? parameter, CultureInfo culture) =>
        value is true ? FlowDirection.RightToLeft : FlowDirection.LeftToRight;

    public object ConvertBack(object? value, Type targetType, object? parameter, CultureInfo culture) =>
        value is FlowDirection.RightToLeft;
}
