import { afterEach, beforeEach, describe, expect, it } from "vitest";
import { screen, waitFor, within } from "@testing-library/react";
import userEvent from "@testing-library/user-event";
import i18n from "../i18n";
import { applyRead, failMessage, lastSeq, mergeMessages, seenBy, type Conversation, type Message } from "../lib/chat";
import { planProblems } from "./support/PlansPage";
import { cleanupApp, FakeSocket, json, meWith, renderApp } from "../test-utils";

const msg = (seq: number, body: string, extra: Partial<Message> = {}): Message =>
  ({ id: `m${seq}`, seq, clientMsgId: `c${seq}`, conversationId: "c1", senderId: "u2", senderName: "أ. منى", kind: "TEXT", body, sentAt: new Date(2026, 0, 1, 10, seq).toISOString(), ...extra });

describe("step 8 helpers", () => {
  it("orders messages by seq, replaces a pending copy with the stored one and keeps failed ones", () => {
    let list = mergeMessages([], [msg(2, "ب"), msg(1, "أ")]);
    list = [...list, { clientMsgId: "mine", body: "جديد", state: "sending" }, { clientMsgId: "lost", body: "x", state: "sending" }];
    list = mergeMessages(list, [msg(3, "جديد", { clientMsgId: "mine", senderId: "u1" }), msg(2, "ب (معدلة)")]);
    list = failMessage(list, "lost", "chat-quiet-hours");
    expect(list.map((m) => m.body)).toEqual(["أ", "ب (معدلة)", "جديد", "x"]);
    expect(list.at(-1)).toMatchObject({ state: "failed", error: "chat-quiet-hours" });
    expect(lastSeq(list)).toBe(3);
  });

  it("applies read receipts and counts who has seen a message, never observers", () => {
    const c: Conversation = { id: "c1", kind: "DIRECT", members: [
      { userId: "u1", role: "MEMBER", lastReadSeq: 3 }, { userId: "u2", role: "MEMBER", lastReadSeq: 1 }, { userId: "sup", role: "OBSERVER", lastReadSeq: 9 },
    ] } as Conversation;
    const mine = msg(3, "x", { senderId: "u1" });
    expect(seenBy(c, mine, "u1")).toBe(0);
    const read = applyRead(applyRead(c, "u2", 3), "u2", 2); // an older receipt never lowers it
    expect(seenBy(read, mine, "u1")).toBe(1);
  });

  it("checks improvement plans before saving", () => {
    expect(planProblems({ startsOn: "2026-02-01", reviewsOn: "2026-01-01", goals: [] })).toEqual(["dates", "goals"]);
    expect(planProblems({ startsOn: "2026-01-01", reviewsOn: "2026-02-01", goals: [{ description: { ar: " " }, status: "OPEN" }] })).toEqual(["description"]);
    expect(planProblems({ startsOn: "2026-01-01", reviewsOn: "2026-01-01", goals: [{ description: { ar: "القراءة" }, status: "OPEN" }] })).toEqual([]);
  });
});

