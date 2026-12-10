import { afterEach, beforeEach, describe, expect, it } from "vitest";
import { screen, waitFor } from "@testing-library/react";
import userEvent from "@testing-library/user-event";
import i18n from "../i18n";
import { periodQuery, weightsProblem } from "../lib/analytics";
import { cleanupApp, json, meWith, renderApp } from "../test-utils";

describe("step 9 helpers", () => {
  it("builds period queries and waits for an incomplete choice", () => {
    expect(periodQuery({ periodKind: "RANGE" })).toEqual({ periodKind: "RANGE" });
    expect(periodQuery({ periodKind: "RANGE", from: "2026-03-01", to: "2026-01-01" })).toBeNull();
    expect(periodQuery({ periodKind: "MONTH" })).toBeNull();
    expect(periodQuery({ periodKind: "EXAM", periodRef: "a1", from: "2026-01-01" })).toEqual({ periodKind: "EXAM", periodRef: "a1" });
  });

  it("checks teacher evaluation weights", () => {
    const w = { results: 30, resultsTrend: 10, coverage: 15, punctuality: 15, gradingTurnaround: 10, surveys: 10, observations: 10 };
    expect(weightsProblem(w)).toBeNull();
    expect(weightsProblem({ ...w, results: 40 })).toBe("total");
    expect(weightsProblem({ ...w, results: -10, coverage: 55 })).toBe("range");
  });
});

const branch = { id: "b1", code: "MAIN", name: { ar: "الفرع الرئيسي" } };
const year = { id: "y1", branchId: "b1", name: { ar: "2026/2027" }, startsOn: "2026-09-01", endsOn: "2027-06-30", status: "ACTIVE" };
const common = (url: URL) => {
  if (url.pathname === "/api/v1/branches") return json([branch]);
  if (url.pathname === "/api/v1/academic-years") return json([year]);
  if (url.pathname === "/api/v1/academic-years/y1/grading-periods") return json([{ id: "p1", kind: "MONTH", name: { ar: "أكتوبر" }, startsOn: "2026-10-01", endsOn: "2026-10-31" }]);
  if (url.pathname === "/api/v1/academic-years/y1/terms") return json([]);
  if (url.pathname === "/api/v1/classes") return json([{ id: "c1", code: "1-A", name: { ar: "الأول أ" } }]);
  if (url.pathname === "/api/v1/subjects") return json([{ id: "math", code: "MATH", name: { ar: "الرياضيات" } }]);
  return undefined;
};

describe("step 9 screens", () => {
  beforeEach(async () => {
    await i18n.changeLanguage("ar");
  });
  afterEach(cleanupApp);

  it("a parent's dashboard shows the child's level next to the class average, also as a table", async () => {
    const dashboard = {
      kind: "me", generatedAt: "2026-12-01T08:00:00Z",
      widgets: [
        { key: "overall", type: "KPI", title: { ar: "المستوى العام" }, data: { value: 82.5, unit: "percent" } },
        { key: "subjects", type: "BAR", title: { ar: "المواد" }, data: { unit: "percent", points: [{ label: { ar: "الرياضيات" }, value: 90, compare: 70 }] } },
        { key: "early-warnings", type: "LIST", title: { ar: "إنذارات مبكرة مفتوحة" }, data: { items: [] } },
      ],
    };
    const { calls } = renderApp("/analytics", meWith(["analytics:dashboard:view"], "parent"), (_req, url) => {
      if (url.pathname === "/api/v1/dashboards/me") return json(dashboard);
      return common(url);
    });
    expect(await screen.findByText("82.5%")).toBeTruthy();
    expect(screen.getByText("الرياضيات")).toBeTruthy();
    expect(calls.some((c) => c.startsWith("GET /api/v1/dashboards/me?periodKind=RANGE"))).toBe(true);
    await userEvent.click(screen.getAllByRole("button", { name: "عرض كجدول" })[0]);
    expect(await screen.findByRole("columnheader", { name: "متوسط الفصل" })).toBeTruthy();
    expect(screen.getByRole("cell", { name: "70%" })).toBeTruthy();
  });

  it("subject analytics asks for a subject, then shows averages and item analysis flags", async () => {
    const { calls } = renderApp("/analytics", meWith(["analytics:subject:view", "exams:exam:view"], "supervisor"), (_req, url) => {
      if (url.pathname === "/api/v1/analytics/subjects") {
        return json({ subjectId: "math", students: 3, average: 60, passRate: 66.67, distribution: [{ bucket: "20-29", count: 1 }], byClass: [], hardestTopics: [] });
      }
      if (url.pathname === "/api/v1/exams") return json({ items: [{ id: "e1", title: { ar: "اختبار الوحدة الأولى" } }] });
      if (url.pathname === "/api/v1/analytics/exams/e1/item-analysis") {
        return json([{ examQuestionId: "q1", questionId: "x", n: 10, difficultyIndex: 0.5, discrimination: -1, optionCounts: { "0": 5, blank: 1 }, flag: "NEGATIVE_DISCRIMINATION" }]);
      }
      return common(url);
    });
    expect(await screen.findByText("اختر المادة.")).toBeTruthy();
    await userEvent.selectOptions((await screen.findAllByRole("combobox"))[0], "math");
    expect(await screen.findByText("66.7%")).toBeTruthy();
    expect(calls.some((c) => c.includes("/api/v1/analytics/subjects?subjectId=math&periodKind=RANGE"))).toBe(true);
    await userEvent.selectOptions(await screen.findByRole("combobox", { name: "الاختبار" }), "e1");
    expect(await screen.findByText("تمييز سالب")).toBeTruthy();
    expect(screen.getByText("A: 5 · بدون إجابة: 1")).toBeTruthy();
  });

  it("weights cannot be saved unless they add up to 100", async () => {
    const weights = { results: 30, resultsTrend: 10, coverage: 15, punctuality: 15, gradingTurnaround: 10, surveys: 10, observations: 10 };
    const saved: unknown[] = [];
    renderApp("/analytics", meWith(["analytics:teacher:view", "analytics:teacher:configure"], "owner"), async (req, url) => {
      if (url.pathname === "/api/v1/analytics/teacher-evaluation/weights") {
        if (req.method === "PUT") { const b = await req.json(); saved.push(b); return json(b); }
        return json(weights);
      }
      if (url.pathname === "/api/v1/staff") return json({ items: [] });
      return common(url);
    });
    await userEvent.click(await screen.findByText("أوزان تقييم المعلمين"));
    const results = await screen.findByRole("spinbutton", { name: "النتائج" });
    await userEvent.clear(results);
    await userEvent.type(results, "40");
    expect(screen.getByText(/يجب أن يكون المجموع 100/)).toBeTruthy();
    expect((screen.getByRole("button", { name: "حفظ" }) as HTMLButtonElement).disabled).toBe(true);
    const coverage = screen.getByRole("spinbutton", { name: "تغطية المنهج" });
    await userEvent.clear(coverage);
    await userEvent.type(coverage, "5");
    await userEvent.click(screen.getByRole("button", { name: "حفظ" }));
    await waitFor(() => expect(saved).toEqual([{ ...weights, results: 40, coverage: 5 }]));
  });
});
