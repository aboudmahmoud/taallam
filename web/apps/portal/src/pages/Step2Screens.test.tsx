import { afterEach, beforeEach, describe, expect, it } from "vitest";
import { screen, within } from "@testing-library/react";
import userEvent from "@testing-library/user-event";
import i18n from "../i18n";
import { cleanupApp, json, meWith, renderApp } from "../test-utils";

const branch = { id: "b1", code: "MAIN", name: { ar: "الفرع الرئيسي", en: "Main" } };
const year = { id: "y1", branchId: "b1", name: { ar: "2026/2027" }, startsOn: "2026-09-01", endsOn: "2027-06-30", status: "ACTIVE" };
const classes = [
  { id: "c1", gradeNodeId: "g1", academicYearId: "y1", code: "G1-A", name: { ar: "الأول أ", en: "Grade 1 A" }, capacity: 30, enrolledCount: 2 },
  { id: "c2", gradeNodeId: "g1", academicYearId: "y1", code: "G1-B", name: { ar: "الأول ب", en: "Grade 1 B" }, capacity: 30, enrolledCount: 0 },
];
const common = (url: URL) => {
  if (url.pathname === "/api/v1/branches") return json([branch]);
  if (url.pathname === "/api/v1/academic-years") return json([year]);
  if (url.pathname === "/api/v1/classes") return json(classes);
  if (url.pathname === "/api/v1/subjects") return json([]);
  return undefined;
};

