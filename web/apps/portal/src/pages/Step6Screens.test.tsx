import { afterEach, beforeAll, beforeEach, describe, expect, it } from "vitest";
import { screen, waitFor, within } from "@testing-library/react";
import userEvent from "@testing-library/user-event";
import i18n from "../i18n";
import { docOf, inlineText, keyLabel } from "../lib/exams";
import { toWrite } from "./questions/QuestionBankPage";
import { cleanupApp, json, meWith, renderApp } from "../test-utils";

const subjects = [{ id: "math", code: "MATH", name: { ar: "الرياضيات" }, category: "CORE" }];
const base = (url: URL) => {
  if (url.pathname === "/api/v1/branches") return json([{ id: "b1", code: "MAIN", name: { ar: "الفرع" } }]);
  if (url.pathname === "/api/v1/academic-years") return json([]);
  if (url.pathname === "/api/v1/subjects") return json(subjects);
  return undefined;
};

describe("step 6 question bank", () => {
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

  it("turns $…$ into equations and back, and builds each type's answer", () => {
    const d = docOf("ناتج $\\frac{1}{2}$ + 1");
    expect(d.content![0]!.content!.map((n) => n.type)).toEqual(["text", "mathInline", "text"]);
    expect(inlineText(d)).toBe("ناتج $\\frac{1}{2}$ + 1");
    const draft = {
      subjectId: "math", type: "NUMERIC" as const, difficulty: 2, marks: "٢٫٥", lang: "ar" as const, tags: "كسور، جمع", stem: docOf("نصف ٩"),
      options: [], tf: false, numeric: { value: "٤٫٥", tolerance: "0.01", unit: "" }, lines: "", pairs: [], rubric: [],
    };
    expect(toWrite(draft)).toMatchObject({ defaultMarks: 2.5, tags: ["كسور", "جمع"], answerSpec: { value: 4.5, tolerance: 0.01 }, options: [] });
    expect(toWrite({ ...draft, type: "FILL_BLANK", lines: "القاهرة / مصر\nالنيل" }).answerSpec).toEqual({ blanks: [["القاهرة", "مصر"], ["النيل"]] });
    expect(keyLabel({ number: 1, examQuestionId: "e", type: "MULTIPLE_CHOICE", marks: 2, correct: [0, 2] }, "ar", String)).toBe("أ، ج");
    expect(keyLabel({ number: 2, examQuestionId: "e", type: "NUMERIC", marks: 2, answer: { value: 4, tolerance: 0.5 } }, "en", String)).toBe("4 ± 0.5");
  });

  it("writes a single-choice question with a fixed last option and an equation", async () => {
    let posted: Record<string, unknown> | null = null;
    const handler = async (req: Request, url: URL) => {
      const b = base(url);
      if (b) return b;
      if (url.pathname === "/api/v1/questions" && req.method === "GET") return json({ items: [], nextCursor: null });
      if (url.pathname === "/api/v1/questions" && req.method === "POST") {
        posted = (await req.json()) as Record<string, unknown>;
        return json({ id: "q1", status: "DRAFT", source: "MANUAL", versionNumber: 1, versionId: "v1", canEdit: true, version: 0, ...posted }, 201);
      }
      if (url.pathname === "/api/v1/questions/q1") return json({ id: "q1", status: "DRAFT", source: "MANUAL", versionNumber: 1, versionId: "v1", canEdit: true, version: 0, ...posted });
      return undefined;
    };
    renderApp("/questions", meWith(["questions:question:*"], "teacher"), handler);
    const user = userEvent.setup();
    await user.click(await screen.findByRole("button", { name: "سؤال جديد" }));
    await user.click(await screen.findByRole("button", { name: "معادلة" }));
    await user.type(screen.getByLabelText("المعادلة (LaTeX)"), "\\frac{{1}{{2}+\\frac{{1}{{4}");
    await user.click(screen.getByRole("button", { name: "إدراج" }));
    // The editor takes the focus back on the next animation frame; typing sooner would land in it.
    await waitFor(() => expect(document.activeElement?.className).toContain("rich-editor-area"));
    await user.type(screen.getByLabelText("الاختيار 1"), "$\\frac{{3}{{4}$");
    await user.type(screen.getByLabelText("الاختيار 2"), "$\\frac{{2}{{6}$");
    await user.type(screen.getByLabelText("الاختيار 3"), "1");
    await user.type(screen.getByLabelText("الاختيار 4"), "لا شيء مما سبق");
    const fixed = screen.getAllByLabelText("ثابت");
    await user.click(fixed[3]!);
    await user.click(screen.getByRole("button", { name: "حفظ" }));

    await waitFor(() => expect(posted).not.toBeNull());
    expect(posted!).toMatchObject({ subjectId: "math", type: "SINGLE_CHOICE", difficulty: 3, defaultMarks: 1, lang: "ar" });
    expect(JSON.stringify(posted!.stem)).toContain('"latex":"\\\\frac{1}{2}+\\\\frac{1}{4}"');
    const options = posted!.options as { body: unknown; correct: boolean; fixed: boolean }[];
    expect(options.map((o) => o.correct)).toEqual([true, false, false, false]);
    expect(options.map((o) => o.fixed)).toEqual([false, false, false, true]);
    expect(JSON.stringify(options[0]!.body)).toContain('"type":"mathInline"');
    // The saved question opens with its options and the correct one marked.
    const list = await screen.findByRole("list", { name: "الاختيارات" });
    expect(within(list).getAllByRole("listitem")[0]!.textContent).toContain("صحيح");
  }, 20_000);

  it("validates a Word file, lists problems by question, and imports only a clean file", async () => {
    const reports = [
      { questions: 4, valid: 3, committed: false, createdIds: [], problems: [{ question: 2, code: "invalid-question", message: "Exactly one option is correct", field: "options" }] },
      { questions: 4, valid: 4, committed: false, createdIds: [], problems: [] },
      { questions: 4, valid: 4, committed: true, createdIds: ["a", "b", "c", "d"], problems: [] },
    ];
    const bodies: Record<string, unknown>[] = [];
    let uploads = 0;
    const handler = async (req: Request, url: URL) => {
      const b = base(url);
      if (b) return b;
      if (url.pathname === "/api/v1/questions" && req.method === "GET") return json({ items: [], nextCursor: null });
      if (url.pathname === "/api/v1/files" && req.method === "POST") { uploads++; return json({ fileId: `f${uploads}`, uploadUrl: `http://localhost:3000/api/v1/files/f${uploads}/upload` }, 201); }
      if (url.pathname.endsWith("/upload")) return new Response(null, { status: 204 });
      if (url.pathname === "/api/v1/questions/import/word") { bodies.push((await req.json()) as Record<string, unknown>); return json(reports[bodies.length - 1]); }
      return undefined;
    };
    renderApp("/questions", meWith(["questions:question:*"], "head"), handler);
    const user = userEvent.setup();
    await user.click(await screen.findByRole("button", { name: "استيراد من Word" }));
    const input = screen.getByLabelText("ملف Word (‎.docx‎)");
    await user.upload(input, new File(["PK"], "q.docx", { type: "application/vnd.openxmlformats-officedocument.wordprocessingml.document" }));
    await user.click(screen.getByRole("button", { name: "تحقق" }));
    const problems = await screen.findByRole("table", { name: "المشكلات" });
    expect(within(problems).getAllByRole("row")[1]!.textContent).toContain("السؤال غير مكتمل أو غير صحيح.");
    expect(screen.queryByRole("button", { name: /استيراد \d/ })).toBeNull();

    // A corrected file passes and is imported in one step.
    await user.upload(input, new File(["PK2"], "q2.docx", { type: "application/vnd.openxmlformats-officedocument.wordprocessingml.document" }));
    await user.click(screen.getByRole("button", { name: "تحقق" }));
    await user.click(await screen.findByRole("button", { name: "استيراد 4 سؤال" }));
    expect(await screen.findByText("تم استيراد 4 سؤال.")).toBeTruthy();
    expect(bodies.map((b) => [b.fileId, b.commit])).toEqual([["f1", false], ["f2", false], ["f2", true]]);
    expect(uploads).toBe(2);
  });
});
