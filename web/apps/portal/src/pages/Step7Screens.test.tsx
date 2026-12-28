import { afterEach, beforeEach, describe, expect, it } from "vitest";
import { screen, waitFor, within } from "@testing-library/react";
import userEvent from "@testing-library/user-event";
import i18n from "../i18n";
import { acknowledge, clock, loadJournal, parseMark, pending, record, remainingMs, seedFromPaper, type AttemptPaper } from "../lib/grading";
import { changedMarks } from "./grades/GradebookPage";
import { schemeProblems } from "./grades/ResultsPage";
import { cleanupApp, json, meWith, renderApp } from "../test-utils";

const doc = (text: string) => ({ type: "doc", content: [{ type: "paragraph", content: [{ type: "text", text }] }] });
const now = Date.now();
const paper: AttemptPaper = {
  attemptId: "att1", sittingId: "s1", title: { ar: "امتحان الرياضيات" }, status: "IN_PROGRESS", variantLabel: "A",
  startedAt: new Date(now).toISOString(), deadlineAt: new Date(now + 3_600_000).toISOString(), serverTime: new Date(now).toISOString(), offlineGraceSeconds: 120, maxScore: 3,
  sections: [{
    title: { ar: "القسم الأول" },
    questions: [
      { examQuestionId: "q1", number: 1, type: "SINGLE_CHOICE", marks: 1, stem: doc("كم يساوي ٢ + ٢؟"), options: [{ key: "0", body: doc("٣") }, { key: "1", body: doc("٤") }] },
      { examQuestionId: "q2", number: 2, type: "ESSAY", marks: 2, stem: doc("اشرح جمع الكسور"), savedResponse: { text: "قديم" }, savedSeq: 4 },
    ],
  }],
};

describe("step 7 helpers", () => {
  beforeEach(() => localStorage.clear());

  it("keeps the newest answer per question and resumes above the server's sequence", () => {
    let j = seedFromPaper(loadJournal("att1"), paper);
    expect(j.seq).toBe(4);
    expect(pending(j)).toEqual([]); // the server already holds q2 at 4
    j = record(j, "q1", { keys: ["0"] });
    j = record(j, "q1", { keys: ["1"] });
    j = record(j, "q2", { text: "جديد" });
    expect(pending(j).map((p) => [p.examQuestionId, p.clientSeq])).toEqual([["q1", 6], ["q2", 7]]);
    j = acknowledge(j, { q1: 6 });
    j = acknowledge(j, { q1: 5 }); // an older acknowledgement never lowers it
    expect(pending(j).map((p) => p.examQuestionId)).toEqual(["q2"]);
  });

  it("reads Arabic digits, counts down on the server's clock and validates the grid and schemes", () => {
    expect(parseMark("١٧٫٥")).toBe(17.5);
    expect(parseMark("12,25")).toBe(12.25);
    expect(parseMark("abc")).toBeNull();
    expect(remainingMs(new Date(now + 60_000).toISOString(), 30_000, now)).toBe(30_000); // the device clock is 30 s behind
    expect(clock(61_000)).toBe("1:01");
    const rows = [
      { markId: "m1", student: { id: "st1", fullName: { ar: "أحمد" } }, value: 7, special: null, comment: null, version: 3 },
      { markId: "m2", student: { id: "st2", fullName: { ar: "مريم" } }, value: 9, special: null, comment: null, version: 1 },
    ] as never[];
    expect(changedMarks(rows, { st1: { value: "٧", special: "", comment: "" }, st2: { value: "", special: "ABS", comment: "" } }))
      .toEqual([{ studentId: "st2", value: null, special: "ABS", comment: undefined, baseVersion: 1 }]);
    expect(changedMarks(rows, { st1: { value: "سبعة", special: "", comment: "" } })).toEqual({ invalid: ["st1"] });
    const scheme = { academicYearId: "y", scaleKind: "PERCENT" as const, categories: [{ key: "MONTHLY" as const, name: { ar: "x" }, weight: 60, aggregation: "AVERAGE" as const }] };
    expect(schemeProblems(scheme)).toEqual(["weights"]);
    expect(schemeProblems({ ...scheme, categories: [...scheme.categories, { ...scheme.categories[0]!, weight: 40 }] })).toEqual(["duplicate"]);
  });
});

