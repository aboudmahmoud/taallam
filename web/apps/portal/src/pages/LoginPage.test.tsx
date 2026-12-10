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

describe("login flow", () => {
  beforeEach(async () => {
    await i18n.changeLanguage("ar");
  });

  it("renders right-to-left in Arabic by default", () => {
    render(<App queryClient={new QueryClient()} />);
    expect(document.documentElement.dir).toBe("rtl");
    expect(screen.getByLabelText("رمز المؤسسة")).toBeTruthy();
  });

  it("signs in with a phone OTP and shows the home page", async () => {
    const calls: string[] = [];
    vi.stubGlobal("fetch", vi.fn(async (input: Request) => {
      const url = new URL(input.url);
      calls.push(`${input.method} ${url.pathname}`);
      if (url.pathname === "/api/v1/public/tenants/demo/branding") return json(branding);
      if (url.pathname === "/api/v1/auth/otp/request") {
        expect(await input.json()).toMatchObject({ tenantCode: "demo", destination: "+201012345678" });
        return json({ challengeId: "c1", resendAfterSeconds: 60 }, 202);
      }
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

    await user.type(screen.getByLabelText("رمز المؤسسة"), "demo");
    await user.click(screen.getByRole("button", { name: "متابعة" }));
    expect(await screen.findByRole("heading", { name: "مدرسة النور" })).toBeTruthy();

    await user.type(screen.getByLabelText("رقم الهاتف المحمول"), "٠١٠١٢٣٤٥٦٧٨");
    await user.click(screen.getByRole("button", { name: "إرسال الرمز" }));
    await user.type(await screen.findByLabelText("رمز التحقق"), "123456");
    await user.click(screen.getByRole("button", { name: "تأكيد" }));

    expect(await screen.findByRole("heading", { name: "مرحبًا، سارة" })).toBeTruthy();
    expect(screen.getByText("مالك المؤسسة")).toBeTruthy();
    expect(calls).toContain("POST /api/v1/auth/token");
    vi.unstubAllGlobals();
  });

  it("shows a localized error for an invalid phone", async () => {
    vi.stubGlobal("fetch", vi.fn(async () => json(branding)));
    const user = userEvent.setup();
    render(<App queryClient={new QueryClient()} />);
    await user.type(screen.getByLabelText("رمز المؤسسة"), "demo");
    await user.click(screen.getByRole("button", { name: "متابعة" }));
    await user.type(await screen.findByLabelText("رقم الهاتف المحمول"), "123");
    await user.click(screen.getByRole("button", { name: "إرسال الرمز" }));
    expect((await screen.findByRole("alert")).textContent).toBe("رقم الهاتف غير صحيح");
    vi.unstubAllGlobals();
  });
});