describe("step 2 screens", () => {
  beforeEach(async () => {
    sessionStorage.clear();
    await i18n.changeLanguage("ar");
  });
  afterEach(cleanupApp);

  it("shows only the menu entries the role allows", async () => {
    renderApp("/", meWith(["people:student:view", "curriculum:assignment:view"], "teacher"), (_r, url) => common(url));
    const nav = await screen.findByRole("navigation", { name: "القائمة الرئيسية" });
    const links = within(nav).getAllByRole("link").map((a) => a.textContent);
    expect(links).toEqual(["الرئيسية", "الطلاب", "بياناتي الشخصية", "إسناد المواد"]);
  });

  it("a page the role may not open says so instead of failing", async () => {
    renderApp("/imports", meWith(["people:student:view"], "teacher"), (_r, url) => common(url));
    expect(await screen.findByText("ليست لديك صلاحية لعرض هذه الصفحة.")).toBeTruthy();
  });

  it("lists students and searches by name", async () => {
    const { calls } = renderApp("/students", meWith(["*"]), (_r, url) => {
      if (url.pathname === "/api/v1/students") {
        const q = url.searchParams.get("q");
        const all = [
          { id: "s1", studentCode: "26MAIN00001", fullName: { ar: "أحمد علي" }, className: { ar: "الأول أ" }, status: "ACTIVE", hasMedicalAlert: true },
          { id: "s2", studentCode: "26MAIN00002", fullName: { ar: "منى حسن" }, status: "ACTIVE", hasMedicalAlert: false },
        ];
        return json({ items: q ? all.filter((s) => s.fullName.ar.includes(q)) : all, nextCursor: null });
      }
      return common(url);
    });
    const user = userEvent.setup();
    expect(await screen.findByRole("link", { name: "أحمد علي" })).toBeTruthy();
    expect(screen.getByRole("link", { name: "منى حسن" })).toBeTruthy();
    expect(screen.getByTitle("تنبيه طبي")).toBeTruthy();

    await user.type(screen.getByRole("searchbox"), "منى");
    await user.click(screen.getByRole("button", { name: "بحث" }));
    expect(await screen.findByRole("link", { name: "منى حسن" })).toBeTruthy();
    await screen.findByText((_, el) => el?.tagName === "TBODY" && el.children.length === 1);
    expect(calls.some((c) => c.startsWith("GET /api/v1/students") && c.includes("q=%D9%85%D9%86%D9%89"))).toBe(true);
  });

  it("import: validates, shows each invalid row, then commits the valid ones", async () => {
    let committed = false;
    const report = {
      total: 10, valid: 8, invalid: 2, committed: 0, dryRun: true, entity: "STUDENTS",
      rows: [
        { row: 3, status: "INVALID", errors: [{ column: "guardianPhone", code: "invalid-phone", message: "Not a valid mobile number" }] },
        { row: 7, status: "INVALID", errors: [{ column: "birthDate", code: "invalid-date", message: "Invalid date" }] },
      ],
    };
    const { calls } = renderApp("/imports", meWith(["*"]), async (req, url) => {
      if (url.pathname === "/api/v1/files" && req.method === "POST") {
        return json({ fileId: "f1", uploadUrl: "http://localhost:3000/api/v1/files/f1/content", method: "PUT", headers: {} }, 201);
      }
      if (url.pathname === "/api/v1/files/f1/content") return json({ id: "f1", status: "READY" });
      if (url.pathname === "/api/v1/imports" && req.method === "POST") {
        expect(await req.json()).toMatchObject({ entity: "STUDENTS", fileId: "f1", dryRun: true, options: { academicYearId: "y1", branchId: "b1" } });
        return json({ id: "j1", status: "QUEUED", progress: 0 }, 202);
      }
      if (url.pathname === "/api/v1/jobs/j1") return json({ id: "j1", status: "SUCCEEDED", progress: 100 });
      if (url.pathname === "/api/v1/imports/j1/report") return json(report);
      if (url.pathname === "/api/v1/imports/j1/commit") {
        committed = true;
        return json({ id: "j2", status: "QUEUED", progress: 0 }, 202);
      }
      if (url.pathname === "/api/v1/jobs/j2") return json({ id: "j2", status: "SUCCEEDED", progress: 100 });
      if (url.pathname === "/api/v1/imports/j2/report") return json({ ...report, dryRun: false, committed: 8 });
      return common(url);
    });
    const user = userEvent.setup();
    const file = new File(["x"], "students.xlsx", { type: "application/vnd.openxmlformats-officedocument.spreadsheetml.sheet" });
    await user.upload(await screen.findByLabelText("الملف"), file);
    await user.click(screen.getByRole("button", { name: "تحقق" }));

    const errors = await screen.findByRole("table", { name: "الأخطاء" });
    const rows = within(errors).getAllByRole("row").slice(1).map((r) => r.textContent);
    expect(rows).toEqual(["3guardianPhoneرقم هاتف غير صحيح", "7birthDateتاريخ غير صحيح"]);
    expect(committed).toBe(false);

    await user.click(screen.getByRole("button", { name: "اعتماد 8 صفًا" }));
    expect((await screen.findByRole("status")).textContent).toBe("تم حفظ 8 صفًا.");
    expect(committed).toBe(true);
    expect(calls).toContain("PUT /api/v1/files/f1/content");
  });

  it("student profile shows guardians, history and the encrypted-data notice", async () => {
    renderApp("/students/s1", meWith(["*"]), (_r, url) => {
      if (url.pathname === "/api/v1/students/s1") {
        return json({
          id: "s1", branchId: "b1", studentCode: "26MAIN00001", fullName: { ar: "أحمد علي" }, birthDate: "2019-03-04", gender: "MALE", status: "ACTIVE",
          nationalIdMasked: "**********0011", currentEnrollment: { id: "e1", academicYearId: "y1", classSectionId: "c1", status: "ENROLLED", enrolledOn: "2026-09-01" },
          guardians: [{ relation: "FATHER", isPrimary: true, canView: true, guardian: { id: "gd1", fullName: { ar: "علي محمد" }, phone: "+201001234567" } }],
          siblings: [{ id: "s2", fullName: { ar: "منى علي" } }],
        });
      }
      if (url.pathname === "/api/v1/students/s1/enrollments") return json([{ id: "e1", classSectionId: "c1", status: "ENROLLED", enrolledOn: "2026-09-01" }]);
      if (url.pathname === "/api/v1/students/s1/medical") return json({ bloodType: "A+", alertSummary: "حساسية", emergencyContacts: [] });
      return common(url);
    });
    expect(await screen.findByRole("heading", { name: "أحمد علي" })).toBeTruthy();
    expect(screen.getByText("علي محمد")).toBeTruthy();
    expect(screen.getByRole("link", { name: "منى علي" })).toBeTruthy();
    expect(await screen.findByText("بيانات صحية لقاصر: تُحفظ مشفرة ويُسجَّل كل اطلاع عليها.")).toBeTruthy();
    expect(await screen.findByText("A+")).toBeTruthy();
    expect(screen.getAllByText("الأول أ").length).toBeGreaterThan(0);
  });
});
