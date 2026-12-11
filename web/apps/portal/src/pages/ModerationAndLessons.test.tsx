import { afterEach, beforeEach, describe, expect, it } from "vitest";
import { screen, waitFor, within } from "@testing-library/react";
import userEvent from "@testing-library/user-event";
import i18n from "../i18n";
import { cleanupApp, json, meWith, renderApp } from "../test-utils";

const report = {
  id: "r1", messageId: "m1", conversationId: "c1", reporterId: "u5", reporterName: "مريم", reason: "INAPPROPRIATE", note: "أسلوب غير لائق", status: "OPEN",
  createdAt: "2026-12-01T10:00:00Z", message: { id: "m1", conversationId: "c1", senderId: "u4", senderName: "آدم", kind: "TEXT", body: "كلام سخيف", sentAt: "2026-12-01T09:59:00Z" },
};

describe("chat moderation", () => {
  beforeEach(async () => { await i18n.changeLanguage("ar"); });
  afterEach(cleanupApp);

  it("shows a reported message and hides it", async () => {
    const sent: unknown[] = [];
    renderApp("/chat-moderation", meWith(["chat:moderation:view"], "supervisor"), async (req, url) => {
      if (url.pathname === "/api/v1/chat/moderation/reports") return json(sent.length ? [] : [report]);
      if (url.pathname === "/api/v1/chat/moderation/reports/r1/decision") { sent.push(await req.json()); return json({ ...report, status: "ACTIONED" }); }
      return undefined;
    });
    const card = await screen.findByRole("region", { name: "بلاغ عن رسالة آدم" });
    expect(within(card).getByText("كلام سخيف")).toBeTruthy();
    expect(within(card).getByText(/أبلغ مريم/)).toBeTruthy();
    // A supervisor decides, but may not copy conversations or change the rules.
    expect(screen.getAllByRole("tab").map((x) => x.textContent)).toEqual(["البلاغات"]);
    expect(within(card).queryByRole("button", { name: "نسخة من المحادثة" })).toBeNull();
    await userEvent.click(within(card).getByRole("button", { name: "إخفاء الرسالة" }));
    expect(await screen.findByText("لا توجد بلاغات تنتظر القرار.")).toBeTruthy();
    expect(sent).toEqual([{ status: "ACTIONED" }]);
  });

  it("copies the reported conversation only with a reason", async () => {
    const sent: Record<string, unknown>[] = [];
    renderApp("/chat-moderation", meWith(["chat:moderation:view", "chat:moderation:export"]), async (req, url) => {
      if (url.pathname === "/api/v1/chat/moderation/reports") return json([report]);
      if (url.pathname === "/api/v1/chat/moderation/exports") { sent.push(await req.json()); return json({ id: "j1", status: "QUEUED" }, 202); }
      if (url.pathname === "/api/v1/jobs/j1") return json({ id: "j1", status: "SUCCEEDED", progress: 100, result: { jsonFileId: "f1", pdfFileId: null, conversations: 1 } });
      return undefined;
    });
    await userEvent.click(await screen.findByRole("button", { name: "نسخة من المحادثة" }));
    const run = screen.getByRole<HTMLButtonElement>("button", { name: "تجهيز النسخة" });
    await userEvent.type(screen.getByLabelText(/سبب الطلب/), "قصير");
    expect(run.disabled).toBe(true);
    await userEvent.type(screen.getByLabelText(/سبب الطلب/), " ثم شكوى ولي الأمر");
    await userEvent.click(run);
    expect(await screen.findByText("النسخة جاهزة. عدد المحادثات: 1")).toBeTruthy();
    expect(screen.getByRole("button", { name: "JSON" })).toBeTruthy();
    expect(screen.queryByRole("button", { name: "PDF" })).toBeNull();
    expect(sent).toEqual([{ reason: "قصير ثم شكوى ولي الأمر", conversationIds: ["c1"] }]);
  });

  it("saves the rules on the version it read and keeps what it did not change", async () => {
    let body: Record<string, unknown> = {};
    let match: string | null = null;
    const policy = {
      enabled: true, retentionDays: 365, quietHours: { from: "22:00", to: "06:00", appliesToRoles: ["student"] }, profanityTerms: ["كلمة"], profanityAction: "BLOCK",
      rules: [{ senderRole: "student", recipientRole: "teacher", allowed: true, supervised: true, directAllowed: true, fromTime: "07:00", toTime: "21:00" }], supervisorRoles: ["supervisor"], version: 3,
    };
    renderApp("/chat-moderation", meWith(["chat:policy:view", "chat:policy:update"]), async (req, url) => {
      if (url.pathname !== "/api/v1/chat/policy") return undefined;
      if (req.method === "GET") return json(policy);
      match = req.headers.get("If-Match");
      body = await req.json();
      return json({ ...policy, ...body, version: 4 });
    });
    await userEvent.type(await screen.findByLabelText("كلمة في كل سطر"), "{Enter}أخرى{Enter}أخرى");
    await userEvent.click(screen.getByLabelText("محادثة خاصة: طالب ← معلّم"));
    await userEvent.click(screen.getByRole("button", { name: "حفظ" }));
    expect(await screen.findByText("حُفظت الضوابط.")).toBeTruthy();
    expect(match).toBe('"3"');
    expect(body).toMatchObject({ profanityTerms: ["كلمة", "أخرى"], supervisorRoles: ["supervisor"], quietHours: policy.quietHours, rules: [{ ...policy.rules[0], directAllowed: false }] });
  });
});

