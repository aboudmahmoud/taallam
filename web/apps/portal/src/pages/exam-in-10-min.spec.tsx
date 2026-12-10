import { afterEach, beforeAll, beforeEach, describe, expect, it, vi } from "vitest";
import { screen, waitFor, within } from "@testing-library/react";
import userEvent from "@testing-library/user-event";
import i18n from "../i18n";
import { cleanupApp, json, meWith, renderApp } from "../test-utils";

/**
 * AT-6.3 "exam in 10 minutes": in one scripted session a teacher builds an exam from a blueprint and submits it, the
 * head of department approves it, checks the variants' answer keys and prints the paper (job → download). The server
 * is a stateful fake that follows the contract (statuses, If-Match versions, jobs).
 */
const branch = { id: "b1", code: "MAIN", name: { ar: "الفرع الرئيسي" } };
const year = { id: "y1", branchId: "b1", name: { ar: "2026/2027" }, startsOn: "2026-09-01", endsOn: "2027-06-30", status: "ACTIVE" };
const subjects = [{ id: "math", code: "MATH", name: { ar: "الرياضيات" }, category: "CORE" }];
const classes = [{ id: "c1", gradeNodeId: "g1", academicYearId: "y1", code: "G1-A", name: { ar: "الأول أ" }, capacity: 30 }];
const assignments = [{ id: "a1", academicYearId: "y1", teacherId: "t1", teacherName: { ar: "أ. سارة" }, subjectId: "math", subjectName: { ar: "الرياضيات" }, classSectionId: "c1", validFrom: "2026-09-01" }];

const doc = (text: string) => ({ type: "doc", content: [{ type: "paragraph", content: [{ type: "text", text }] }] });
const bank = [1, 2, 3].map((i) => ({
  id: `eq${i}`, questionId: `q${i}`, questionVersionId: `v${i}`, versionNumber: 1, latestVersionNumber: 1, type: "SINGLE_CHOICE", marks: 2, ordinal: i, difficulty: 2,
  stem: doc(`ناتج ${i} + ${i} يساوي`), options: [{ body: doc(`${i * 2}`), correct: true }, { body: doc(`${i * 2 + 1}`) }, { body: doc(`${i}`) }],
}));

