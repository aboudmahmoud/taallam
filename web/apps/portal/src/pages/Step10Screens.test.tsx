import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { render, screen, waitFor, within } from "@testing-library/react";
import userEvent from "@testing-library/user-event";
import { App } from "../App";
import i18n from "../i18n";
import { ageOn, cancellable, holdMinutesLeft, weekly } from "../lib/tutoring";
import { cleanupApp, json, meWith, renderApp } from "../test-utils";

const soon = new Date(Date.now() + 48 * 3600_000).toISOString();
const end = new Date(Date.now() + 50 * 3600_000).toISOString();
const offering = {
  id: "o1", branchId: "b1", subjectId: "math", teacherId: "t1", teacherName: "أ. منى", title: { ar: "رياضيات ثالثة" }, pricing: "PER_SESSION",
  price: { amountMinor: 15000, currency: "EGP" }, capacity: 10, status: "ACTIVE", openToExternal: true,
  cancellationPolicy: { fullRefundHoursBefore: 24, partialRefundHoursBefore: 6, partialRefundPct: 50 },
  upcomingSessions: [{ id: "s1", startsAt: soon, endsAt: end, seatsLeft: 2, waitlistCount: 0 }, { id: "s2", startsAt: end, endsAt: end, seatsLeft: 0, waitlistCount: 3 }],
};
const booking = { id: "k1", sessionId: "s1", status: "CONFIRMED", learnerName: "يوسف", offeringTitle: offering.title, sessionStartsAt: soon, price: offering.price, paid: true, invoiceId: "i1" };
const meAs = (scopeType: string, permissions: string[]) => {
  const me = meWith(permissions, "x");
  return { ...me, activeContext: { ...me.activeContext, scopeType }, features: { tutoring: true } };
};

describe("tutoring helpers", () => {
  it("counts age by birthday, hold minutes and weekly sessions", () => {
    expect(ageOn("2008-12-11", "2026-12-10")).toBe(17);
    expect(ageOn("2008-12-10", "2026-12-10")).toBe(18);
    expect(holdMinutesLeft({ holdExpiresAt: "2026-01-01T10:10:00Z" }, Date.parse("2026-01-01T10:00:30Z"))).toBe(10);
    expect(holdMinutesLeft({ holdExpiresAt: "2026-01-01T10:10:00Z" }, Date.parse("2026-01-01T11:00:00Z"))).toBe(0);
    expect(cancellable({ status: "CONFIRMED", sessionStartsAt: soon }, Date.now())).toBe(true);
    expect(cancellable({ status: "ATTENDED", sessionStartsAt: soon }, Date.now())).toBe(false);
    const w = weekly("2026-04-20T17:00", 90, 3);
    expect(w).toHaveLength(3);
    // Egypt moves its clocks on 24 April 2026: lessons stay at 17:00 at the school.
    expect(w.map((s) => s.startsAt)).toEqual(["2026-04-20T15:00:00.000Z", "2026-04-27T14:00:00.000Z", "2026-05-04T14:00:00.000Z"]);
    expect(Date.parse(w[0].endsAt) - Date.parse(w[0].startsAt)).toBe(90 * 60_000);
  });
});

