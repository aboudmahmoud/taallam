import type { components } from "../api/schema";

export type TokenResponse = components["schemas"]["TokenResponse"];

const TENANT_KEY = "taallam.tenant";
const REFRESH_KEY = "taallam.refresh";

type Listener = () => void;

/**
 * Holds the session tokens. The access token lives only in memory; the refresh token is kept in sessionStorage so a
 * reload of the tab keeps the user signed in while closing the tab ends the session (ADR-0013).
 */
export class TokenStore {
  private accessToken: string | null = null;
  private expiresAt = 0;
  private listeners = new Set<Listener>();
  private refreshing: Promise<boolean> | null = null;

  constructor(
    private readonly refreshCall: (tenantCode: string, refreshToken: string) => Promise<TokenResponse | null>,
    private readonly now: () => number = () => Date.now(),
  ) {}

  get tenantCode(): string | null {
    return localStorage.getItem(TENANT_KEY);
  }

  get hasSession(): boolean {
    return this.accessToken !== null || sessionStorage.getItem(REFRESH_KEY) !== null;
  }

  subscribe(listener: Listener): () => void {
    this.listeners.add(listener);
    return () => this.listeners.delete(listener);
  }

  save(tenantCode: string, tokens: TokenResponse): void {
    this.accessToken = tokens.accessToken;
    // Renew 30 s early so requests never race the expiry.
    this.expiresAt = this.now() + (tokens.expiresIn - 30) * 1000;
    localStorage.setItem(TENANT_KEY, tenantCode);
    sessionStorage.setItem(REFRESH_KEY, tokens.refreshToken);
    this.emit();
  }

  clear(): void {
    this.accessToken = null;
    this.expiresAt = 0;
    sessionStorage.removeItem(REFRESH_KEY);
    this.emit();
  }

  /** Returns a valid access token, refreshing it once if needed; null when the session has ended. */
  async getAccessToken(): Promise<string | null> {
    if (this.accessToken && this.now() < this.expiresAt) return this.accessToken;
    return (await this.refresh()) ? this.accessToken : null;
  }

  /** Refreshes the token pair. Concurrent callers share one request because refresh tokens are single-use. */
  refresh(): Promise<boolean> {
    if (!this.refreshing) {
      this.refreshing = this.doRefresh().finally(() => {
        this.refreshing = null;
      });
    }
    return this.refreshing;
  }

  private async doRefresh(): Promise<boolean> {
    const refreshToken = sessionStorage.getItem(REFRESH_KEY);
    const tenant = this.tenantCode;
    if (!refreshToken || !tenant) {
      this.clear();
      return false;
    }
    const tokens = await this.refreshCall(tenant, refreshToken).catch(() => null);
    if (!tokens) {
      this.clear();
      return false;
    }
    this.save(tenant, tokens);
    return true;
  }

  private emit(): void {
    this.listeners.forEach((l) => l());
  }
}
