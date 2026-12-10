import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { screen, waitFor, within } from "@testing-library/react";
import userEvent from "@testing-library/user-event";
import i18n from "../i18n";
import { cleanupApp, json, meWith, renderApp } from "../test-utils";

const egp = (amountMinor: number) => ({ amountMinor, currency: "EGP" });
const branch = { id: "b1", code: "MAIN", name: { ar: "الفرع الرئيسي", en: "Main" } };
const student = { id: "s1", studentCode: "S-0001", fullName: { ar: "مريم أحمد", en: "Mariam Ahmed" }, className: { ar: "الأول أ" } };
const invoices = [
  { id: "i2", number: "INV-2026-000002", studentId: "s1", dueOn: "2026-12-20", total: egp(90000), paid: egp(0), balance: egp(90000), status: "OPEN" },
  { id: "i1", number: "INV-2026-000001", studentId: "s1", dueOn: "2026-11-30", total: egp(120000), paid: egp(20000), balance: egp(100000), status: "OVERDUE" },
  { id: "i0", number: "INV-2026-000000", studentId: "s1", dueOn: "2026-10-01", total: egp(5000), paid: egp(5000), balance: egp(0), status: "PAID" },
];
const ledger = { studentId: "s1", balance: egp(190000), overdue: egp(100000), nextDue: { dueOn: "2026-12-20", amount: egp(90000) }, entries: [] };