function fakeServer() {
  const state = {
    exam: null as null | Record<string, unknown>,
    requests: [] as { method: string; path: string; body?: Record<string, unknown>; ifMatch: string | null }[],
    jobPolls: 0,
  };
  const view = (role: "teacher" | "head") => {
    const e = state.exam!;
    const status = e.status as string;
    return { ...e, canEdit: role === "teacher" && status === "DRAFT", canApprove: role === "head", canPrint: role === "head" || status === "APPROVED" };
  };
  const bump = (patch: Record<string, unknown>) => { state.exam = { ...state.exam!, ...patch, version: (state.exam!.version as number) + 1 }; };
  const handler = (role: "teacher" | "head") => async (req: Request, url: URL) => {
    const body = req.method === "GET" ? undefined : ((await req.clone().json().catch(() => undefined)) as Record<string, unknown> | undefined);
    state.requests.push({ method: req.method, path: url.pathname, body, ifMatch: req.headers.get("If-Match") });
    const p = url.pathname;
    if (p === "/api/v1/branches") return json([branch]);
    if (p === "/api/v1/academic-years") return json([year]);
    if (p === "/api/v1/classes") return json(classes);
    if (p === "/api/v1/subjects") return json(subjects);
    if (p === "/api/v1/teaching-assignments") return json(role === "teacher" ? assignments : []);
    if (p === "/api/v1/academic-years/y1/terms") return json([]);
    if (p === "/api/v1/structure/nodes") return json([{ id: "g1", branchId: "b1", typeId: "t", code: "G1", name: { ar: "الصف الأول" }, children: [] }]);
    if (p === "/api/v1/exams" && req.method === "GET") return json({ items: state.exam ? [{ ...view(role), sections: null }] : [], nextCursor: null });
    if (p === "/api/v1/exams" && req.method === "POST") {
      state.exam = {
        id: "x1", ...body, branchId: "b1", totalMarks: 0, questionCount: 0, mode: "PAPER", lang: "ar", status: "DRAFT", isTemplate: false,
        shuffleQuestions: true, shuffleOptions: true, variantCount: body!.variantCount ?? 1, sections: [], version: 0,
      };
      return json(view(role), 201);
    }
    if (p === "/api/v1/exams/x1" && req.method === "GET") return json(view(role));
    if (p === "/api/v1/exams/x1/blueprint") {
      const count = ((body!.rules as { count: number }[])[0]!).count;
      bump({ sections: [{ id: "s1", title: { ar: "اختر الإجابة الصحيحة" }, ordinal: 1, questions: bank.slice(0, count) }], questionCount: count, totalMarks: count * 2 });
      return json(view(role));
    }
    if (p === "/api/v1/exams/x1/review") {
      if (req.headers.get("If-Match") !== `"${String(state.exam!.version)}"`) return json({ status: 412, code: "version-mismatch" }, 412);
      const next = { SUBMIT: "SUBMITTED", APPROVE: "APPROVED", RETURN: "DRAFT", ARCHIVE: "ARCHIVED" }[body!.action as string]!;
      bump({ status: next });
      return json(view(role));
    }
    if (p === "/api/v1/exams/x1/variants") {
      // Variant B prints the options of question 1 as (3rd, 1st, 2nd): the correct answer is printed second (ب).
      return json(["A", "B"].map((label) => ({
        label, seed: 7, frozen: true,
        questions: bank.map((q, i) => ({ examQuestionId: q.id, number: i + 1, options: label === "A" ? [0, 1, 2] : [2, 0, 1] })),
        answerKey: bank.map((q, i) => ({ number: i + 1, examQuestionId: q.id, type: "SINGLE_CHOICE", marks: 2, correct: [label === "A" ? 0 : 1] })),
      })));
    }
    if (p === "/api/v1/exams/x1/print") return json({ id: "j1", kind: "assessment.print", status: "RUNNING", progress: 10 }, 202);
    if (p === "/api/v1/jobs/j1") {
      state.jobPolls++;
      return json({ id: "j1", kind: "assessment.print", status: "SUCCEEDED", progress: 100, resultFileId: "f1" });
    }
    if (p === "/api/v1/files/f1") return json({ id: "f1", fileName: "exam.pdf", mime: "application/pdf", status: "READY", downloadUrl: "http://localhost:3000/api/v1/files/f1/content?t=x&exp=9&sig=s" });
    if (p === "/api/v1/files/f1/content") return new Response(new Blob(["%PDF-1.7"]), { status: 200, headers: { "Content-Type": "application/pdf", "Content-Disposition": 'attachment; filename="exam-A.pdf"' } });
    return undefined;
  };
  return { state, handler };
}