describe("lesson questions", () => {
  beforeEach(async () => { await i18n.changeLanguage("ar"); });
  afterEach(cleanupApp);
  const question = { id: "q1", lessonId: "l1", lessonTitle: { ar: "جمع الكسور" }, body: "كيف نوحّد المقامات؟", status: "OPEN", mine: false, askedByName: null, createdAt: "2026-12-01T10:00:00Z", answers: [] };

  it("a student asks and sees classmates without names", async () => {
    const asked: unknown[] = [];
    renderApp("/lessons/l1/questions", meWith(["support:lesson-question:view", "support:lesson-question:create"], "student"), async (req, url) => {
      if (url.pathname !== "/api/v1/lessons/l1/questions") return undefined;
      if (req.method === "GET") return json([question]);
      asked.push(await req.json());
      return json({ ...question, id: "q2", mine: true }, 201);
    });
    expect(await screen.findByRole("heading", { name: "أسئلة درس «جمع الكسور»" })).toBeTruthy();
    expect(screen.getByText("زميل في الفصل")).toBeTruthy();
    expect(screen.queryByLabelText("الإجابة")).toBeNull();
    await userEvent.type(screen.getByLabelText("اسأل معلمك عن هذا الدرس"), "وما المضاعف؟");
    await userEvent.click(screen.getByRole("button", { name: "إرسال السؤال" }));
    await waitFor(() => expect(asked).toEqual([{ body: "وما المضاعف؟" }]));
  });

  it("a teacher answers", async () => {
    let answered = false;
    renderApp("/lessons/l1/questions", meWith(["support:lesson-question:*"], "teacher"), (_req, url) => {
      if (url.pathname === "/api/v1/lesson-questions/q1/answers") { answered = true; return json(question, 201); }
      if (url.pathname === "/api/v1/lessons/l1/questions") return json([{ ...question, askedByName: "يوسف", ...(answered ? { status: "ANSWERED", answers: [{ id: "a1", authorName: "أ. أحمد", body: "اضربهما", at: "2026-12-01T11:00:00Z" }] } : {}) }]);
      return undefined;
    });
    expect(await screen.findByText("يوسف")).toBeTruthy();
    expect(screen.queryByLabelText("اسأل معلمك عن هذا الدرس")).toBeNull();
    await userEvent.type(screen.getByLabelText("الإجابة"), "اضربهما");
    await userEvent.click(screen.getByRole("button", { name: "إرسال الإجابة" }));
    expect(await screen.findByText(/أ\. أحمد/)).toBeTruthy();
  });
});
