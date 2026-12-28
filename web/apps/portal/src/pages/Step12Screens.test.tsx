import { afterEach, beforeEach, describe, expect, it } from "vitest";
import { screen, waitFor, within } from "@testing-library/react";
import userEvent from "@testing-library/user-event";
import i18n from "../i18n";
import { basketTotal, changeLine, placeholders, type Product } from "../lib/addons";
import { cleanupApp, json, meWith, renderApp } from "../test-utils";

const meAs = (scopeType: string, permissions: string[], features: string[], scopeId?: string) => {
  const me = meWith(permissions, "x");
  return { ...me, activeContext: { ...me.activeContext, scopeType, scopeId }, features: Object.fromEntries(features.map((f) => [f, true])) };
};
const egp = (amountMinor: number) => ({ amountMinor, currency: "EGP" });
const juice = { id: "p1", sku: "JUICE", barcode: "622", name: { ar: "عصير" }, category: "FOOD", price: egp(1000), stock: 9 };
const bar = { id: "p2", sku: "BAR", name: { ar: "لوح فول سوداني" }, category: "FOOD", price: egp(1500), stock: 9, allergens: ["فول سوداني"] };
const common = (url: URL) => {
  if (url.pathname === "/api/v1/branches") return json([{ id: "b1", code: "main", name: { ar: "الرئيسي" } }]);
  if (url.pathname === "/api/v1/academic-years") return json([{ id: "y1", branchId: "b1", name: { ar: "2026/2027" }, startsOn: "2026-09-01", endsOn: "2027-08-31", status: "ACTIVE" }]);
  if (url.pathname === "/api/v1/classes") return json([{ id: "c1", code: "G1-A", name: { ar: "أولى أ" }, gradeNodeId: "g1" }]);
  if (url.pathname === "/api/v1/students") return json({ items: [{ id: "s1", fullName: { ar: "ليلى" } }, { id: "s2", fullName: { ar: "آدم" } }] });
  if (url.pathname === "/api/v1/cashier-shifts") return json([{ id: "sh1", cashierId: "u1", status: "OPEN", openingFloat: egp(0), expectedCash: egp(0) }]);
  if (url.pathname === "/api/v1/payment-gateways") return json([]);
  return undefined;
};

beforeEach(() => i18n.changeLanguage("ar"));
afterEach(cleanupApp);

describe("add-on helpers", () => {
  it("a basket adds, removes and sums in minor units", () => {
    const p = juice as unknown as Product;
    let lines = changeLine([], p, 1);
    lines = changeLine(lines, p, 1);
    expect(basketTotal(lines)).toBe(2000);
    expect(changeLine(changeLine(lines, p, -1), p, -1)).toEqual([]);
  });
  it("a certificate asks only for what the server does not know", () => {
    expect(placeholders("{{name}} {{ subject }} {{date}} {{subject}} {{rank}}")).toEqual(["subject", "rank"]);
  });
});

