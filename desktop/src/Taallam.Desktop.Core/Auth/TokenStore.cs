using Taallam.Desktop.Core.Api;

namespace Taallam.Desktop.Core.Auth;

/// <summary>
/// Session tokens kept in memory only: a front-office PC is often shared, so closing the app ends the session (ADR-0013).
/// Refresh is single-flight because refresh tokens are single-use and reuse revokes the session.
/// </summary>
public sealed class TokenStore(TimeProvider time)
{
    private readonly SemaphoreSlim _refreshLock = new(1, 1);
    private string? _accessToken;
    private string? _refreshToken;
    private DateTimeOffset _expiresAt;

    public string? TenantCode { get; private set; }
    public bool HasSession => _refreshToken is not null;
    public event EventHandler? SessionEnded;

    public void Save(string tenantCode, TokenResponse tokens)
    {
        TenantCode = tenantCode;
        _accessToken = tokens.AccessToken;
        _refreshToken = tokens.RefreshToken;
        _expiresAt = time.GetUtcNow().AddSeconds(tokens.ExpiresIn - 30);
    }

    public void Clear()
    {
        var had = HasSession;
        _accessToken = null;
        _refreshToken = null;
        if (had) SessionEnded?.Invoke(this, EventArgs.Empty);
    }

    internal string? FreshAccessToken => _accessToken is not null && time.GetUtcNow() < _expiresAt ? _accessToken : null;

    /// <summary>Returns a valid access token, refreshing once when it has expired; null when the session is over.</summary>
    public async Task<string?> GetAccessTokenAsync(Func<string, string, Task<TokenResponse?>> refresh)
    {
        if (FreshAccessToken is { } token) return token;
        return await RefreshAsync(refresh, staleToken: _accessToken) ? _accessToken : null;
    }

    /// <summary>Refreshes unless another caller already replaced <paramref name="staleToken"/> meanwhile.</summary>
    public async Task<bool> RefreshAsync(Func<string, string, Task<TokenResponse?>> refresh, string? staleToken)
    {
        await _refreshLock.WaitAsync();
        try
        {
            if (_accessToken != staleToken && FreshAccessToken is not null) return true;
            if (_refreshToken is null || TenantCode is null) return false;
            var pair = await refresh(TenantCode, _refreshToken);
            if (pair is null)
            {
                Clear();
                return false;
            }
            Save(TenantCode, pair);
            return true;
        }
        finally
        {
            _refreshLock.Release();
        }
    }
}
