import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { screen, waitFor, within } from "@testing-library/react";
import userEvent from "@testing-library/user-event";
import i18n from "../i18n";
import { newDraft, toDefinition, toDraft, type Source } from "../lib/reports";
import { cleanupApp, json, meWith, renderApp } from "../test-utils";

const invoices: Source = {
  key: "invoices", label: { ar: "الفواتير", en: "Invoices" }, dateField: "issuedOn", defaultDays: 366,
  fields: [
    { key: "class", label: { ar: "الفصل" }, type: "STRING", filterable: true, groupable: true, aggregations: ["COUNT"] },
    { key: "issuedOn", label: { ar: "تاريخ الإصدار" }, type: "DATE", filterable: true, groupable: true, aggregations: ["MIN", "MAX"] },
    { key: "balance", label: { ar: "المتبقي" }, type: "MONEY", filterable: true, groupable: false, aggregations: ["COUNT", "SUM", "AVG"] },
    { key: "status", label: { ar: "الحالة" }, type: "ENUM", filterable: true, groupable: true, aggregations: ["COUNT"], options: [{ value: "OVERDUE", label: { ar: "متأخرة" } }] },
  ],
};
const table = { columns: [{ key: "class", label: { ar: "الفصل" }, type: "STRING" }, { key: "balance_sum", label: { ar: "مجموع المتبقي" }, type: "MONEY" }], rows: [{ class: "7/أ", balance_sum: 150_000 }], totalRows: 1, currency: "EGP" };

beforeEach(() => i18n.changeLanguage("ar"));
afterEach(cleanupApp);

describe("report definitions", () => {
  it("send amounts in piastres, the period as one filter, and come back the same", () => {
    const d = {
      ...newDraft(invoices), name: { ar: "المتأخرات" }, mode: "summary" as const, groups: ["class"], measures: [{ field: "balance", aggregation: "SUM" as const }],
      from: "2026-09-01", to: "2026-12-31", filters: [{ field: "balance", op: "GTE" as const, value: "150.5" }, { field: "status", op: "EQ" as const, value: "" }], sort: { field: "balance_sum", dir: "DESC" as const },
    };
    const sent = toDefinition(d, invoices);
    expect(sent.filters).toEqual([{ field: "issuedOn", op: "BETWEEN", value: ["2026-09-01", "2026-12-31"] }, { field: "balance", op: "GTE", value: 15050 }]);
    expect(sent.columns).toEqual([{ field: "class" }, { field: "balance", aggregation: "SUM" }]);
    const back = toDraft({ ...sent, id: "r1", version: 2 }, invoices);
    expect({ ...toDefinition(back, invoices) }).toEqual(sent);
  });
});

describe("reports screen", () => {
  it("builds a summary beside its result and saves it", async () => {
    const bodies: Record<string, unknown>[] = [];
    let saved: Record<string, unknown> | null = null;
    renderApp("/reports", meWith(["common:report:*"], "accountant"), async (req, url) => {
      if (url.pathname === "/api/v1/reports/sources") return json([invoices]);
      if (url.pathname === "/api/v1/reports/preview") { bodies.push((await req.json()) as Record<string, unknown>); return json(table); }
      if (url.pathname === "/api/v1/reports/r1/run") return json(table);
      if (url.pathname === "/api/v1/reports/r1") return json(saved);
      if (url.pathname === "/api/v1/reports" && req.method === "POST") { saved = { ...((await req.json()) as object), id: "r1", version: 0, mine: true }; return json(saved, 201); }
      if (url.pathname === "/api/v1/reports") return json(saved ? [saved] : []);
      return undefined;
    });
    const user = userEvent.setup();
    await user.click(await screen.findByRole("button", { name: "تقرير جديد" }));
    const save = screen.getByRole("button", { name: "حفظ" }) as HTMLButtonElement;
    expect(save.disabled).toBe(true);
    await user.type(screen.getByLabelText(/الاسم بالعربية/), "المتأخرات");
    await user.click(screen.getByRole("tab", { name: "ملخص مجمّع" }));
    expect(screen.getByText(/أضف رقمًا واحدًا على الأقل/)).toBeTruthy();
    await user.click(screen.getByLabelText("الفصل"));
    await user.click(screen.getByRole("button", { name: "إضافة رقم" }));
    const result = screen.getByRole("region", { name: "النتيجة" });
    expect(await within(result).findByText("7/أ")).toBeTruthy();
    await waitFor(() => expect(bodies.at(-1)).toMatchObject({ source: "invoices", groupBy: ["class"], columns: [{ field: "class" }, { field: "balance", aggregation: "SUM" }] }));
    await user.click(save);
    expect(await screen.findByRole("heading", { name: "المتأخرات" })).toBeTruthy();
    expect(saved).toMatchObject({ name: { ar: "المتأخرات" }, groupBy: ["class"] });
  });

  it("exports the chosen columns for a role without reports, and downloads the file", async () => {
    let asked: Record<string, unknown> | null = null;
    vi.stubGlobal("URL", Object.assign(URL, { createObjectURL: () => "blob:x", revokeObjectURL: () => undefined }));
    const { calls } = renderApp("/reports", meWith(["common:export:run"], "registrar"), async (req, url) => {
      if (url.pathname === "/api/v1/exports/sources") return json([invoices]);
      if (url.pathname === "/api/v1/exports") { asked = (await req.json()) as Record<string, unknown>; return json({ id: "j1", status: "QUEUED", progress: 0 }, 202); }
      if (url.pathname === "/api/v1/jobs/j1") return json({ id: "j1", status: "SUCCEEDED", progress: 100, resultFileId: "f1" });
      if (url.pathname === "/api/v1/files/f1") return json({ id: "f1", fileName: "invoices.xlsx", downloadUrl: "/api/v1/files/f1/content?sig=1" });
      if (url.pathname === "/api/v1/files/f1/content") return new Response("x", { status: 200 });
      return undefined;
    });
    const user = userEvent.setup();
    await user.click(await screen.findByLabelText("المتبقي"));
    await user.click(screen.getByRole("button", { name: "تصدير" }));
    expect(await screen.findByText(/تم تنزيل الملف/)).toBeTruthy();
    expect(asked).toEqual({ entity: "invoices", format: "XLSX", columns: ["class", "issuedOn", "status"], filter: {} });
    expect(calls.some((c) => c.includes("/api/v1/reports"))).toBe(false);
  });
});

