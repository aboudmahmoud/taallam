using System.Text;
using System.Text.RegularExpressions;

namespace Taallam.Desktop.Core.Util;

/// <summary>Normalizes Egyptian mobile numbers typed in local formats (and Arabic-Indic digits) to E.164.</summary>
public static partial class Phone
{
    public static string? Normalize(string input)
    {
        var s = Whitespace().Replace(ToLatinDigits(input), "");
        if (International().IsMatch(s)) return s;
        if (DoubleZero().IsMatch(s)) return "+" + s[2..];
        if (EgyptLocal().IsMatch(s)) return "+2" + s;
        if (EgyptNoZero().IsMatch(s)) return "+20" + s;
        return null;
    }

    public static string ToLatinDigits(string s)
    {
        var sb = new StringBuilder(s.Length);
        foreach (var c in s)
        {
            sb.Append(c switch
            {
                >= '٠' and <= '٩' => (char)('0' + (c - '٠')),
                >= '۰' and <= '۹' => (char)('0' + (c - '۰')),
                _ => c,
            });
        }
        return sb.ToString();
    }

    [GeneratedRegex(@"[\s\-()]")] private static partial Regex Whitespace();
    [GeneratedRegex(@"^\+[1-9]\d{7,14}$")] private static partial Regex International();
    [GeneratedRegex(@"^00[1-9]\d{7,14}$")] private static partial Regex DoubleZero();
    [GeneratedRegex(@"^01[0125]\d{8}$")] private static partial Regex EgyptLocal();
    [GeneratedRegex(@"^1[0125]\d{8}$")] private static partial Regex EgyptNoZero();
}