describe("step 8 screens", () => {
  beforeEach(async () => {
    await i18n.changeLanguage("ar");
  });
  afterEach(cleanupApp);

  it("chat: shows conversations, receives live messages, sends over STOMP and shows a policy refusal", async () => {
    const conversation = { id: "c1", kind: "DIRECT", title: { ar: "أ. منى" }, unreadCount: 1, myRole: "MEMBER", lastReadSeq: 1,
      members: [{ userId: "u1", role: "MEMBER", lastReadSeq: 1 }, { userId: "u2", role: "MEMBER", lastReadSeq: 2 }], lastMessage: msg(2, "أهلًا") };
    const { calls } = renderApp("/chat", meWith(["chat:conversation:view", "chat:message:send"], "parent"), (_req, url) => {
      if (url.pathname === "/api/v1/conversations") return json({ items: [conversation] });
      if (url.pathname === "/api/v1/conversations/c1/messages") return json([msg(1, "صباح الخير"), msg(2, "أهلًا")]);
      return undefined;
    });
    await waitFor(() => expect(FakeSocket.last).not.toBeNull());
    const socket = FakeSocket.last!;
    socket.accept();
    expect(await screen.findByText("متصل")).toBeTruthy();
    await userEvent.click(await screen.findByRole("button", { name: /أ\. منى/ }));
    expect(await screen.findByText("صباح الخير")).toBeTruthy();
    // Reading sends a receipt up to the newest message.
    await waitFor(() => expect(socket.sent.some((f) => f.includes("/app/chat.read") && f.includes('"lastReadSeq":2'))).toBe(true));

    socket.deliver("/user/queue/chat", { type: "message", conversationId: "c1", message: msg(3, "هل وصل الواجب؟") });
    const messages = screen.getByRole("list", { name: "الرسائل" });
    expect(await within(messages).findByText("هل وصل الواجب؟")).toBeTruthy();

    await userEvent.type(screen.getByLabelText("اكتب رسالة"), "نعم وصل{Enter}");
    const sent = socket.sent.find((f) => f.includes("/app/chat.send"))!;
    const clientMsgId = JSON.parse(sent.slice(sent.indexOf("\n\n") + 2, -1)).clientMsgId as string;
    expect(await screen.findByText("نعم وصل")).toBeTruthy();
    socket.deliver("/user/queue/errors", { conversationId: "c1", clientMsgId, code: "chat-quiet-hours" });
    expect(await screen.findByText("وقت الهدوء: المراسلة متوقفة الآن.")).toBeTruthy();
    expect(calls.some((c) => c.startsWith("POST /api/v1/conversations/c1/messages"))).toBe(false);
  });

  it("chat: falls back to REST while offline and starts a direct chat from contacts", async () => {
    const created: unknown[] = [];
    renderApp("/chat", meWith(["chat:conversation:view", "chat:message:send"], "parent"), async (req, url) => {
      if (url.pathname === "/api/v1/conversations" && req.method === "GET") return json({ items: [] });
      if (url.pathname === "/api/v1/chat/contacts") return json([
        { userId: "t1", displayName: "أ. منى", roleKeys: ["teacher"], allowedNow: true },
        { userId: "t2", displayName: "أ. سعيد", roleKeys: ["teacher"], allowedNow: false, reason: "chat-outside-hours" },
      ]);
      if (url.pathname === "/api/v1/conversations" && req.method === "POST") {
        created.push(await req.json());
        return json({ id: "c9", kind: "DIRECT", title: { ar: "أ. منى" }, myRole: "MEMBER", members: [] }, 201);
      }
      return undefined;
    });
    expect(await screen.findByText("لا توجد محادثات بعد.")).toBeTruthy();
    await userEvent.click(screen.getByRole("button", { name: "محادثة جديدة" }));
    const contacts = await screen.findByRole("list", { name: "جهات الاتصال" });
    expect(within(contacts).getByText("خارج المواعيد المسموح فيها بالمراسلة.")).toBeTruthy();
    await userEvent.click(within(contacts).getByRole("button", { name: "أ. منى" }));
    await waitFor(() => expect(created).toEqual([{ kind: "DIRECT", memberIds: ["t1"] }]));
  });

  it("notifications: lists them, marks all read and shows the unread bell", async () => {
    const reads: unknown[] = [];
    renderApp("/notifications", meWith([]), async (req, url) => {
      if (url.pathname === "/api/v1/notifications") {
        return json({ unreadCount: 1, items: [
          { id: "n1", category: "SUPPORT", title: "تحديث على تذكرتك", body: "تم حل التذكرة T-2026-000001", deepLink: "/support/tickets/x1", createdAt: "2026-01-01T09:00:00Z" },
          { id: "n2", category: "CHAT", title: "رسالة جديدة", body: "من أ. منى", readAt: "2026-01-01T10:00:00Z", createdAt: "2026-01-01T08:00:00Z" },
        ] });
      }
      if (url.pathname === "/api/v1/notifications/read") {
        reads.push(await req.json());
        return json({ updated: 1 });
      }
      return undefined;
    });
    expect(await screen.findByText("تحديث على تذكرتك")).toBeTruthy();
    expect(await screen.findByLabelText("الإشعارات: 1 غير مقروءة")).toBeTruthy();
    expect(screen.getByRole("link", { name: "فتح" }).getAttribute("href")).toBe("/support/tickets/x1");
    await userEvent.click(screen.getByRole("button", { name: "تعليم الكل كمقروء" }));
    await waitFor(() => expect(reads).toEqual([{ all: true }]));
  });

  it("tickets: a parent raises one; staff see it, take it and add an internal note", async () => {
    const posted: unknown[] = [];
    const ticket = { id: "x1", number: "T-2026-000001", kind: "COMPLAINT", subject: "تأخر الحافلة", body: "الحافلة تتأخر يوميًا", priority: "NORMAL", status: "OPEN",
      raisedBy: "p9", raisedByName: "ولي أمر", slaDueAt: "2026-01-04T09:00:00Z", overdue: true, version: 2, comments: [{ id: "k1", authorName: "ولي أمر", body: "أرجو الاهتمام", internal: false, createdAt: "2026-01-01T09:00:00Z" }] };
    renderApp("/support/tickets", meWith(["support:ticket:view", "support:ticket:update", "support:ticket:comment"], "supervisor"), async (req, url) => {
      if (url.pathname === "/api/v1/tickets") return json({ items: [ticket] });
      if (url.pathname === "/api/v1/tickets/x1" && req.method === "GET") return json(ticket);
      if (url.pathname === "/api/v1/tickets/x1" && req.method === "PATCH") {
        posted.push({ ifMatch: req.headers.get("If-Match"), body: await req.json() });
        return json({ ...ticket, assigneeId: "u1", assigneeName: "سارة" });
      }
      if (url.pathname === "/api/v1/tickets/x1/comments") {
        posted.push(await req.json());
        return json({ id: "k2" }, 201);
      }
      return undefined;
    });
    const table = await screen.findByRole("table", { name: "الشكاوى والطلبات" });
    expect(within(table).getByText("متأخرة")).toBeTruthy();
    await userEvent.click(within(table).getByRole("button", { name: "T-2026-000001" }));
    expect(await screen.findByText("الحافلة تتأخر يوميًا")).toBeTruthy();
    await userEvent.click(screen.getByRole("button", { name: "إسنادها إليّ" }));
    await userEvent.type(screen.getByLabelText("إضافة تعليق"), "تم التواصل مع المورد");
    await userEvent.click(screen.getByRole("checkbox"));
    await userEvent.click(screen.getByRole("button", { name: "إضافة تعليق" }));
    await waitFor(() => expect(posted).toEqual([
      { ifMatch: '"2"', body: { assigneeId: "u1" } },
      { body: "تم التواصل مع المورد", internal: true },
    ]));
  });
});
