import type { Schemas } from "../api/client";

export type Conversation = Schemas["Conversation"];
export type Message = Schemas["Message"];
export type ChatEvent = Schemas["ChatEvent"];
export type SendAck = Schemas["SendAck"];
export type Contact = Schemas["ChatContact"];

/** A message on screen: stored ones have a seq; ones being sent carry their state. */
export type Shown = Message & { state?: "sending" | "failed"; error?: string };

/** A fresh id for a message being sent; the server returns the first message for a repeated id. */
export function newClientMsgId(): string {
  return typeof crypto !== "undefined" && "randomUUID" in crypto ? crypto.randomUUID() : `m-${Date.now()}-${Math.random().toString(36).slice(2)}`;
}

/**
 * Merges stored messages into the list: one entry per message id, a stored copy replaces the pending one with the same
 * clientMsgId, and stored messages are ordered by seq (the server's order, the same for everyone); pending ones follow.
 */
export function mergeMessages(list: Shown[], incoming: Message[]): Shown[] {
  const byId = new Map<string, Shown>();
  const pending: Shown[] = [];
  for (const m of list) {
    if (m.seq != null && m.id) byId.set(m.id, m);
    else pending.push(m);
  }
  for (const m of incoming) if (m.id) byId.set(m.id, m);
  const stored = [...byId.values()].sort((a, b) => (a.seq ?? 0) - (b.seq ?? 0));
  const storedClientIds = new Set(stored.map((m) => m.clientMsgId));
  return [...stored, ...pending.filter((p) => !storedClientIds.has(p.clientMsgId))];
}

/** Marks a pending message as failed with the server's problem code. */
export function failMessage(list: Shown[], clientMsgId: string, code: string): Shown[] {
  return list.map((m) => (m.clientMsgId === clientMsgId && m.seq == null ? { ...m, state: "failed", error: code } : m));
}

/** The highest seq held, for gap filling after a reconnect (`afterSeq`). */
export function lastSeq(list: Shown[]): number {
  return list.reduce((max, m) => (m.seq != null && m.seq > max ? m.seq : max), 0);
}

/** Applies a read receipt to the members of a conversation. */
export function applyRead(c: Conversation, userId: string, seq: number): Conversation {
  return { ...c, members: (c.members ?? []).map((m) => (m.userId === userId && (m.lastReadSeq ?? 0) < seq ? { ...m, lastReadSeq: seq } : m)) };
}

/** "Seen" for a message of mine in a direct chat: the other member has read up to it. */
export function seenBy(c: Conversation, m: Message, me: string | undefined): number {
  return (c.members ?? []).filter((x) => x.userId !== me && x.userId !== m.senderId && x.role !== "OBSERVER" && (x.lastReadSeq ?? 0) >= (m.seq ?? Infinity)).length;
}

/** Orders the conversation list by last activity, newest first. */
export function sortConversations(list: Conversation[]): Conversation[] {
  const at = (c: Conversation) => (c.lastMessage?.sentAt ? Date.parse(c.lastMessage.sentAt) : 0);
  return [...list].sort((a, b) => at(b) - at(a));
}

/** Policy and moderation problem codes that have their own message. */
export const CHAT_ERRORS = [
  "chat-policy-denied", "chat-direct-not-allowed", "chat-outside-hours", "chat-quiet-hours", "chat-disabled", "chat-blocked",
  "message-blocked", "observer-read-only", "conversation-read-only", "staff-only", "message-too-long", "message-empty",
] as const;