describe("AT-6.3 exam in 10 minutes", () => {
  beforeAll(() => {
    const rect = () => ({ x: 0, y: 0, top: 0, left: 0, right: 0, bottom: 0, width: 0, height: 0, toJSON: () => ({}) }) as DOMRect;
    Range.prototype.getClientRects = () => ({ length: 0, item: () => null, [Symbol.iterator]: [][Symbol.iterator] }) as unknown as DOMRectList;
    Range.prototype.getBoundingClientRect = rect;
  });
  beforeEach(async () => {
    sessionStorage.clear();
    await i18n.changeLanguage("ar");
  });
  afterEach(cleanupApp);

  it("blueprint → submit → approve → variants → print", async () => {
    const server = fakeServer();
    const user = userEvent.setup();

    // ── The teacher builds the exam from a blueprint and submits it.
    const teacher = renderApp("/exams", meWith(["exams:exam:view", "exams:exam:create", "exams:exam:update", "questions:question:view", "curriculum:assignment:view"], "teacher"), server.handler("teacher"));
    await user.click(await screen.findByRole("button", { name: "امتحان جديد" }));
    await user.type(screen.getByLabelText("الاسم بالعربية"), "امتحان الشهر الأول");
    await waitFor(() => expect((screen.getByLabelText("الصف") as HTMLSelectElement).value).toBe("g1"));
    await user.selectOptions(screen.getByLabelText("عدد النماذج"), "2");
    await user.click(screen.getByRole("button", { name: "حفظ" }));
    const created = server.state.requests.find((r) => r.method === "POST" && r.path === "/api/v1/exams")!;
    expect(created.body).toMatchObject({ subjectId: "math", gradeNodeId: "g1", academicYearId: "y1", variantCount: 2, title: { ar: "امتحان الشهر الأول" } });

    await user.click(await screen.findByRole("tab", { name: "جدول المواصفات" }));
    const rules = screen.getByRole("table", { name: "قواعد المواصفات" });
    const count = within(rules).getByLabelText("العدد");
    await user.clear(count);
    await user.type(count, "3");
    await user.click(screen.getByRole("button", { name: "إنشاء الامتحان من البنك" }));
    // Back on the builder with the three drawn questions and their marks.
    expect(await screen.findByText("الدرجة الكلية: 6")).toBeTruthy();
    expect(screen.getAllByText(/ناتج \d \+ \d يساوي/)).toHaveLength(3);
    const blueprint = server.state.requests.find((r) => r.path.endsWith("/blueprint"))!;
    expect(blueprint.body).toEqual({ rules: [{ type: "SINGLE_CHOICE", count: 3 }] });
    expect(blueprint.ifMatch).toBe('"0"');

    await user.click(screen.getByRole("button", { name: "إرسال للاعتماد" }));
    expect(await screen.findByText("بانتظار الاعتماد")).toBeTruthy();
    // A teacher has no approve button.
    expect(screen.queryByRole("button", { name: "اعتماد" })).toBeNull();
    teacher.unmount();
    cleanupApp();

    // ── The head of department approves, checks variant B's key and prints.
    const created_ = vi.fn(() => "blob:exam");
    vi.stubGlobal("URL", Object.assign(URL, { createObjectURL: created_, revokeObjectURL: vi.fn() }));
    const head = renderApp("/exams", meWith(["exams:exam:*", "questions:question:*", "curriculum:assignment:view"], "head"), server.handler("head"));
    await user.click(await screen.findByRole("button", { name: "امتحان الشهر الأول" }));
    await user.click(await screen.findByRole("button", { name: "اعتماد" }));
    expect(await screen.findByText("معتمد")).toBeTruthy();
    expect(server.state.requests.filter((r) => r.path.endsWith("/review")).map((r) => r.body!.action)).toEqual(["SUBMIT", "APPROVE"]);

    await user.click(screen.getByRole("tab", { name: "النماذج ونموذج الإجابة" }));
    await user.click(await screen.findByRole("tab", { name: "النموذج B" }));
    const key = await screen.findByRole("table", { name: "نموذج الإجابة" });
    expect(within(key).getAllByRole("row")[1]!.textContent).toContain("ب");
    // The printed order of variant B puts the correct option (2) second.
    const paper = screen.getByRole("list", { name: "النموذج B" });
    const firstOptions = within(paper).getAllByRole("list", { name: "الاختيارات" })[0]!;
    expect(within(firstOptions).getAllByRole("listitem").map((li) => li.textContent?.replace(/\s+/g, ""))).toEqual(["أ)1", "ب)2", "ج)3"]);

    await user.click(screen.getByRole("tab", { name: "الطباعة" }));
    await user.click(screen.getByRole("button", { name: "طباعة" }));
    expect(await screen.findByText("تم إنشاء الملف وتنزيله.", { exact: false })).toBeTruthy();
    await waitFor(() => expect(created_).toHaveBeenCalledTimes(1));
    const print = server.state.requests.find((r) => r.path.endsWith("/print"))!;
    expect(print.body).toMatchObject({ document: "EXAM", format: "PDF", variants: [] });
    expect(head.calls).toContain("GET /api/v1/files/f1/content?t=x&exp=9&sig=s");
  }, 20_000);
});
