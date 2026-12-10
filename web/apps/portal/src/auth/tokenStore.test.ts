import { describe, expect, it, vi } from "vitest";
import { TokenStore, type TokenResponse } from "./tokenStore";

const pair = (n: number): TokenResponse => ({ accessToken: `a${n}`, refreshToken: `r${n}`, expiresIn: 600, tokenType: "Bearer" });

describe("TokenStore", () => {
  it("returns the in-memory token while it is fresh", async () => {
    const refresh = vi.fn();
    const store = new TokenStore(refresh, () => 0);
    store.save("demo", pair(1));
    expect(await store.getAccessToken()).toBe("a1");
    expect(refresh).not.toHaveBeenCalled();
  });

  it("refreshes an expired token with the stored refresh token", async () => {
    let now = 0;
    const refresh = vi.fn().mockResolvedValue(pair(2));
    const store = new TokenStore(refresh, () => now);
    store.save("demo", pair(1));
    now = 10 * 60 * 1000;
    expect(await store.getAccessToken()).toBe("a2");
    expect(refresh).toHaveBeenCalledWith("demo", "r1");
    expect(sessionStorage.getItem("taallam.refresh")).toBe("r2");
  });

  it("shares one refresh between concurrent callers", async () => {
    const refresh = vi.fn().mockResolvedValue(pair(2));
    const store = new TokenStore(refresh, () => 0);
    store.save("demo", pair(1));
    await Promise.all([store.refresh(), store.refresh(), store.refresh()]);
    expect(refresh).toHaveBeenCalledTimes(1);
  });

  it("ends the session when refresh is rejected", async () => {
    const refresh = vi.fn().mockResolvedValue(null);
    const listener = vi.fn();
    const store = new TokenStore(refresh, () => 0);
    store.subscribe(listener);
    sessionStorage.setItem("taallam.refresh", "stale");
    localStorage.setItem("taallam.tenant", "demo");
    expect(await store.getAccessToken()).toBeNull();
    expect(store.hasSession).toBe(false);
    expect(listener).toHaveBeenCalled();
  });
});
