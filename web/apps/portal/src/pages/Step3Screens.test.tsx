import { afterEach, beforeEach, describe, expect, it } from "vitest";
import { fireEvent, screen, waitFor, within } from "@testing-library/react";
import userEvent from "@testing-library/user-event";
import i18n from "../i18n";
import { cleanupApp, json, meWith, renderApp } from "../test-utils";

const branch = { id: "b1", code: "MAIN", name: { ar: "الفرع الرئيسي", en: "Main" } };
const year = { id: "y1", branchId: "b1", name: { ar: "2026/2027" }, startsOn: "2026-09-01", endsOn: "2027-06-30", status: "ACTIVE" };
const classes = [{ id: "c1", gradeNodeId: "g1", academicYearId: "y1", code: "G1-A", name: { ar: "الأول أ", en: "Grade 1 A" }, capacity: 30 }];
const subjects = [{ id: "math", code: "MATH", name: { ar: "الرياضيات", en: "Math" }, category: "CORE" }];
const staff = [
  { id: "t1", branchId: "b1", fullName: { ar: "أ. سلمى" }, jobTitle: "معلم" },
  { id: "t2", branchId: "b1", fullName: { ar: "أ. كريم" }, jobTitle: "معلم" },
];
const template = {
  id: "tpl", branchId: "b1", name: { ar: "اليوم الدراسي" },
  slots: [
    { id: "s-7-1", dayOfWeek: 7, periodNo: 1, startsAt: "08:00", endsAt: "08:45" },
    { id: "s-7-2", dayOfWeek: 7, periodNo: 2, startsAt: "08:50", endsAt: "09:35" },
    { id: "s-1-1", dayOfWeek: 1, periodNo: 1, startsAt: "08:00", endsAt: "08:45" },
    { id: "s-1-2", dayOfWeek: 1, periodNo: 2, startsAt: "08:50", endsAt: "09:35" },
  ],
};
const common = (url: URL) => {
  if (url.pathname === "/api/v1/branches") return json([branch]);
  if (url.pathname === "/api/v1/academic-years") return json([year]);
  if (url.pathname === "/api/v1/classes") return json(classes);
  if (url.pathname === "/api/v1/subjects") return json(subjects);
  if (url.pathname === "/api/v1/staff") return json({ items: staff, nextCursor: null });
  if (url.pathname === "/api/v1/rooms") return json([]);
  return undefined;
};

