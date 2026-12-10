using Taallam.Desktop.Core.Api;
using Taallam.Desktop.Core.Auth;

namespace Taallam.Desktop.Core.Tests;

public sealed class TokenStoreTests
{
    private sealed class ManualTime(DateTimeOffset now) : TimeProvider
    {
        public DateTimeOffset Now { get; set; } = now;
        public override DateTimeOffset GetUtcNow() => Now;
    }

    private static TokenResponse Pair(int n) => new($"a{n}", $"r{n}", 600, "Bearer", null, false);

    [Fact]
    public async Task Fresh_token_is_returned_without_refresh()
    {
        var store = new TokenStore(new ManualTime(DateTimeOffset.UnixEpoch));
        store.Save("demo", Pair(1));
        var calls = 0;
        Assert.Equal("a1", await store.GetAccessTokenAsync((_, _) => { calls++; return Task.FromResult<TokenResponse?>(Pair(2)); }));
        Assert.Equal(0, calls);
    }

    [Fact]
    public async Task Expired_token_is_refreshed_once_for_concurrent_callers()
    {
        var time = new ManualTime(DateTimeOffset.UnixEpoch);
        var store = new TokenStore(time);
        store.Save("demo", Pair(1));
        time.Now = time.Now.AddMinutes(11);
        var calls = 0;
        async Task<TokenResponse?> Refresh(string tenant, string rt)
        {
            Interlocked.Increment(ref calls);
            Assert.Equal(("demo", "r1"), (tenant, rt));
            await Task.Delay(20);
            return Pair(2);
        }
        var results = await Task.WhenAll(Enumerable.Range(0, 5).Select(_ => store.GetAccessTokenAsync(Refresh)));
        Assert.All(results, t => Assert.Equal("a2", t));
        Assert.Equal(1, calls);
    }

    [Fact]
    public async Task Rejected_refresh_ends_the_session()
    {
        var time = new ManualTime(DateTimeOffset.UnixEpoch);
        var store = new TokenStore(time);
        var ended = false;
        store.SessionEnded += (_, _) => ended = true;
        store.Save("demo", Pair(1));
        time.Now = time.Now.AddHours(1);
        Assert.Null(await store.GetAccessTokenAsync((_, _) => Task.FromResult<TokenResponse?>(null)));
        Assert.False(store.HasSession);
        Assert.True(ended);
    }
}
