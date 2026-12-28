import { describe, expect, it, vi, beforeEach } from "vitest";
import { render, screen } from "@testing-library/react";
import userEvent from "@testing-library/user-event";
import { QueryClient } from "@tanstack/react-query";
import i18n from "../i18n";
import { App } from "../App";

function json(body: unknown, status = 200) {
  return new Response(JSON.stringify(body), { status, headers: { "Content-Type": "application/json" } });
}

const branding = { tenantCode: "demo", name: { ar: "مدرسة النور", en: "Al Nour School" }, primaryColor: "#0F6E56", secondaryColor: "#F2A541", defaultLocale: "ar", loginMethods: ["PHONE_OTP", "PASSWORD"] };
const me = {
  user: { id: "u1", displayName: "سارة", status: "ACTIVE", locale: "ar", mfaEnabled: false },
  tenant: { ...branding, institutionType: "SCHOOL", currency: "EGP", timeZone: "Africa/Cairo" },
  activeContext: { assignmentId: "a1", roleKey: "owner", roleName: { ar: "المالك" }, scopeType: "TENANT" },
  contexts: [{ assignmentId: "a1", roleKey: "owner", roleName: { ar: "المالك" }, scopeType: "TENANT" }],
  permissions: ["*"],
  features: {},
};

const account = (tenantCode: string, name: string, userId: string, roleKey: string, displayName: string) =>
  ({ tenantCode, tenantName: { ar: name }, userId, displayName, roleKey, roleName: { ar: roleKey } });

