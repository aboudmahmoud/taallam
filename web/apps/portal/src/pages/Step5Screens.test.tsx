import { afterEach, beforeAll, beforeEach, describe, expect, it } from "vitest";
import { screen, waitFor, within } from "@testing-library/react";
import userEvent from "@testing-library/user-event";
import i18n from "../i18n";
import { cleanupApp, json, meWith, renderApp } from "../test-utils";

const branch = { id: "b1", code: "MAIN", name: { ar: "الفرع الرئيسي", en: "Main" } };
const year = { id: "y1", branchId: "b1", name: { ar: "2026/2027" }, startsOn: "2026-09-01", endsOn: "2027-06-30", status: "ACTIVE" };
const classes = [
  { id: "c1", gradeNodeId: "g1", academicYearId: "y1", code: "G1-A", name: { ar: "الأول أ" }, capacity: 30 },
  { id: "c2", gradeNodeId: "g1", academicYearId: "y1", code: "G1-B", name: { ar: "الأول ب" }, capacity: 30 },
];
const subjects = [{ id: "math", code: "MATH", name: { ar: "الرياضيات", en: "Math" }, category: "CORE" }];
const assignments = [
  { id: "a1", academicYearId: "y1", teacherId: "t1", teacherName: { ar: "أ. هدى" }, subjectId: "math", subjectName: { ar: "الرياضيات" }, classSectionId: "c1", validFrom: "2026-09-01" },
  { id: "a2", academicYearId: "y1", teacherId: "t1", teacherName: { ar: "أ. هدى" }, subjectId: "math", subjectName: { ar: "الرياضيات" }, classSectionId: "c2", validFrom: "2026-09-01" },
];
const terms = [{ id: "term1", name: { ar: "الفصل الأول" }, ordinal: 1, startsOn: "2026-09-01", endsOn: "2027-01-31" }];
const syllabus = {
  id: "sy1", subjectId: "math", gradeNodeId: "g1", academicYearId: "y1", status: "APPROVED", version: 3,
  units: [{ id: "u1", code: "U1", title: { ar: "الأعداد" }, ordinal: 1, lessons: [
    { id: "l1", code: "U1-L1", title: { ar: "العد حتى ١٠" }, ordinal: 1, plannedPeriods: 2, objectives: [] },
    { id: "l2", code: "U1-L2", title: { ar: "الجمع" }, ordinal: 2, plannedPeriods: 1, objectives: [] },
  ] }],
};
const common = (url: URL) => {
  if (url.pathname === "/api/v1/branches") return json([branch]);
  if (url.pathname === "/api/v1/academic-years") return json([year]);
  if (url.pathname === "/api/v1/classes") return json(classes);
  if (url.pathname === "/api/v1/subjects") return json(subjects);
  if (url.pathname === "/api/v1/teaching-assignments") return json(assignments);
  if (url.pathname === "/api/v1/academic-years/y1/terms") return json(terms);
  if (url.pathname === "/api/v1/structure/nodes") return json([{ id: "g1", branchId: "b1", typeId: "t", code: "G1", name: { ar: "الصف الأول" }, children: [] }]);
  return undefined;
};

