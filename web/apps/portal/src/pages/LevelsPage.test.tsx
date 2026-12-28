import { afterEach, beforeEach, describe, expect, it } from "vitest";
import { screen, within } from "@testing-library/react";
import userEvent from "@testing-library/user-event";
import i18n from "../i18n";
import { cleanupApp, json, meWith, renderApp } from "../test-utils";

const cell = (percent: number | null, level: string | null) => ({ percent, level, marks: percent, attendance: null, count: 0 });
const table = (rows: object[]) => ({
  bucket: "WEEK", from: "2026-12-05", to: "2026-12-18",
  scale: [["EXCELLENT", 85], ["VERY_GOOD", 75], ["GOOD", 65], ["ACCEPTABLE", 50], ["WEAK", 0]].map(([level, from]) => ({ level, from })),
  periods: [{ key: "a", startsOn: "2026-12-05", endsOn: "2026-12-11" }, { key: "b", startsOn: "2026-12-12", endsOn: "2026-12-18" }],
  rows, average: { cells: [cell(70, "GOOD"), cell(80, "VERY_GOOD")], overall: cell(75, "VERY_GOOD"), direction: "UP" },
});
const row = (id: string, name: string, a: number | null, b: number | null) => ({ id, name: { ar: name }, detail: "S-" + id, cells: [cell(a, a ? "GOOD" : null), cell(b, "EXCELLENT")], overall: cell(b, "EXCELLENT"), direction: "UP" });

beforeEach(async () => void (await i18n.changeLanguage("ar")));
afterEach(cleanupApp);

describe("level tables", () => {
  it("shows a class by week, one student by subject, and the teachers by month", async () => {
    const { calls } = renderApp("/levels", meWith(["*"]), (_, url) => {
      switch (url.pathname) {
        case "/api/v1/branches": return json([{ id: "b1", name: { ar: "الرئيسي" } }]);
        case "/api/v1/academic-years": return json([{ id: "y1", status: "ACTIVE", startsOn: "2026-09-01" }]);
        case "/api/v1/classes": return json([{ id: "c1", name: { ar: "أول أ" } }]);
        case "/api/v1/subjects": return json([{ id: "m", name: { ar: "الرياضيات" } }]);
        case "/api/v1/analytics/levels/student-subjects": return json(table(url.searchParams.get("studentId") ? [row("m", "الرياضيات", 66, 90)] : [row("s1", "ليلى طارق", 66, 90), row("s2", "عمر سامي", null, 88)]));
        case "/api/v1/analytics/levels/teachers": return json(table([row("t1", "هدى علي", 70, 86)]));
        default: return undefined;
      }
    });
    const user = userEvent.setup();
    const grid = await screen.findByRole("table", { name: "الطالب في المواد" });
    expect(within(grid).getByRole("row", { name: /عمر سامي.*88%.*ممتاز.*يتحسن.*—.*88%/ })).toBeTruthy();
    expect(within(grid).getByRole("row", { name: /المتوسط.*75%/ })).toBeTruthy();
    // The chart opens on the first student; a row's trend moves it to that row.
    expect(screen.getByRole("img", { name: "ليلى طارق: آخر نتيجة 90%، أعلى من متوسط ما قبلها (66%)." })).toBeTruthy();
    await user.click(within(grid).getAllByRole("button", { name: /يتحسن/ })[1]);
    expect(screen.getByRole("img", { name: /^عمر سامي: تحتاج المقارنة/ })).toBeTruthy();
    await user.selectOptions(screen.getByLabelText("اعرض على الرسم"), "متوسط الفصل");
    expect(screen.getByRole("img", { name: /^متوسط الفصل: آخر نتيجة 80%/ })).toBeTruthy();
    await user.click(within(grid).getByRole("button", { name: "ليلى طارق" }));
    expect(await screen.findByRole("rowheader", { name: /الرياضيات/ })).toBeTruthy();
    expect(calls).toContain("GET /api/v1/analytics/levels/student-subjects?bucket=WEEK&studentId=s1");
    await user.click(screen.getByRole("button", { name: "شهري" }));
    await user.click(screen.getByRole("tab", { name: "المدرسون" }));
    expect(await screen.findByRole("rowheader", { name: /هدى علي/ })).toBeTruthy();
    expect(calls).toContain("GET /api/v1/analytics/levels/teachers?bucket=MONTH&branchId=b1");
  });

  it("shows a student their own levels, without asking for a class", async () => {
    const { calls } = renderApp("/levels", meWith(["analytics:student:view"], "student"), (_, url) =>
      url.pathname === "/api/v1/analytics/levels/student-subjects" ? json(table([row("m", "الرياضيات", 66, 90)])) : undefined);
    expect(await screen.findByRole("rowheader", { name: /الرياضيات/ })).toBeTruthy();
    expect(calls).toContain("GET /api/v1/analytics/levels/student-subjects?bucket=WEEK");
    expect(screen.queryByLabelText("الفصل أو المجموعة")).toBeNull();
    expect(screen.queryByRole("tab", { name: "المدرسون" })).toBeNull();
  });
});