describe("step 4 finance screens", () => {
  beforeEach(async () => {
    sessionStorage.clear();
    await i18n.changeLanguage("ar");
  });
  afterEach(cleanupApp);

  it("collects cash at the counter from the keyboard and offers the receipt", async () => {
    const posted: { body: Record<string, unknown>; key: string | null }[] = [];
    const handler = async (req: Request, url: URL) => {
      if (url.pathname === "/api/v1/branches") return json([branch]);
      if (url.pathname === "/api/v1/cashier-shifts") {
        return json([{ id: "sh1", branchId: "b1", cashierId: "u1", status: "OPEN", openingFloat: egp(50000), expectedCash: egp(50000) }]);
      }
      if (url.pathname === "/api/v1/students") return json({ items: [student], nextCursor: null });
      if (url.pathname === "/api/v1/students/s1/ledger") return json(ledger);
      if (url.pathname === "/api/v1/invoices") return json({ items: invoices, nextCursor: null });
      if (url.pathname === "/api/v1/payments" && req.method === "GET") return json({ items: [], nextCursor: null });
      if (url.pathname === "/api/v1/payments" && req.method === "POST") {
        const body = (await req.json()) as Record<string, unknown>;
        posted.push({ body, key: req.headers.get("Idempotency-Key") });
        return json({ id: "p1", studentId: "s1", method: "CASH", amount: body.amount, status: "POSTED", receiptId: "r1", receiptNumber: "R-MAIN-2026-000001" }, 201);
      }
      return undefined;
    };
    renderApp("/finance", meWith(["finance:*"], "cashier"), handler);
    const user = userEvent.setup();

    expect(await screen.findByText("الوردية مفتوحة")).toBeTruthy();
    await user.type(screen.getByRole("searchbox"), "مريم");
    await user.click(await screen.findByRole("button", { name: /S-0001 — مريم أحمد/ }));

    // Paid invoices are hidden and the rest are oldest-due first.
    const table = await screen.findByRole("table", { name: "الفواتير المفتوحة" });
    const rows = within(table).getAllByRole("row").slice(1);
    expect(rows.map((r) => within(r).getAllByRole("cell")[1]!.textContent)).toEqual(["INV-2026-000001", "INV-2026-000002"]);

    // Enter on the focused (oldest) invoice selects it and jumps to the amount, prefilled with its balance.
    rows[0]!.focus();
    await user.keyboard("{Enter}");
    const amount = screen.getByLabelText("المبلغ") as HTMLInputElement;
    await waitFor(() => expect(document.activeElement).toBe(amount));
    expect(amount.value).toBe("1000.00");

    await user.clear(amount);
    await user.type(amount, "600");
    await user.click(screen.getByRole("button", { name: "تحصيل وإصدار إيصال" }));

    expect(await screen.findByText(/R-MAIN-2026-000001/)).toBeTruthy();
    expect(screen.getByRole("button", { name: "إيصال حراري 80مم" })).toBeTruthy();
    expect(posted).toHaveLength(1);
    expect(posted[0]!.key).toMatch(/[0-9a-f-]{36}/);
    expect(posted[0]!.body).toMatchObject({
      studentId: "s1", method: "CASH", amount: egp(60000),
      allocations: [{ invoiceId: "i1", amount: egp(60000) }],
    });
  });

  it("requires a reference for a bank transfer", async () => {
    const handler = async (_req: Request, url: URL) => {
      if (url.pathname === "/api/v1/branches") return json([branch]);
      if (url.pathname === "/api/v1/cashier-shifts") return json([]);
      if (url.pathname === "/api/v1/students") return json({ items: [student], nextCursor: null });
      if (url.pathname === "/api/v1/students/s1/ledger") return json(ledger);
      if (url.pathname === "/api/v1/invoices") return json({ items: invoices, nextCursor: null });
      if (url.pathname === "/api/v1/payments") return json({ items: [], nextCursor: null });
      return undefined;
    };
    renderApp("/finance", meWith(["finance:*"], "cashier"), handler);
    const user = userEvent.setup();
    expect(await screen.findByRole("button", { name: "فتح وردية" })).toBeTruthy();
    await user.type(screen.getByRole("searchbox"), "S-0001{Enter}");
    await screen.findByRole("table", { name: "الفواتير المفتوحة" });
    await user.selectOptions(screen.getByLabelText("طريقة السداد"), "TRANSFER");
    const submit = screen.getByRole("button", { name: "تحصيل وإصدار إيصال" }) as HTMLButtonElement;
    expect(submit.disabled).toBe(true);
    await user.type(screen.getByLabelText("المرجع"), "TRX-778");
    expect(submit.disabled).toBe(false);
  });

  it("shows finance only to roles that hold a finance permission", async () => {
    renderApp("/", meWith(["finance:report:view"], "accountant"), async (_r, url) => (url.pathname === "/api/v1/branches" ? json([branch]) : undefined));
    expect(await screen.findByRole("link", { name: "الحسابات" })).toBeTruthy();
  });

  it("hides finance from roles without a finance permission", async () => {
    renderApp("/", meWith(["attendance:record:view"], "teacher"), async () => undefined);
    await screen.findByRole("link", { name: "الحضور والغياب" });
    expect(screen.queryByRole("link", { name: "الحسابات" })).toBeNull();
  });

  it("renders a report with money totals and exports it as Excel", async () => {
    const created = vi.fn(() => "blob:report");
    vi.stubGlobal("URL", Object.assign(URL, { createObjectURL: created, revokeObjectURL: vi.fn() }));
    const report = {
      currency: "EGP",
      columns: [{ key: "day", label: { ar: "اليوم" }, type: "DATE" }, { key: "amount", label: { ar: "المبلغ" }, type: "MONEY" }],
      rows: [{ day: "2026-12-01", amount: 150050 }, { day: "2026-12-02", amount: 50000 }],
      totals: { amount: 200050 },
    };
    const handler = async (_req: Request, url: URL) => {
      if (url.pathname === "/api/v1/branches") return json([branch]);
      if (url.pathname === "/api/v1/finance/reports/daily-collections") {
        if (url.searchParams.get("format") === "XLSX") {
          return new Response(new Blob(["xlsx"]), { headers: { "Content-Disposition": "attachment; filename=\"daily-collections.xlsx\"" } });
        }
        return json(report);
      }
      return undefined;
    };
    const { calls } = renderApp("/finance", meWith(["finance:report:view"], "accountant"), handler);
    const user = userEvent.setup();
    const table = await screen.findByRole("table");
    await waitFor(() => expect(within(table).getAllByRole("row")).toHaveLength(4));
    expect(within(table).getByText(/٢٬٠٠٠٫٥٠/)).toBeTruthy();

    await user.click(screen.getByRole("button", { name: "تصدير Excel" }));
    await waitFor(() => expect(created).toHaveBeenCalled());
    expect(calls.some((c) => c.startsWith("GET /api/v1/finance/reports/daily-collections?") && c.includes("format=XLSX"))).toBe(true);
  });

  it("lets a manager approve a pending refund", async () => {
    const reviews: unknown[] = [];
    const handler = async (req: Request, url: URL) => {
      if (url.pathname === "/api/v1/branches") return json([branch]);
      if (url.pathname === "/api/v1/discount-rules") return json([]);
      if (url.pathname === "/api/v1/discount-grants") return json([]);
      if (url.pathname === "/api/v1/payment-reversals") {
        return json(reviews.length ? [] : [{ id: "rv1", paymentId: "p1", kind: "REFUND", amount: egp(25000), reason: "انسحاب من الباص", status: "REQUESTED" }]);
      }
      if (url.pathname === "/api/v1/payment-reversals/rv1/review") {
        reviews.push(await req.json());
        return json({ id: "rv1", status: "POSTED" });
      }
      return undefined;
    };
    renderApp("/finance", meWith(["finance:discount:view", "finance:payment:view", "finance:payment:reverse-approve"], "manager"), handler);
    const user = userEvent.setup();
    const reason = await screen.findByText("انسحاب من الباص");
    const row = reason.closest("tr")!;
    await user.click(within(row).getByRole("button", { name: "اعتماد" }));
    await waitFor(() => expect(reviews).toEqual([{ decision: "APPROVE" }]));
    expect(await screen.findAllByText("لا توجد طلبات معلقة")).toHaveLength(2);
  });
});
