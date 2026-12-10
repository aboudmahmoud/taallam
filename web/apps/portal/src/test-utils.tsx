import { render } from "@testing-library/react";
import { QueryClient, QueryClientProvider } from "@tanstack/react-query";
import { MemoryRouter } from "react-router";
import { vi } from "vitest";
import { tokens } from "./api/client";
import { AuthProvider } from "./auth/AuthProvider";
import { AppRoutes } from "./App";

export function json(body: unknown, status = 200, headers: Record<string, string> = {}) {
  return new Response(JSON.stringify(body), { status, headers: { "Content-Type": "application/json", ...headers } });
}

export function meWith(permissions: string[], roleKey = "owner") {
  const tenant = {
    tenantCode: "demo", name: { ar: "مدرسة النور", en: "Al Nour School" }, primaryColor: "#0F6E56", secondaryColor: "#F2A541", defaultLocale: "ar",
    loginMethods: ["PHONE_OTP"], institutionType: "SCHOOL", currency: "EGP", timeZone: "Africa/Cairo",
  };
  const ctx = { assignmentId: "a1", roleKey, roleName: { ar: roleKey }, scopeType: "TENANT" };
  return {
    user: { id: "u1", displayName: "سارة", status: "ACTIVE", locale: "ar", mfaEnabled: false },
    tenant, activeContext: ctx, contexts: [ctx], permissions, features: {},
  };
}

export type Handler = (req: Request, url: URL) => Response | undefined | Promise<Response | undefined>;

/**
 * Renders the signed-in app at [path] with a fake server: [handler] answers API calls,
 * /auth/me returns [me], and anything unhandled is a 404 that the test can see in [calls].
 */
export function renderApp(path: string, me: unknown, handler: Handler) {
  const calls: string[] = [];
  vi.stubGlobal(
    "fetch",
    vi.fn(async (input: Request) => {
      const url = new URL(input.url);
      calls.push(`${input.method} ${url.pathname}${url.search}`);
      if (url.pathname === "/api/v1/auth/me") return json(me);
      if (url.pathname === "/api/v1/auth/sessions") return json([]);
      return (await handler(input, url)) ?? json({ status: 404, code: "not-found" }, 404);
    }),
  );
  tokens.save("demo", { accessToken: "at", refreshToken: "rt", expiresIn: 600, tokenType: "Bearer" });
  const queryClient = new QueryClient({ defaultOptions: { queries: { retry: false } } });
  const result = render(
    <QueryClientProvider client={queryClient}>
      <AuthProvider>
        <MemoryRouter initialEntries={[path]}>
          <AppRoutes />
        </MemoryRouter>
      </AuthProvider>
    </QueryClientProvider>,
  );
  return { ...result, calls };
}

export function cleanupApp() {
  tokens.clear();
  vi.unstubAllGlobals();
}

/** A WebSocket stand-in for the chat connection: tests open it, read what the app sent and push frames to it. */
export class FakeSocket {
  static last: FakeSocket | null = null;
  readyState = 0;
  sent: string[] = [];
  onopen: (() => void) | null = null;
  onmessage: ((e: { data: string }) => void) | null = null;
  onclose: (() => void) | null = null;
  onerror: (() => void) | null = null;
  constructor(readonly url: string) {
    FakeSocket.last = this;
  }
  send(data: string) {
    this.sent.push(data);
  }
  close() {
    this.readyState = 3;
    this.onclose?.();
  }
  /** Opens and answers CONNECT with CONNECTED (as the server does after checking the token). */
  accept() {
    this.readyState = 1;
    this.onopen?.();
    this.push("CONNECTED\nversion:1.2\nheart-beat:0,0\n\n\u0000");
  }
  push(data: string) {
    this.onmessage?.({ data });
  }
  /** The subscription id the app used for a destination. */
  subscriptionFor(destination: string): string | undefined {
    for (const f of this.sent) {
      if (f.startsWith("SUBSCRIBE") && f.includes(`destination:${destination}`)) return /\nid:([^\n]+)/.exec(f)?.[1];
    }
    return undefined;
  }
  deliver(destination: string, body: unknown) {
    const sub = this.subscriptionFor(destination);
    this.push(`MESSAGE\ndestination:${destination}\nsubscription:${sub}\nmessage-id:1\ncontent-type:application/json\n\n${JSON.stringify(body)}\u0000`);
  }
}
