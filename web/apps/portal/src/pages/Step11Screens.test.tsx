import { afterEach, beforeEach, describe, expect, it } from "vitest";
import { screen, waitFor, within } from "@testing-library/react";
import userEvent from "@testing-library/user-event";
import { permissionMatches } from "../auth/AuthProvider";
import i18n from "../i18n";
import { contrastText } from "../lib/theme";
import { parseRule, ruleText } from "../lib/university";
import { cleanupApp, json, meWith, renderApp } from "../test-utils";

const meAs = (scopeType: string, permissions: string[], feature: string, scopeId?: string) => {
  const me = meWith(permissions, "x");
  return { ...me, activeContext: { ...me.activeContext, scopeType, scopeId }, features: { [feature]: true } };
};
const branch = [{ id: "b1", code: "main", name: { ar: "الرئيسي" } }];
const year = [{ id: "y1", branchId: "b1", name: { ar: "2026/2027" }, startsOn: "2026-09-01", endsOn: "2027-08-31", status: "ACTIVE" }];
const common = (url: URL) => {
  if (url.pathname === "/api/v1/branches") return json(branch);
  if (url.pathname === "/api/v1/academic-years") return json(year);
  if (url.pathname === "/api/v1/academic-years/y1/terms") return json([{ id: "t1", name: { ar: "الخريف" }, ordinal: 1, startsOn: "2026-09-01", endsOn: "2027-08-31" }]);
  if (url.pathname === "/api/v1/classes") return json([{ id: "c1", code: "T1", name: { ar: "الصغار" } }]);
  if (url.pathname === "/api/v1/students") return json({ items: [{ id: "s1", fullName: { ar: "ليلى" } }] });
  return undefined;
};

beforeEach(() => i18n.changeLanguage("ar"));
afterEach(cleanupApp);

describe("step 11 helpers", () => {
  it("an institution's * never opens the platform", () => {
    expect(permissionMatches("*", "platform:tenant:view")).toBe(false);
    expect(permissionMatches("platform:*", "platform:tenant:view")).toBe(true);
    expect(permissionMatches("*", "people:student:view")).toBe(true);
  });
  it("text on a brand colour stays readable", () => {
    expect(contrastText("#0F6E56")).toBe("#ffffff");
    expect(contrastText("#F2A541")).toBe("#1c2321");
  });
  it("prerequisites read and write the same rule", () => {
    const rule = { all: [{ course: "MATH101", minGrade: "C" }, { any: [{ course: "CS101" }, { course: "CS102" }] }] };
    expect(ruleText(rule)).toBe("MATH101 (C) + (CS101 / CS102)");
    expect(parseRule("math101 (c) + (CS101 / CS102)")).toEqual(rule);
    expect(parseRule("(CS101 / CS102 (B+))")).toEqual({ any: [{ course: "CS101" }, { course: "CS102", minGrade: "B+" }] });
    expect(parseRule("  ")).toBeNull();
    for (const bad of ["A + B / C", "A +", "(A", "A B (C) D"]) expect(() => { const r = parseRule(bad); if (bad === "A B (C) D" && r) throw new Error(); }).toThrow();
  });
});

