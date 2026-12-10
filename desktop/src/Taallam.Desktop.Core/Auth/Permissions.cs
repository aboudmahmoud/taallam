namespace Taallam.Desktop.Core.Auth;

/// <summary>Same rule as the server's PermissionMatcher: a trailing '*' matches the rest, a '*' in the middle exactly one segment.</summary>
public static class Permissions
{
    public static bool Allows(IEnumerable<string> granted, string required) => granted.Any(g => Matches(g, required));

    public static bool Matches(string granted, string required)
    {
        if (granted == required) return true;
        // An institution's "*" never covers platform permissions (ADR-0022).
        if (required.StartsWith("platform:", StringComparison.Ordinal) && !granted.StartsWith("platform:", StringComparison.Ordinal)) return false;
        if (granted == "*") return true;
        var g = granted.Split(':');
        var r = required.Split(':');
        for (var i = 0; i < g.Length; i++)
        {
            if (g[i] == "*" && i == g.Length - 1) return r.Length > i;
            if (i >= r.Length || (g[i] != "*" && g[i] != r[i])) return false;
        }
        return g.Length == r.Length;
    }
}