describe("step 5 teaching screens", () => {
  beforeAll(() => {
    // ProseMirror measures the selection; jsdom has no layout, so give it empty boxes.
    const rect = () => ({ x: 0, y: 0, top: 0, left: 0, right: 0, bottom: 0, width: 0, height: 0, toJSON: () => ({}) }) as DOMRect;
    Range.prototype.getClientRects = () => ({ length: 0, item: () => null, [Symbol.iterator]: [][Symbol.iterator] }) as unknown as DOMRectList;
    Range.prototype.getBoundingClientRect = rect;
    if (!document.elementFromPoint) document.elementFromPoint = () => null;
  });
  beforeEach(async () => {
    sessionStorage.clear();
    await i18n.changeLanguage("ar");
  });
  afterEach(cleanupApp);

  it("shows the plan with coverage and marks a lesson taught with an idempotency key", async () => {
    const posted: { body: Record<string, unknown>; key: string | null }[] = [];
    const handler = async (req: Request, url: URL) => {
      const c = common(url);
      if (c) return c;
      if (url.pathname === "/api/v1/syllabi") return json([{ id: "sy1", subjectId: "math", gradeNodeId: "g1", academicYearId: "y1" }]);
      if (url.pathname === "/api/v1/syllabi/sy1") return json(syllabus);
      if (url.pathname === "/api/v1/teaching-plans") {
        return json([{ id: "p1", syllabusId: "sy1", classSectionId: "c1", subjectId: "math", termId: "term1", status: "DRAFT", version: 1,
          items: [{ lessonId: "l1", weekStart: "2026-09-01", ordinal: 1 }, { lessonId: "l2", weekStart: "2026-09-08", ordinal: 1 }] }]);
      }
      if (url.pathname === "/api/v1/teaching-plans/p1/deliveries" && req.method === "GET") return json([]);
      if (url.pathname === "/api/v1/teaching-plans/p1/deliveries" && req.method === "POST") {
        posted.push({ body: (await req.json()) as Record<string, unknown>, key: req.headers.get("Idempotency-Key") });
        return json({ id: "d1", lessonId: "l1", taughtOn: "2026-09-02" }, 201);
      }
      if (url.pathname === "/api/v1/coverage") {
        return json([{ planId: "p1", classSectionId: "c1", subjectId: "math", teacherId: "t1", plannedToDate: 2, taughtToDate: 0, totalLessons: 2, weeksDelta: -2, status: "BEHIND" }]);
      }
      return undefined;
    };
    renderApp("/teaching", meWith(["curriculum:plan:*", "curriculum:syllabus:view", "curriculum:assignment:view"], "teacher"), handler);
    const user = userEvent.setup();

    const status = await screen.findByRole("status");
    expect(within(status).getByText("متأخر")).toBeTruthy();
    const table = await screen.findByRole("table", { name: "خطة الدروس" });
    const rows = within(table).getAllByRole("row").slice(1);
    expect(rows).toHaveLength(2);
    expect((within(rows[0]!).getByRole("combobox") as HTMLSelectElement).value).toBe("2026-09-01");

    await user.click(within(rows[0]!).getByRole("button", { name: "تم شرحه" }));
    await waitFor(() => expect(posted).toHaveLength(1));
    expect(posted[0]!.body.lessonId).toBe("l1");
    expect(posted[0]!.key).toMatch(/.{8,}/);
  });

  it("lets a teacher write a lesson with an equation and publish it to two classes", async () => {
    let saved: Record<string, unknown> | null = null;
    let published: Record<string, unknown> | null = null;
    const item = () => ({
      id: "k1", title: { ar: "فيثاغورس" }, kind: "DOC", subjectId: "math", body: saved?.body, fileIds: [], ownerTeacherId: "t1",
      currentVersion: 1, publishedVersion: published ? 1 : null, publishedTo: (published?.classIds as string[]) ?? [], canEdit: true, version: 1, attachments: [], shares: [],
    });
    const handler = async (req: Request, url: URL) => {
      const c = common(url);
      if (c) return c;
      if (url.pathname === "/api/v1/content" && req.method === "GET") return json({ items: [], nextCursor: null });
      if (url.pathname === "/api/v1/content" && req.method === "POST") {
        saved = (await req.json()) as Record<string, unknown>;
        return json(item(), 201);
      }
      if (url.pathname === "/api/v1/content/k1" && req.method === "GET") return json(item());
      if (url.pathname === "/api/v1/content/k1/publish") {
        published = (await req.json()) as Record<string, unknown>;
        return json(item());
      }
      return undefined;
    };
    renderApp("/library", meWith(["content:item:*", "curriculum:assignment:view"], "teacher"), handler);
    const user = userEvent.setup();

    await user.click(await screen.findByRole("button", { name: "محتوى جديد" }));
    await user.type(screen.getByLabelText("الاسم بالعربية"), "فيثاغورس");
    await user.click(await screen.findByRole("button", { name: "معادلة" }));
    await user.type(screen.getByLabelText("المعادلة (LaTeX)"), "a^2+b^2=c^2");
    await user.click(screen.getByRole("button", { name: "إدراج" }));
    // The equation is drawn by KaTeX inside the editor.
    await waitFor(() => expect(document.querySelector(".rich-editor .math-inline .katex")).not.toBeNull());
    await user.click(screen.getByRole("button", { name: "حفظ المسودة" }));

    await waitFor(() => expect(saved).not.toBeNull());
    expect(JSON.stringify(saved!.body)).toContain('"type":"mathInline"');
    expect(JSON.stringify(saved!.body)).toContain("a^2+b^2=c^2");
    expect(saved!.subjectId).toBe("math");

    // The saved item opens with the publish panel; both of the teacher's classes are offered.
    const panel = (await screen.findByRole("heading", { name: "النشر للفصول" })).closest("section")!;
    await user.click(within(panel).getByLabelText("الأول أ"));
    await user.click(within(panel).getByLabelText("الأول ب"));
    await user.click(within(panel).getByRole("button", { name: "نشر لفصلين" }));
    await waitFor(() => expect(published).not.toBeNull());
    expect(published!.classIds).toEqual(["c1", "c2"]);
  });

  it("shows a student the published lesson with the rendered equation and no editing", async () => {
    const lesson = {
      id: "k1", title: { ar: "فيثاغورس" }, kind: "DOC", subjectId: "math", ownerTeacherId: "t1", currentVersion: 1, publishedVersion: 1, shownVersion: 1,
      publishedTo: [], canEdit: false, version: 2, visibleFrom: "2026-10-01T06:00:00Z", fileIds: [], attachments: [],
      body: { type: "doc", content: [{ type: "paragraph", content: [{ type: "text", text: "المعادلة: " }, { type: "mathInline", attrs: { latex: "a^2+b^2=c^2" } }] },
        { type: "paragraph", content: [{ type: "text", text: "رابط", marks: [{ type: "link", attrs: { href: "javascript:alert(1)" } }] }] }] },
    };
    const handler = (_req: Request, url: URL) => {
      if (url.pathname === "/api/v1/subjects") return json(subjects);
      if (url.pathname === "/api/v1/content") return json({ items: [{ ...lesson, body: undefined }], nextCursor: null });
      if (url.pathname === "/api/v1/content/k1") return json(lesson);
      return undefined;
    };
    renderApp("/library", meWith(["content:item:view", "homework:item:view"], "student"), handler);
    const user = userEvent.setup();

    expect(screen.queryByRole("button", { name: "محتوى جديد" })).toBeNull();
    await user.click(await screen.findByRole("button", { name: "فيثاغورس" }));
    await screen.findByText("المعادلة:", { exact: false });
    expect(document.querySelector(".rich-doc .katex")).not.toBeNull();
    expect(screen.queryByRole("button", { name: "تعديل" })).toBeNull();
    // An unsafe link is shown as plain text.
    expect(screen.getByText("رابط").closest("a")).toBeNull();
  });

  it("lets a student hand in homework once and shows the grade with the late penalty", async () => {
    const posted: { body: Record<string, unknown>; key: string | null }[] = [];
    let submitted = false;
    const hw = () => ({
      id: "h1", teachingAssignmentId: "a1", subjectId: "math", teacherId: "t1", title: { ar: "تمارين صفحة ١٢" }, dueAt: "2026-12-12T18:00:00Z",
      maxMarks: 10, latePolicy: "ACCEPT_WITH_PENALTY", latePenaltyPctPerDay: 10, allowResubmit: false, targetClassIds: ["c1"], status: "DUE_SOON",
      mySubmissionStatus: submitted ? "GRADED" : "NOT_SUBMITTED", version: 0, fileIds: [], attachments: [],
    });
    const handler = async (req: Request, url: URL) => {
      if (url.pathname === "/api/v1/homework") return json({ items: [hw()], nextCursor: null });
      if (url.pathname === "/api/v1/homework/h1") return json(hw());
      if (url.pathname === "/api/v1/homework/h1/submissions" && req.method === "GET") {
        return json(submitted ? [{ id: "s1", homeworkId: "h1", studentId: "st1", text: "الحل", submittedAt: "2026-12-14T08:00:00Z", late: true, attempt: 1,
          rawMarks: 10, marks: 8, penaltyApplied: 2, status: "GRADED", attachments: [], fileIds: [], version: 1 }] : []);
      }
      if (url.pathname === "/api/v1/homework/h1/submissions" && req.method === "POST") {
        posted.push({ body: (await req.json()) as Record<string, unknown>, key: req.headers.get("Idempotency-Key") });
        submitted = true;
        return json({ id: "s1", status: "SUBMITTED" }, 201);
      }
      return undefined;
    };
    renderApp("/homework", meWith(["homework:item:view", "homework:submission:create", "homework:submission:view"], "student"), handler);
    const user = userEvent.setup();

    const table = await screen.findByRole("table", { name: "الواجبات" });
    expect(within(table).getByText("لم يُسلَّم")).toBeTruthy();
    expect(screen.queryByRole("button", { name: "واجب جديد" })).toBeNull();
    await user.click(within(table).getByRole("button", { name: "تمارين صفحة ١٢" }));
    await user.type(await screen.findByLabelText("الإجابة"), "الحل");
    await user.click(screen.getByRole("button", { name: "تسليم" }));

    await waitFor(() => expect(posted).toHaveLength(1));
    expect(posted[0]!.body).toEqual({ text: "الحل", fileIds: [] });
    expect(posted[0]!.key).toMatch(/.{8,}/);
    const grade = await screen.findByText(/درجتك/);
    expect(grade.textContent).toContain("خصم تأخير 2");
    // Once graded there is no second submission form.
    expect(screen.queryByRole("button", { name: "تسليم" })).toBeNull();
  });

  it("lets a teacher grade a submission", async () => {
    let graded: Record<string, unknown> | null = null;
    const handler = async (req: Request, url: URL) => {
      const c = common(url);
      if (c) return c;
      if (url.pathname === "/api/v1/homework") {
        return json({ items: [{ id: "h1", title: { ar: "تمارين" }, dueAt: "2026-12-12T18:00:00Z", status: "OPEN", submittedCount: 1, maxMarks: 10, latePolicy: "ACCEPT" }], nextCursor: null });
      }
      if (url.pathname === "/api/v1/homework/h1") return json({ id: "h1", title: { ar: "تمارين" }, dueAt: "2026-12-12T18:00:00Z", status: "OPEN", maxMarks: 10, latePolicy: "ACCEPT", latePenaltyPctPerDay: 0 });
      if (url.pathname === "/api/v1/homework/h1/submissions") {
        return json([{ id: "s1", homeworkId: "h1", studentId: "st1", studentName: { ar: "يوسف" }, text: "٤ + ٥ = ٩", submittedAt: "2026-12-10T08:00:00Z", late: false, attempt: 1, status: "SUBMITTED", attachments: [], fileIds: [] }]);
      }
      if (url.pathname === "/api/v1/submissions/s1/grade") {
        graded = (await req.json()) as Record<string, unknown>;
        return json({ id: "s1", status: "GRADED", marks: 9 });
      }
      return undefined;
    };
    renderApp("/homework", meWith(["homework:*", "curriculum:assignment:view"], "teacher"), handler);
    const user = userEvent.setup();

    await user.click(await screen.findByRole("button", { name: "تمارين" }));
    await user.type(await screen.findByLabelText("درجة يوسف"), "9");
    await user.type(screen.getByLabelText("ملاحظات للطالب"), "أحسنت");
    await user.click(screen.getByRole("button", { name: "رصد" }));
    await waitFor(() => expect(graded).not.toBeNull());
    expect(graded!.marks).toBe(9);
    expect(graded!.returnForRevision).toBe(false);
    expect(JSON.stringify(graded!.feedback)).toContain("أحسنت");
  });
});