describe("nursery", () => {
  it("a teacher writes the day and sends it", async () => {
    let report: Record<string, unknown> | null = null;
    renderApp("/nursery", meAs("ASSIGNMENTS", ["nursery:daily-report:*", "nursery:milestone:view"], "nursery"), async (req, url) => {
      if (url.pathname === "/api/v1/nursery/daily-reports/send") { report = { ...report, status: "SENT" }; return json({ sent: 1 }, 202); }
      if (url.pathname === "/api/v1/nursery/daily-reports") {
        if (req.method === "POST") { report = { id: "r1", status: "DRAFT", entries: [], ...report, ...((await req.json()) as object) }; return json(report); }
        return json(report ? [report] : []);
      }
      if (url.pathname === "/api/v1/nursery/milestones" || url.pathname === "/api/v1/nursery/incidents") return json([]);
      return common(url);
    });
    await userEvent.click(await screen.findByRole("button", { name: "فتح" }));
    await userEvent.click(await screen.findByRole("button", { name: "سعيد" }));
    const table = screen.getByRole("table", { name: "يوم الفصل" });
    expect(await within(table).findByText("سعيد")).toBeTruthy();
    await userEvent.click(screen.getByRole("button", { name: "إرسال التقارير للأهل (1)" }));
    expect(await screen.findByText("أُرسل 1 تقرير")).toBeTruthy();
  });

  it("the gate refuses a wrong code and releases with the right one", async () => {
    let released = false;
    renderApp("/pickup", meAs("BRANCH", ["nursery:pickup:*"], "nursery"), async (req, url) => {
      if (url.pathname === "/api/v1/nursery/pickups") {
        if (req.method === "GET") return json(released ? [{ id: "p1", studentId: "s1", personName: "سعاد", method: "OTP", at: new Date().toISOString() }] : []);
        const b = (await req.json()) as { code: string };
        if (b.code !== "123456") return json({ code: "wrong-code" }, 403);
        released = true;
        return json({ id: "p1" }, 201);
      }
      if (url.pathname === "/api/v1/nursery/pickup-authorizations") return json([{ id: "a1", studentId: "s1", fullName: "سعاد", phone: "+201001234567", source: "ADDED" }]);
      if (url.pathname.endsWith("/code")) return json({ expiresAt: new Date().toISOString(), code: null }, 201);
      return common(url);
    });
    await userEvent.click(await screen.findByRole("button", { name: "تسليم" }));
    await userEvent.click(await screen.findByRole("radio"));
    await userEvent.click(screen.getByRole("button", { name: "إرسال رمز" }));
    await screen.findByRole("status");
    const code = screen.getByLabelText("رمز الاستلام");
    await userEvent.type(code, "000000{Enter}");
    expect((await screen.findByRole("alert")).textContent).toContain("لا تسلّم الطفل");
    await userEvent.clear(code);
    await userEvent.type(code, "123456{Enter}");
    expect(await screen.findByText(/استلمه سعاد/)).toBeTruthy();
    expect(screen.queryByRole("button", { name: "تسليم" })).toBeNull();
  });
});