describe("login flow", () => {
  beforeEach(async () => {
    await i18n.changeLanguage("ar");
  });

  it("renders right-to-left in Arabic by default", async () => {
    vi.stubGlobal("fetch", vi.fn(async () => json({ mode: "PRODUCTION", accounts: [] })));
    render(<App queryClient={new QueryClient()} />);
    expect(document.documentElement.dir).toBe("rtl");
    expect(await screen.findByLabelText("رقم الهاتف المحمول")).toBeTruthy();
    expect(screen.queryByText(/رمز المؤسسة/)).toBeNull();
    vi.unstubAllGlobals();
  });

  it("signs in with a phone OTP and shows the home page", async () => {
    const calls: string[] = [];
    const bodies: unknown[] = [];
    vi.stubGlobal("fetch", vi.fn(async (input: Request) => {
      const url = new URL(input.url);
      calls.push(`${input.method} ${url.pathname}`);
      if (url.pathname === "/api/v1/public/sign-in-mode") return json({ mode: "PRODUCTION", accounts: [] });
      if (url.pathname === "/api/v1/auth/phone/request") {
        expect(await input.json()).toMatchObject({ phone: "+201012345678" });
        return json({ challengeId: "c1", resendAfterSeconds: 60 }, 202);
      }
      if (url.pathname === "/api/v1/auth/phone/accounts") return json({ accounts: [account("demo", "مدرسة النور", "u1", "owner", "سارة"), account("demo-center", "مركز التفوق", "u2", "teacher", "سارة")] });
      if (url.pathname === "/api/v1/auth/token") bodies.push(await input.json());
      if (url.pathname === "/api/v1/auth/token") return json({ accessToken: "at", refreshToken: "rt", expiresIn: 600, tokenType: "Bearer" });
      if (url.pathname === "/api/v1/auth/me") {
        expect(input.headers.get("Authorization")).toBe("Bearer at");
        return json(me);
      }
      if (url.pathname === "/api/v1/auth/sessions") return json([]);
      return json({ status: 404 }, 404);
    }));
    const user = userEvent.setup();
    render(<App queryClient={new QueryClient()} />);

    await user.type(await screen.findByLabelText("رقم الهاتف المحمول"), "٠١٠١٢٣٤٥٦٧٨");
    await user.click(screen.getByRole("button", { name: "متابعة" }));
    await user.type(await screen.findByLabelText("رمز التحقق"), "123456");
    await user.click(screen.getByRole("button", { name: "تأكيد" }));
    // The number is registered in two places: the person chooses.
    await user.click(await screen.findByRole("button", { name: /مدرسة النور/ }));

    expect(await screen.findByRole("heading", { name: "مرحبًا، سارة" })).toBeTruthy();
    expect(screen.getByText("مالك المؤسسة")).toBeTruthy();
    expect(calls).toContain("POST /api/v1/auth/token");
    expect(bodies).toEqual([expect.objectContaining({ grantType: "phone", tenantCode: "demo", userId: "u1", challengeId: "c1", code: "123456" })]);
    vi.unstubAllGlobals();
  });

  it("shows a localized error for an invalid phone", async () => {
    vi.stubGlobal("fetch", vi.fn(async () => json({ mode: "PRODUCTION", accounts: [] })));
    const user = userEvent.setup();
    render(<App queryClient={new QueryClient()} />);
    await user.type(await screen.findByLabelText("رقم الهاتف المحمول"), "123");
    await user.click(screen.getByRole("button", { name: "متابعة" }));
    expect((await screen.findByRole("alert")).textContent).toBe("رقم الهاتف غير صحيح");
    vi.unstubAllGlobals();
  });

  it("signs in with one tap and nothing to type in the stage mode", async () => {
    const bodies: unknown[] = [];
    vi.stubGlobal("fetch", vi.fn(async (input: Request) => {
      const { pathname } = new URL(input.url);
      if (pathname === "/api/v1/public/sign-in-mode") {
        return json({ mode: "STAGE", accounts: [
          account("demo", "مدرسة النور", "o1", "owner", "سارة"), account("demo", "مدرسة النور", "s1", "student", "ليلى"), account("demo", "مدرسة النور", "s2", "student", "عمر"),
          account("demo-nursery", "حضانة البراعم", "o2", "owner", "منى"),
        ] });
      }
      if (pathname === "/api/v1/auth/token") {
        bodies.push(await input.json());
        return json({ accessToken: "at", refreshToken: "rt", expiresIn: 600, tokenType: "Bearer" });
      }
      return pathname === "/api/v1/auth/me" ? json(me) : json({ status: 404 }, 404);
    }));
    const user = userEvent.setup();
    render(<App queryClient={new QueryClient()} />);
    const enter = await screen.findByRole("button", { name: "دخول" });
    expect(screen.queryByRole("textbox")).toBeNull();
    // One student stands for all of them.
    expect(screen.getAllByRole("button", { name: /طالب/ })).toHaveLength(1);
    await user.click(screen.getByRole("button", { name: "حضانة البراعم" }));
    await user.click(enter);
    expect(await screen.findByRole("heading", { name: "مرحبًا، سارة" })).toBeTruthy();
    expect(bodies).toEqual([expect.objectContaining({ grantType: "quick", tenantCode: "demo-nursery", userId: "o2" })]);
    vi.unstubAllGlobals();
  });

  it("signs in with a phone and a password, and learns the institution from the answer", async () => {
    const bodies: Record<string, unknown>[] = [];
    vi.stubGlobal("fetch", vi.fn(async (input: Request) => {
      const { pathname } = new URL(input.url);
      if (pathname === "/api/v1/public/sign-in-mode") return json({ mode: "PRODUCTION", accounts: [] });
      if (pathname === "/api/v1/auth/token") {
        bodies.push(await input.json());
        return json({ accessToken: "at", refreshToken: "rt", expiresIn: 600, tokenType: "Bearer", tenantCode: "demo" });
      }
      return pathname === "/api/v1/auth/me" ? json(me) : json({ status: 404 }, 404);
    }));
    const user = userEvent.setup();
    render(<App queryClient={new QueryClient()} />);
    await user.click(await screen.findByRole("button", { name: "الدخول بكلمة المرور" }));
    await user.type(screen.getByLabelText("رقم الهاتف المحمول"), "01012345678");
    await user.type(screen.getByLabelText("كلمة المرور"), "secret-123");
    await user.click(screen.getByRole("button", { name: "دخول" }));
    expect(await screen.findByRole("heading", { name: "مرحبًا، سارة" })).toBeTruthy();
    expect(bodies[0]).toMatchObject({ grantType: "password", login: "+201012345678" });
    expect(bodies[0]).not.toHaveProperty("tenantCode");
    vi.unstubAllGlobals();
  });

  it("says that the server is off, and tries again", async () => {
    let on = false;
    vi.stubGlobal("fetch", vi.fn(async () => (on ? json({ mode: "PRODUCTION", accounts: [] }) : new Response("", { status: 502 }))));
    const user = userEvent.setup();
    render(<App queryClient={new QueryClient()} />);
    expect(await screen.findByRole("heading", { name: "الخادم غير متاح الآن" })).toBeTruthy();
    on = true;
    await user.click(screen.getByRole("button", { name: "حاول مرة أخرى" }));
    expect(await screen.findByLabelText("رقم الهاتف المحمول")).toBeTruthy();
    vi.unstubAllGlobals();
  });

  it("fills in the code that a beta server gives back", async () => {
    vi.stubGlobal("fetch", vi.fn(async (input: Request) => {
      const { pathname } = new URL(input.url);
      if (pathname === "/api/v1/public/sign-in-mode") return json({ mode: "BETA", accounts: [] });
      if (pathname === "/api/v1/auth/phone/request") return json({ challengeId: "c1", resendAfterSeconds: 0, code: "482913" }, 202);
      return json(branding);
    }));
    const user = userEvent.setup();
    render(<App queryClient={new QueryClient()} />);
    await user.type(await screen.findByLabelText("رقم الهاتف المحمول"), "01012345678");
    await user.click(screen.getByRole("button", { name: "متابعة" }));
    expect(((await screen.findByLabelText("رمز التحقق")) as HTMLInputElement).value).toBe("482913");
    expect(screen.getByText("نسخة تجريبية: الدخول بلا حماية")).toBeTruthy();
    vi.unstubAllGlobals();
  });
});