describe("step 10 screens", () => {
  beforeEach(async () => {
    await i18n.changeLanguage("ar");
  });
  afterEach(() => {
    cleanupApp();
    window.history.pushState({}, "", "/");
  });

  it("a visitor sees the catalog without an account and signs up as a minor with a guardian's phone", async () => {
    const bodies: Record<string, unknown>[] = [];
    vi.stubGlobal("fetch", vi.fn(async (req: Request) => {
      const path = new URL(req.url).pathname;
      if (path === "/api/v1/public/tenants/demo/branding") return json({ tenantCode: "demo", name: { ar: "مركز النور" } });
      if (path === "/api/v1/public/tutoring/catalog") return req.headers.get("X-Tenant-Code") === "demo" ? json([offering]) : json({ code: "x" }, 400);
      if (path === "/api/v1/auth/otp/request") { bodies.push(await req.json()); return json({ challengeId: "ch1", resendAfterSeconds: 60 }); }
      if (path === "/api/v1/public/learners/register") { bodies.push(await req.json()); return json({ status: 409, code: "already-registered" }, 409); }
      return json({ code: "not-found" }, 404);
    }));
    window.history.pushState({}, "", "/catalog?tenant=demo");
    render(<App />);
    expect(await screen.findByRole("heading", { name: "رياضيات ثالثة" })).toBeTruthy();
    expect(screen.getByText("مكتملة")).toBeTruthy();
    await userEvent.click(screen.getByRole("button", { name: "أنشئ حسابًا واحجز" }));
    await userEvent.type(screen.getByLabelText("الاسم الكامل"), "يوسف علي");
    await userEvent.type(screen.getByLabelText("رقم الهاتف المحمول"), "01012345678");
    expect(screen.queryByLabelText("هاتف ولي الأمر")).toBeNull();
    await userEvent.type(screen.getByLabelText("تاريخ الميلاد"), `${new Date().getFullYear() - 12}-01-01`);
    // The guardian must be someone else.
    await userEvent.type(screen.getByLabelText("هاتف ولي الأمر"), "01012345678");
    await userEvent.click(screen.getByRole("button", { name: "إرسال الرمز" }));
    expect((await screen.findByRole("alert")).textContent).toContain("يختلف عن رقمك");
    expect(bodies).toHaveLength(0);
    await userEvent.clear(screen.getByLabelText("هاتف ولي الأمر"));
    await userEvent.type(screen.getByLabelText("هاتف ولي الأمر"), "01112345678");
    await userEvent.click(screen.getByRole("button", { name: "إرسال الرمز" }));
    await userEvent.type(await screen.findByLabelText(i18n.t("login.code")), "123456");
    await userEvent.click(screen.getByRole("button", { name: "إنشاء الحساب" }));
    expect((await screen.findByRole("alert")).textContent).toContain("مسجّل بالفعل");
    expect(bodies[0]).toMatchObject({ purpose: "SIGNUP", destination: "+201012345678" });
    expect(bodies[1]).toMatchObject({ tenantCode: "demo", challengeId: "ch1", code: "123456", guardianPhone: "+201112345678" });
  });

  it("a minor confirms the guardian's consent, and a retried booking keeps its idempotency key", async () => {
    let consent = "PENDING";
    const keys: (string | null)[] = [];
    let booked = false;
    const profile = () => json({ id: "p1", fullName: "يوسف", phone: "+20", birthDate: "2014-01-01", minor: true, guardianConsent: consent, guardianPhone: "+2011*****78" });
    renderApp("/tutoring", meAs("SELF", ["tutoring:offering:view", "tutoring:booking:*"]), (req, url) => {
      if (url.pathname === "/api/v1/tutoring/learners/me") return profile();
      if (url.pathname === "/api/v1/tutoring/learners/me/guardian-consent") { consent = "GIVEN"; return profile(); }
      if (url.pathname === "/api/v1/tutoring/offerings") return json([offering]);
      if (url.pathname === "/api/v1/tutoring/bookings" && req.method === "POST") {
        keys.push(req.headers.get("Idempotency-Key"));
        if (keys.length === 1) return json({ code: "unknown" }, 503);
        booked = true;
        return json(booking, 201);
      }
      if (url.pathname === "/api/v1/tutoring/bookings") return json(booked ? [{ ...booking, checkInQr: "TQ1.abc.def" }] : []);
      return undefined;
    });
    await userEvent.type(await screen.findByLabelText("رمز الموافقة"), "654321");
    await userEvent.click(screen.getByRole("button", { name: "تأكيد الموافقة" }));
    await waitFor(() => expect(screen.queryByLabelText("رمز الموافقة")).toBeNull());
    expect(screen.getByRole("button", { name: "انضم لقائمة الانتظار" })).toBeTruthy();
    await userEvent.click(screen.getByRole("button", { name: "احجز" }));
    await screen.findByRole("alert");
    await userEvent.click(screen.getByRole("button", { name: "احجز" }));
    expect(await screen.findByRole("img", { name: "رمز الحضور" })).toBeTruthy();
    expect(keys).toHaveLength(2);
    expect(keys[0]).toBeTruthy();
    expect(keys[1]).toBe(keys[0]);
  });

  it("a cancelled booking asks first, then shows the refund", async () => {
    let state: object = booking;
    const { calls } = renderApp("/tutoring", meAs("CHILDREN", ["tutoring:offering:view", "tutoring:booking:*"]), (_req, url) => {
      if (url.pathname === "/api/v1/students") return json({ items: [{ id: "c1", fullName: { ar: "يوسف" } }] });
      if (url.pathname === "/api/v1/tutoring/offerings") return json([]);
      if (url.pathname === "/api/v1/tutoring/bookings/k1/cancel") { state = { ...booking, status: "CANCELLED", cancelReason: "LEARNER", refund: { amountMinor: 7500, currency: "EGP" } }; return json(state); }
      if (url.pathname === "/api/v1/tutoring/bookings") return json([state]);
      return undefined;
    });
    await userEvent.click(await screen.findByRole("tab", { name: "حجوزاتي" }));
    await userEvent.click(await screen.findByRole("button", { name: "إلغاء الحجز" }));
    expect(calls.some((c) => c.startsWith("POST"))).toBe(false);
    await userEvent.click(screen.getByRole("button", { name: "نعم، ألغِ" }));
    expect(await screen.findByText(/المبلغ المسترد/)).toBeTruthy();
  });

  it("the desk is told to collect the money before an unpaid learner enters", async () => {
    renderApp("/tutoring", meAs("BRANCH", ["tutoring:offering:view", "tutoring:booking:view", "tutoring:booking:check-in"]), async (req, url) => {
      if (url.pathname === "/api/v1/tutoring/offerings") return json([offering]);
      if (url.pathname === "/api/v1/tutoring/check-ins") {
        const b = (await req.json()) as { qrPayload: string };
        return b.qrPayload === "TQ1.unpaid" ? json({ code: "payment-due" }, 422) : json({ ...booking, status: "ATTENDED" });
      }
      if (url.pathname === "/api/v1/tutoring/bookings") return json([{ ...booking, status: "ATTENDED" }]);
      return undefined;
    });
    await userEvent.click(await screen.findByRole("tab", { name: "تسجيل الحضور" }));
    const scan = screen.getByLabelText("امسح رمز الحضور");
    await userEvent.type(scan, "TQ1.unpaid{Enter}");
    expect(await screen.findByText(/وجّه المتعلم إلى الخزينة/)).toBeTruthy();
    await userEvent.clear(scan);
    await userEvent.type(scan, "TQ1.ok{Enter}");
    expect(await screen.findByText("تم تسجيل حضور يوسف")).toBeTruthy();
    const roster = await screen.findByRole("table", { name: "قائمة الحاجزين" });
    expect(within(roster).getByText("حضر")).toBeTruthy();
  });

  it("settlements wait for the job, then can be approved", async () => {
    let done = false;
    const sent: unknown[] = [];
    const money = (n: number) => ({ amountMinor: n, currency: "EGP" });
    const s = { id: "z1", teacherId: "t1", teacherName: "أ. منى", period: "2026-12", gross: money(30000), share: money(15000), status: "DRAFT", lines: [{ sessionId: "s1", startsAt: soon, attendees: 2, revenue: money(30000), share: money(15000) }] };
    renderApp("/tutoring", meAs("TENANT", ["tutoring:*"]), async (req, url) => {
      if (url.pathname === "/api/v1/tutoring/offerings") return json([]);
      if (url.pathname === "/api/v1/tutoring/settlements") {
        if (req.method === "POST") { done = true; return json({ id: "j1", status: "PENDING" }, 202); }
        return json(done ? [s] : []);
      }
      if (url.pathname === "/api/v1/jobs/j1") return json({ id: "j1", status: "SUCCEEDED" });
      if (url.pathname === "/api/v1/tutoring/settlements/z1/status") { sent.push(await req.json()); return json({ ...s, status: "APPROVED" }); }
      return undefined;
    });
    await userEvent.click(await screen.findByRole("tab", { name: "مستحقات المعلمين" }));
    await userEvent.click(await screen.findByRole("button", { name: "احسب المستحقات" }));
    await userEvent.click(await screen.findByRole("button", { name: "اعتماد" }));
    await waitFor(() => expect(sent).toEqual([{ status: "APPROVED" }]));
  });
});