describe("step 3 screens", () => {
  beforeEach(async () => {
    sessionStorage.clear();
    await i18n.changeLanguage("ar");
  });
  afterEach(cleanupApp);

  const timetableServer = (conflicts: unknown[]) => {
    const entries = [{ id: "e1", periodSlotId: "s-7-1", classSectionId: "c1", subjectId: "math", teacherId: "t1" }];
    const posted: unknown[] = [];
    const handler = async (req: Request, url: URL) => {
      if (url.pathname === "/api/v1/period-templates") return json([template]);
      if (url.pathname === "/api/v1/timetables") return json([{ id: "tt", branchId: "b1", academicYearId: "y1", periodTemplateId: "tpl", status: "DRAFT", effectiveFrom: "2026-09-01" }]);
      if (url.pathname === "/api/v1/timetables/tt/entries" && req.method === "GET") return json(entries);
      if (url.pathname === "/api/v1/timetables/tt/conflicts") return json(conflicts);
      if (url.pathname === "/api/v1/timetables/tt/entries" && req.method === "POST") {
        const body = await req.json();
        posted.push(body);
        entries.push({ id: `e${entries.length + 1}`, ...body });
        return json(body, 201);
      }
      return common(url);
    };
    return { handler, posted };
  };

  it("places a lesson from the keyboard after the conflict check", async () => {
    const server = timetableServer([]);
    const { calls } = renderApp("/timetable", meWith(["*"]), server.handler);
    const user = userEvent.setup();
    const grid = await screen.findByRole("grid");
    expect(within(grid).getByRole("gridcell", { name: /الأحد 1 08:00–08:45: الرياضيات، أ. سلمى|الأحد 1 08:00–08:45: الرياضيات, أ. سلمى/ })).toBeTruthy();

    await user.selectOptions(screen.getByLabelText("المادة"), "math");
    await user.selectOptions(screen.getByLabelText("المعلم"), "t2");
    // Sunday period 1 is focused first; move down to period 2 and place the lesson with Enter.
    const first = within(grid).getAllByRole("gridcell")[0]!;
    first.focus();
    fireEvent.keyDown(first, { key: "ArrowDown" });
    fireEvent.keyDown(document.activeElement!, { key: "Enter" });

    expect(await screen.findByText("تمت إضافة الحصة.")).toBeTruthy();
    expect(server.posted).toEqual([{ periodSlotId: "s-7-2", classSectionId: "c1", subjectId: "math", teacherId: "t2" }]);
    expect(calls.indexOf("POST /api/v1/timetables/tt/conflicts")).toBeLessThan(calls.indexOf("POST /api/v1/timetables/tt/entries"));
  });

  it("shows a clash and saves nothing", async () => {
    const server = timetableServer([{ kind: "TEACHER", severity: "ERROR", periodSlotId: "s-1-1", resourceId: "t1", existingEntryId: "other", message: "busy" }]);
    renderApp("/timetable", meWith(["*"]), server.handler);
    const user = userEvent.setup();
    const grid = await screen.findByRole("grid");
    await user.selectOptions(screen.getByLabelText("المادة"), "math");
    await user.selectOptions(screen.getByLabelText("المعلم"), "t1");
    const first = within(grid).getAllByRole("gridcell")[0]!;
    first.focus();
    // RTL: the left arrow moves to the next day (Monday).
    fireEvent.keyDown(first, { key: "ArrowLeft" });
    fireEvent.keyDown(document.activeElement!, { key: "Enter" });
    const list = await screen.findByRole("list", { name: "التعارضات" });
    expect(list.textContent).toBe("المعلم لديه حصة أخرى في هذا الوقت — أ. سلمى");
    expect(server.posted).toEqual([]);
  });

  it("takes attendance with one idempotency key per attempt", async () => {
    let posted: { body: { records: { studentId: string; status: string }[] }; key: string | null } | null = null;
    renderApp("/attendance", meWith(["*"]), async (req, url) => {
      if (url.pathname === "/api/v1/classes/c1/students") {
        return json([
          { id: "s1", fullName: { ar: "يوسف" }, status: "ACTIVE" },
          { id: "s2", fullName: { ar: "مريم" }, status: "ACTIVE" },
        ]);
      }
      if (url.pathname === "/api/v1/attendance/sessions" && req.method === "GET") return json([]);
      if (url.pathname === "/api/v1/attendance/sessions" && req.method === "POST") {
        posted = { body: await req.json(), key: req.headers.get("Idempotency-Key") };
        return json({ ...posted.body, id: "x", submittedAt: new Date().toISOString() }, 201);
      }
      return common(url);
    });
    const user = userEvent.setup();
    const row = await screen.findByRole("radiogroup", { name: "مريم" });
    await user.click(within(row).getByRole("radio", { name: "غائب" }));
    expect(screen.getByText("الغياب: 1")).toBeTruthy();
    await user.click(screen.getByRole("button", { name: "حفظ الحضور" }));
    expect(await screen.findByText("تم حفظ الحضور.")).toBeTruthy();
    expect(posted!.key).toMatch(/^[0-9a-f-]{36}$/);
    expect(posted!.body.records.map((r) => [r.studentId, r.status])).toEqual([["s1", "PRESENT"], ["s2", "ABSENT"]]);
  });

  it("shows the week with lessons, cover lessons and holidays", async () => {
    const day = new Date();
    const iso = (h: number) => new Date(Date.UTC(day.getUTCFullYear(), day.getUTCMonth(), day.getUTCDate(), h - 2)).toISOString();
    renderApp("/calendar", meWith(["scheduling:timetable:view"], "teacher"), (_r, url) => {
      if (url.pathname === "/api/v1/calendar/view") {
        expect(url.searchParams.get("ownerType")).toBe("ME");
        return json([
          { kind: "LESSON", title: { ar: "الرياضيات" }, startsAt: iso(8), endsAt: iso(9) },
          { kind: "SUBSTITUTION", title: { ar: "العلوم" }, startsAt: iso(10), endsAt: iso(11) },
        ]);
      }
      return common(url);
    });
    expect(await screen.findByText("الرياضيات")).toBeTruthy();
    expect(screen.getByText("العلوم")).toBeTruthy();
    expect(screen.getByText("حصة احتياط")).toBeTruthy();
    // A teacher sees only their own calendar: no owner picker.
    expect(screen.queryByLabelText("عرض تقويم")).toBeNull();
    await waitFor(() => expect(screen.getAllByText("لا شيء").length).toBe(6));
  });
});