describe("step 7 screens", () => {
  beforeEach(async () => {
    sessionStorage.clear();
    localStorage.clear();
    await i18n.changeLanguage("ar");
  });
  afterEach(cleanupApp);

  it("lets a student take an online exam: answers are journalled and sent on submit with the device id", async () => {
    let submitted: { body: unknown; device: string | null } | null = null;
    const handler = async (req: Request, url: URL) => {
      if (url.pathname === "/api/v1/me/exams") {
        return json([{ id: "s1", title: { ar: "امتحان الرياضيات" }, windowStart: new Date(now - 60_000).toISOString(), windowEnd: new Date(now + 7_200_000).toISOString(), durationMinutes: 60, myAttemptStatus: "NOT_STARTED" }]);
      }
      if (url.pathname === "/api/v1/sittings/s1/attempts" && req.method === "POST") return json(paper, 201);
      if (url.pathname === "/api/v1/attempts/att1/submit") {
        submitted = { body: await req.json(), device: req.headers.get("X-Device-Id") };
        return json({ attemptId: "att1", studentId: "st", status: "SUBMITTED", answered: 2, total: 2, integrityFlags: 0 });
      }
      return undefined;
    };
    renderApp("/online-exams", meWith(["exams:attempt:take"], "student"), handler);
    const user = userEvent.setup();
    await user.click(await screen.findByRole("button", { name: "ابدأ الامتحان" }));
    expect((await screen.findByRole("timer")).textContent).toMatch(/^(59:5\d|1:00:00)$/);
    await user.click(screen.getByRole("radio", { name: /٤/ }));
    expect(JSON.parse(localStorage.getItem("taallam.journal.att1")!).entries.q1.response).toEqual({ keys: ["1"] });
    await user.click(screen.getByRole("button", { name: "التالي" }));
    expect((screen.getByRole("textbox", { name: "الإجابة" }) as HTMLTextAreaElement).value).toBe("قديم"); // resumed from the server
    await user.clear(screen.getByRole("textbox", { name: "الإجابة" }));
    await user.type(screen.getByRole("textbox", { name: "الإجابة" }), "نوحد المقامات");
    await user.click(screen.getByRole("button", { name: "إنهاء الامتحان" }));
    expect(screen.getByRole("alertdialog").textContent).toContain("أجبت عن 2 من 2");
    await user.click(screen.getByRole("button", { name: "تسليم" }));
    expect(await screen.findByText("تم التسليم")).toBeTruthy();
    const s = submitted as unknown as { body: { examQuestionId: string; response: unknown }[]; device: string };
    expect(s.device).toMatch(/^web-/);
    expect(s.body.map((b) => b.examQuestionId)).toEqual(["q1", "q2"]);
    expect(s.body[1]!.response).toEqual({ text: "نوحد المقامات" });
    expect(localStorage.getItem("taallam.journal.att1")).toBeNull(); // cleared once the server has it
  });

  it("flags a mark above the maximum and saves only changed rows with the sheet's version", async () => {
    let saved: { body: unknown; ifMatch: string | null } | null = null;
    const sheet = {
      assessment: { id: "as1", teachingAssignmentId: "ta", categoryKey: "QUIZ", gradingPeriodId: "gp", title: { ar: "اختبار قصير" }, maxMarks: 10, batchStatus: "DRAFT" },
      status: "DRAFT", etag: "\"5\"", stats: {},
      rows: [
        { markId: "m1", student: { id: "st1", fullName: { ar: "أحمد علي" } }, value: 7, special: null, comment: null, version: 2 },
        { markId: null, student: { id: "st2", fullName: { ar: "مريم حسن" } }, value: null, special: null, comment: null, version: null },
      ],
    };
    const handler = async (req: Request, url: URL) => {
      if (url.pathname === "/api/v1/assessments" && req.method === "GET") return json([sheet.assessment]);
      if (url.pathname === "/api/v1/assessments/as1/marks" && req.method === "GET") return json(sheet);
      if (url.pathname === "/api/v1/assessments/as1/marks" && req.method === "PUT") {
        saved = { body: await req.json(), ifMatch: req.headers.get("If-Match") };
        return json({ ...sheet, etag: "\"6\"" });
      }
      if (url.pathname === "/api/v1/assessments/as1/workflow") return json([]);
      if (url.pathname === "/api/v1/mark-amendments") return json([]);
      return undefined;
    };
    renderApp("/grades", meWith(["grading:assessment:view", "grading:mark:*"], "teacher"), handler);
    const user = userEvent.setup();
    await user.click(await screen.findByRole("button", { name: "اختبار قصير" }));
    const second = await screen.findByLabelText("درجة مريم حسن");
    await user.type(second, "١٢");
    expect(second.getAttribute("aria-invalid")).toBe("true");
    await user.clear(second);
    await user.type(second, "٩٫٥");
    await user.click(screen.getByRole("button", { name: "حفظ" }));
    await waitFor(() => expect(saved).not.toBeNull());
    expect(saved!.ifMatch).toBe("\"5\"");
    expect(saved!.body).toEqual([{ studentId: "st2", value: 9.5, special: null }]);
  });

  it("lets a parent appeal an exam result", async () => {
    let filed: unknown = null;
    const handler = async (req: Request, url: URL) => {
      if (url.pathname === "/api/v1/subjects") return json([{ id: "math", code: "MATH", name: { ar: "الرياضيات" }, category: "CORE" }]);
      if (url.pathname === "/api/v1/students") return json({ items: [{ id: "st1", code: "S1", fullName: { ar: "ياسين" } }] });
      if (url.pathname === "/api/v1/results") {
        expect(url.searchParams.get("studentId")).toBe("st1");
        return json([{ studentId: "st1", subjectId: "math", classId: "c", periodKind: "EXAM", periodRef: "as1", title: { ar: "اختبار الكسور" }, status: "COMPLETE", percent: 70, earned: 14, possible: 20, classRank: 2, classSize: 30, classAverage: 65, categoryBreakdown: [], published: true }]);
      }
      if (url.pathname === "/api/v1/appeals" && req.method === "POST") {
        filed = await req.json();
        return json({ id: "ap1", status: "AWAITING_PAYMENT", fee: { amountMinor: 5000, currency: "EGP" } }, 201);
      }
      return undefined;
    };
    renderApp("/results", meWith(["grading:result:view", "grading:appeal:create", "grading:appeal:view"], "parent"), handler);
    const user = userEvent.setup();
    await user.click(await screen.findByRole("button", { name: "الاختبارات" }));
    const table = await screen.findByRole("table", { name: "النتائج" });
    expect(within(table).getByText("اختبار الكسور")).toBeTruthy();
    expect(within(table).getByText("2 / 30")).toBeTruthy();
    await user.click(within(table).getByRole("button", { name: "تظلّم" }));
    await user.type(screen.getByLabelText("سبب التظلم"), "أرجو مراجعة إجابة السؤال الثالث");
    await user.click(screen.getByRole("button", { name: "إرسال التظلم" }));
    expect((await screen.findByRole("status")).textContent).toContain("50.00");
    expect(filed).toEqual({ assessmentId: "as1", studentId: "st1", reason: "أرجو مراجعة إجابة السؤال الثالث" });
  });
});