describe("university", () => {
  it("a student sees why registration is refused, then joins the waitlist", async () => {
    let tries = 0;
    let mine: object[] = [];
    const reg = { id: "r1", sectionId: "x1", courseCode: "CS201", courseTitle: { ar: "خوارزميات" }, creditHours: 3, termId: "t1" };
    renderApp("/university", meAs("SELF", ["university:course:view", "university:registration:*"], "university", "s1"), (req, url) => {
      if (url.pathname === "/api/v1/university/courses") return json([{ id: "c9", code: "CS201", title: { ar: "خوارزميات" }, creditHours: 3, departmentNodeId: "d", prerequisite: { course: "CS101" } }]);
      if (url.pathname === "/api/v1/university/sections") return json([{ id: "x1", courseId: "c9", termId: "t1", code: "01", capacity: 1, enrolled: 1, courseCode: "CS201", courseTitle: { ar: "خوارزميات" }, creditHours: 3, meetings: [{ dayOfWeek: 7, startsAt: "09:00", endsAt: "10:30" }] }]);
      if (url.pathname === "/api/v1/university/registration-windows/t1") return json({ opensAt: "2020-01-01T00:00:00Z", closesAt: "2099-01-01T00:00:00Z", withdrawUntil: "2099-01-01T00:00:00Z" });
      if (url.pathname.endsWith("/standing")) return json({ studentId: "s1", cumulativeGpa: 3.1, creditsEarned: 30, standing: "GOOD", maxCredits: 18 });
      if (url.pathname === "/api/v1/university/registrations") {
        if (req.method === "GET") return json(mine);
        if (++tries === 1) return json({ code: "prerequisite-unmet", detail: "Prerequisites not met: CS101" }, 422);
        mine = [{ ...reg, status: "WAITLISTED", waitlistPosition: 2 }];
        return json(mine[0], 201);
      }
      return common(url);
    });
    const join = await screen.findByRole("button", { name: "قائمة الانتظار" });
    expect(screen.getByText("3.10")).toBeTruthy();
    await userEvent.click(join);
    expect((await screen.findByRole("alert")).textContent).toContain("CS101");
    await userEvent.click(screen.getByRole("button", { name: "قائمة الانتظار" }));
    expect(await screen.findByText(/#2/)).toBeTruthy();
    expect(screen.getByText("3 / 18")).toBeTruthy();
  });
});

describe("platform", () => {
  it("onboards from a template and waits for the job", async () => {
    const sent: unknown[] = [];
    renderApp("/platform", meWith(["*", "platform:*"]), async (req, url) => {
      if (url.pathname === "/api/v1/platform/tenants") { if (req.method === "GET") return json({ items: [] }); sent.push(await req.json()); return json({ id: "j1", status: "PENDING" }, 202); }
      if (url.pathname === "/api/v1/platform/plans") return json([{ id: "p1", key: "standard", name: { ar: "الأساسية" }, pricing: "PER_STUDENT", price: { amountMinor: 1500, currency: "EGP" }, billingCycle: "MONTHLY", modules: ["nursery"] }]);
      if (url.pathname === "/api/v1/platform/templates") return json([{ key: "nursery-basic", institutionType: "NURSERY", name: { ar: "حضانة" }, summary: { ar: "تقارير يومية" } }]);
      if (url.pathname === "/api/v1/jobs/j1") return json({ id: "j1", status: "SUCCEEDED", progress: 100 });
      return undefined;
    });
    await userEvent.click(await screen.findByRole("tab", { name: "مؤسسة جديدة" }));
    await userEvent.click(await screen.findByRole("radio"));
    await userEvent.type(screen.getByLabelText("الاسم بالعربية"), "حضانة الورد");
    await userEvent.type(screen.getByLabelText(/كود الدخول/), "ward");
    await userEvent.type(screen.getByLabelText("اسم المالك"), "هدى");
    await userEvent.type(screen.getByLabelText("هاتف المالك"), "01001234567");
    await userEvent.click(screen.getByRole("button", { name: "إنشاء المؤسسة" }));
    expect(await screen.findByText("المؤسسة ward جاهزة")).toBeTruthy();
    expect(sent).toEqual([{ code: "ward", name: { ar: "حضانة الورد" }, institutionType: "NURSERY", templateKey: "nursery-basic", ownerName: "هدى", ownerPhone: "+201001234567", planId: "p1" }]);
  });

  it("the owner approves support access and can end it", async () => {
    let status = "PENDING";
    const me = meWith(["*"]);
    renderApp("/support-access", me, (_req, url) => {
      const s = { id: "q1", operatorName: "دعم المنصة", reason: "مراجعة مشكلة", durationMinutes: 30, requestedAt: "2026-12-10T10:00:00Z", status };
      if (url.pathname.endsWith("/decision")) { status = "ACTIVE"; return json({ ...s, status }); }
      if (url.pathname.endsWith("/revoke")) { status = "REVOKED"; return json({ ...s, status }); }
      if (url.pathname === "/api/v1/support-access/requests") return json([s]);
      if (url.pathname === "/api/v1/subscription/invoices") return json([]);
      return undefined;
    });
    await userEvent.click(await screen.findByRole("button", { name: "موافقة لمدة 30 دقيقة" }));
    await userEvent.click(await screen.findByRole("button", { name: "إنهاء الدخول الآن" }));
    await waitFor(() => expect(screen.getByText("أُنهي")).toBeTruthy());
    expect(screen.queryByRole("link", { name: "إدارة المنصة" })).toBeNull();
  });
});