describe("document templates screen", () => {
  it("starts from the built-in text, puts a field at the cursor and saves", async () => {
    let sent: Record<string, unknown> | null = null;
    renderApp("/document-templates", meWith(["common:template:*"]), async (req, url) => {
      if (url.pathname === "/api/v1/document-templates/kinds")
        return json([
          { kind: "REPORT_CARD", label: { ar: "شهادة الدرجات" }, supported: true, fields: [{ key: "studentName", label: { ar: "اسم الطالب" } }, { key: "results", label: { ar: "نتائج المواد" }, fields: [{ key: "subject", label: { ar: "المادة" } }] }], starters: { ar: { html: "<h1></h1>", css: "" }, en: { html: "", css: "" } } },
          { kind: "PAYSLIP", label: { ar: "قسيمة الراتب" }, supported: false, reason: { ar: "تُعرض ولا تُطبع" }, fields: [], starters: {} },
        ]);
      if (url.pathname === "/api/v1/document-templates" && req.method === "POST") { sent = (await req.json()) as Record<string, unknown>; return json({ ...sent, id: "t1" }, 201); }
      if (url.pathname === "/api/v1/document-templates") return json(sent ? [{ ...sent, id: "t1" }] : []);
      return undefined;
    });
    const user = userEvent.setup();
    expect(await screen.findByText("تُعرض ولا تُطبع")).toBeTruthy();
    await user.click(screen.getByRole("button", { name: "قالب عربي: شهادة الدرجات" }));
    const html = screen.getByLabelText("HTML") as HTMLTextAreaElement;
    html.setSelectionRange(4, 4);
    await user.click(screen.getByRole("button", { name: "اسم الطالب" }));
    expect(html.value).toBe("<h1>{{studentName}}</h1>");
    await user.click(screen.getByRole("button", { name: "حفظ" }));
    expect(await screen.findByText("مستخدم")).toBeTruthy();
    expect(sent).toMatchObject({ kind: "REPORT_CARD", locale: "ar", isDefault: true, html: "<h1>{{studentName}}</h1>" });
  });
});

describe("question pools screen", () => {
  it("gathers questions of one subject into a pool", async () => {
    let sent: Record<string, unknown> | null = null;
    renderApp("/questions", meWith(["questions:question:*"]), async (req, url) => {
      if (url.pathname === "/api/v1/subjects") return json([{ id: "m", code: "MATH", name: { ar: "الرياضيات" } }]);
      if (url.pathname === "/api/v1/questions")
        return json({ items: ["q1", "q2"].map((id) => ({ id, type: "ESSAY", status: "APPROVED", difficulty: 3, stem: { type: "doc", content: [{ type: "paragraph", content: [{ type: "text", text: "سؤال " + id }] }] } })) });
      if (url.pathname === "/api/v1/question-pools" && req.method === "POST") { sent = (await req.json()) as Record<string, unknown>; return json({ ...sent, id: "p1" }, 201); }
      if (url.pathname === "/api/v1/question-pools") return json(sent ? [{ ...sent, id: "p1", approved: 1, canEdit: true }] : []);
      if (url.pathname === "/api/v1/branches") return json([]);
      return undefined;
    });
    const user = userEvent.setup();
    await user.click(await screen.findByRole("button", { name: "مجموعات الأسئلة" }));
    await user.click(await screen.findByRole("button", { name: "مجموعة جديدة" }));
    await user.type(screen.getByLabelText(/الاسم بالعربية/), "مقالي");
    await user.click(await screen.findByLabelText("سؤال q2"));
    await user.click(screen.getByRole("button", { name: "حفظ" }));
    expect(await screen.findByText(/الرياضيات · سؤال واحد · المعتمد منها 1/)).toBeTruthy();
    expect(sent).toEqual({ subjectId: "m", name: { ar: "مقالي" }, questionIds: ["q2"] });
  });
});