describe("add-on screens", () => {
  it("shows an add-on only when the institution has it", async () => {
    renderApp("/", meAs("TENANT", ["*"], ["canteen"]), (_r, url) => common(url));
    const user = userEvent.setup();
    await user.click(await screen.findByRole("button", { name: "المزيد" }));
    await user.click(screen.getByRole("button", { name: i18n.t("nav.areas.money") }));
    expect(screen.getByRole("link", { name: "المقصف" })).toBeTruthy();
    expect(screen.queryByRole("button", { name: i18n.t("nav.areas.services") })).toBeNull();
    expect(screen.queryByRole("link", { name: "الباصات" })).toBeNull();
  });

  it("a guardian sees the bus's arrival at their own stop", async () => {
    renderApp("/transport", meAs("CHILDREN", ["addons:transport:view"], ["transport"]), (_r, url) => {
      if (url.pathname === "/api/v1/addons/transport/routes") return json([{ id: "r1", name: { ar: "خط روكسي" }, activeTripId: "t1", stops: [{ id: "st1", name: "شارع الثورة", lat: 30.1, lng: 31.2 }] }]);
      if (url.pathname === "/api/v1/addons/transport/trips/t1/positions") return json({ position: { lat: 30.09, lng: 31.2, at: "2026-12-10T05:00:00Z" }, etas: [{ stopId: "st1", eta: "2026-12-10T05:10:00Z" }] });
      return common(url);
    });
    expect(await screen.findByText(/الوصول المتوقع/)).toBeTruthy();
    expect(screen.queryByRole("button", { name: "تعديل" })).toBeNull();
  });

  it("the till refuses blocked food and shows the server's allergy refusal", async () => {
    const keys: (string | null)[] = [];
    const { calls } = renderApp("/canteen", meAs("TENANT", ["addons:canteen:*"], ["canteen"]), async (req, url) => {
      if (url.pathname === "/api/v1/addons/canteen/products") return json([juice, bar, { ...juice, id: "p3", sku: "CHIPS", name: { ar: "شيبسي" } }]);
      if (url.pathname === "/api/v1/addons/canteen/card") return json({ studentId: "s1", studentName: { ar: "ليلى" }, balance: egp(5000), dailyLimit: egp(3000), spentToday: egp(1000), allergies: ["فول سوداني"], blockedProductIds: ["p3"] });
      if (url.pathname === "/api/v1/addons/canteen/purchases") {
        keys.push(req.headers.get("Idempotency-Key"));
        const b = (await req.json()) as { lines: { productId: string }[] };
        return b.lines.some((l) => l.productId === "p2") ? json({ code: "allergy-block" }, 422) : json({ saleId: "x1", studentId: "s1", total: egp(1000), balance: egp(4000) }, 201);
      }
      return common(url);
    });
    await userEvent.type(await screen.findByLabelText(/بطاقة الطالب/), "TA1.x");
    await userEvent.click(screen.getByRole("button", { name: "فتح المحفظة" }));
    expect((await screen.findByRole("alert")).textContent).toContain("فول سوداني");
    expect((await screen.findByRole("button", { name: /شيبسي/ }) as HTMLButtonElement).disabled).toBe(true);
    await userEvent.click(screen.getByRole("button", { name: /لوح فول سوداني/ }));
    await userEvent.click(screen.getByRole("button", { name: "خصم من المحفظة" }));
    expect(await screen.findByText(/ممنوع: لدى الطالب حساسية/)).toBeTruthy();
    await userEvent.click(screen.getByRole("button", { name: "تقليل لوح فول سوداني" }));
    await userEvent.type(screen.getByLabelText("ابحث أو امسح الباركود"), "622{Enter}");
    await userEvent.click(screen.getByRole("button", { name: "خصم من المحفظة" }));
    expect(await screen.findByText(/خُصم/)).toBeTruthy();
    expect(new Set(keys).size).toBe(2);
    expect(calls).toContain("POST /api/v1/addons/canteen/card");
  });

  it("a guardian tops up and lifts the daily limit", async () => {
    const patches: unknown[] = [];
    let pending: string | null = null;
    renderApp("/canteen", meAs("CHILDREN", ["addons:canteen:view", "addons:canteen:configure"], ["canteen"]), async (req, url) => {
      if (url.pathname === "/api/v1/addons/canteen/products") return json([juice]);
      if (url.pathname.endsWith("/top-ups")) { pending = "inv1"; expect(await req.json()).toEqual({ amount: egp(10000) }); return json({ id: "t1", invoiceId: "inv1", status: "PENDING" }, 201); }
      if (url.pathname === "/api/v1/addons/canteen/wallets/s1") {
        if (req.method === "PATCH") { expect(req.headers.get("Content-Type")).toBe("application/merge-patch+json"); patches.push(await req.json()); }
        return json({ studentId: "s1", studentName: { ar: "ليلى" }, balance: egp(500), dailyLimit: patches.length ? null : egp(2500), spentToday: egp(0), allergies: [], blockedProductIds: [], recent: [], pendingInvoiceId: pending });
      }
      return common(url);
    });
    const limit = (await screen.findByLabelText("الحد اليومي")) as HTMLInputElement;
    await waitFor(() => expect(limit.value).toBe("25.00"));
    await userEvent.clear(limit);
    await userEvent.click(screen.getByRole("button", { name: "حفظ" }));
    await waitFor(() => expect(patches).toEqual([{ dailyLimit: null }]));
    await userEvent.type(screen.getByLabelText("شحن المحفظة"), "١٠٠");
    await userEvent.click(screen.getByRole("button", { name: "إصدار فاتورة شحن" }));
    expect(await screen.findByText(/فاتورة شحن بانتظار الدفع/)).toBeTruthy();
  });

  it("a guardian answers for a trip", async () => {
    const sent: unknown[] = [];
    renderApp("/events", meAs("CHILDREN", ["addons:events:view", "addons:events:consent"], ["events"]), async (req, url) => {
      if (url.pathname === "/api/v1/addons/events/e1/consents") { sent.push(await req.json()); return json({ studentId: "s1", consent: true }, 201); }
      if (url.pathname === "/api/v1/addons/events") return json([{ id: "e1", kind: "TRIP", title: { ar: "رحلة القناطر" }, startsAt: "2099-01-01T07:00:00Z", fee: egp(25000), requiresConsent: true, eligibleStudentIds: ["s1"], consents: sent.length ? [{ studentId: "s1", consent: true, invoiceId: "i1", paid: false }] : [] }]);
      return common(url);
    });
    await userEvent.click(await screen.findByRole("button", { name: "أوافق على مشاركة ليلى" }));
    expect(await screen.findByText("موافقة")).toBeTruthy();
    expect(sent).toEqual([{ studentId: "s1", consent: true }]);
  });

  it("a manager decides on a leave request, never their own", async () => {
    const decided: unknown[] = [];
    renderApp("/leave", meAs("BRANCH", ["addons:hr:*"], ["hr"], "b1"), async (req, url) => {
      if (url.pathname === "/api/v1/addons/hr/leave-requests/l1/review") { decided.push(await req.json()); return json({}); }
      if (url.pathname === "/api/v1/addons/hr/leave-requests") return json([
        { id: "l1", kind: "SICK", from: "2099-01-04", to: "2099-01-05", workingDays: 2, staffName: { ar: "أ. منى" }, status: "PENDING", mine: false },
        { id: "l2", kind: "ANNUAL", from: "2099-01-04", to: "2099-01-05", workingDays: 2, staffName: { ar: "أنا" }, status: "PENDING", mine: true },
      ]);
      if (url.pathname === "/api/v1/addons/hr/leave-balance") return json({ staffId: "x", year: 2026, annualDays: 21, used: 0, pending: 2, remaining: 19 });
      if (url.pathname === "/api/v1/addons/hr/settings") return json({ annualDays: 21 });
      return common(url);
    });
    await screen.findByText("أ. منى");
    expect(screen.getAllByRole("button", { name: "موافقة" })).toHaveLength(1);
    await userEvent.click(screen.getByRole("button", { name: "موافقة" }));
    await waitFor(() => expect(decided).toEqual([{ decision: "APPROVE" }]));
  });

  it("an anonymous survey is answered with numbers and option positions", async () => {
    const sent: unknown[] = [];
    renderApp("/forms", meAs("CHILDREN", ["addons:forms:view", "addons:forms:respond"], ["forms"]), async (req, url) => {
      if (url.pathname === "/api/v1/addons/forms/f1/responses") { sent.push(await req.json()); return json({}, 201); }
      if (url.pathname === "/api/v1/addons/forms") return json([{ id: "f1", title: { ar: "رضا الأسر" }, anonymous: true, open: true, answered: sent.length > 0, fields: [{ key: "q1", type: "RATING", label: { ar: "تقييمك" }, required: true }, { key: "q2", type: "SINGLE", label: { ar: "كيف عرفتنا" }, options: [{ ar: "صديق" }, { ar: "إعلان" }] }] }]);
      return common(url);
    });
    await userEvent.click(await screen.findByRole("button", { name: "إجابة" }));
    await userEvent.click(within(screen.getByRole("group", { name: /تقييمك/ })).getByRole("radio", { name: "4" }));
    await userEvent.click(screen.getByRole("radio", { name: "إعلان" }));
    await userEvent.click(screen.getByRole("button", { name: "إرسال" }));
    expect(await screen.findByText("أجبت")).toBeTruthy();
    expect(sent).toEqual([{ answers: { q1: 4, q2: 1 } }]);
  });

  it("the owner accepts the AI terms before any draft is asked for", async () => {
    let accepted = false;
    renderApp("/questions", meAs("TENANT", ["questions:*", "tenancy:settings:update"], ["ai"]), (req, url) => {
      if (url.pathname === "/api/v1/questions") return json({ items: [] });
      if (url.pathname === "/api/v1/subjects") return json([]);
      if (url.pathname === "/api/v1/teaching-assignments") return json([]);
      if (url.pathname === "/api/v1/ai/settings") { if (req.method === "PUT") accepted = true; return json({ configured: true, termsVersion: "2026-12", accepted, dailyLimit: 50, usedToday: 0 }); }
      return common(url);
    });
    await userEvent.click(await screen.findByRole("button", { name: "مسودات أسئلة بالذكاء الاصطناعي" }));
    expect(await screen.findByText(/لا تُرسل أي بيانات عن الطلاب/)).toBeTruthy();
    expect(screen.queryByRole("button", { name: "إنشاء المسودات" })).toBeNull();
    await userEvent.click(screen.getByRole("button", { name: "أوافق على الشروط" }));
    expect(await screen.findByRole("button", { name: "إنشاء المسودات" })).toBeTruthy();
  });
});
