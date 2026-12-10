import { useEffect, useMemo, useRef, useState } from "react";
import { useTranslation } from "react-i18next";
import { useMutation, useQuery, useQueryClient } from "@tanstack/react-query";
import { api, ApiError, unwrap } from "../../api/client";
import { useAuth } from "../../auth/AuthProvider";
import { localized } from "../../i18n";
import { pickYear, useClasses, useYears } from "../../lib/academic";
import {
  applyRead, failMessage, lastSeq, mergeMessages, newClientMsgId, seenBy, sortConversations,
  type Contact, type Conversation, type Message, type Shown,
} from "../../lib/chat";
import { useChatEvents, useChatSocket } from "../../lib/chatSocket";
import { ErrorText, QueryState, useBranch } from "../../components/ui";
import { formatTime } from "../../lib/time";

const STAFF = ["owner", "branch-manager", "supervisor", "department-head", "teacher", "accountant", "registrar"];

/** Chat (M23): my conversations, live messages over STOMP with REST fallback, read receipts and typing. */
export function ChatPage() {
  const { t } = useTranslation();
  const qc = useQueryClient();
  const { me } = useAuth();
  const socket = useChatSocket();
  const [open, setOpen] = useState<string | null>(null);
  const [creating, setCreating] = useState(false);
  const [typing, setTyping] = useState<Record<string, { name: string; until: number }>>({});
  const list = useQuery({
    queryKey: ["conversations"],
    queryFn: async () => unwrap(await api.GET("/api/v1/conversations", { params: { query: { limit: 200 } } })).items ?? [],
  });

  useChatEvents({
    onEvent: (e) => {
      const cid = e.conversationId!;
      if ((e.type === "message" || e.type === "update") && e.message) {
        qc.setQueryData<Shown[]>(["messages", cid], (old) => (old ? mergeMessages(old, [e.message!]) : old));
        if (e.type === "message") {
          qc.setQueryData<Conversation[]>(["conversations"], (old) => {
            if (!old?.some((c) => c.id === cid)) {
              void qc.invalidateQueries({ queryKey: ["conversations"] });
              return old;
            }
            return old.map((c) => (c.id === cid ? {
              ...c, lastMessage: e.message,
              unreadCount: e.message!.senderId === me?.user.id || cid === open ? c.unreadCount : (c.unreadCount ?? 0) + 1,
            } : c));
          });
          setTyping((x) => { const { [cid]: _, ...rest } = x; return rest; });
        }
      } else if (e.type === "read" && e.userId && e.seq != null) {
        qc.setQueryData<Conversation[]>(["conversations"], (old) => old?.map((c) => (c.id === cid ? applyRead(c, e.userId!, e.seq!) : c)));
      } else if (e.type === "typing" && e.userId !== me?.user.id) {
        setTyping((x) => ({ ...x, [cid]: { name: e.displayName ?? "", until: Date.now() + 4000 } }));
      } else if (e.type === "conversation") {
        void qc.invalidateQueries({ queryKey: ["conversations"] });
      }
    },
    onError: (a) => {
      if (a.conversationId && a.clientMsgId) qc.setQueryData<Shown[]>(["messages", a.conversationId], (old) => (old ? failMessage(old, a.clientMsgId!, a.code ?? "unknown") : old));
    },
    // After a reconnect, fetch what was missed while offline.
    onReconnect: () => {
      void qc.invalidateQueries({ queryKey: ["conversations"] });
      if (open) void qc.invalidateQueries({ queryKey: ["messages", open] });
    },
  });

  useEffect(() => {
    const id = setInterval(() => setTyping((x) => Object.fromEntries(Object.entries(x).filter(([, v]) => v.until > Date.now()))), 1000);
    return () => clearInterval(id);
  }, []);

  const conversations = sortConversations(list.data ?? []);
  const current = conversations.find((c) => c.id === open);
  return (
    <>
      <div className="page-head">
        <h1>{t("chat.title")}</h1>
        <span className={`badge socket-${socket.status}`} aria-live="polite">{t(`chat.status.${socket.status}`)}</span>
      </div>
      <div className="chat-layout">
        <section className="card chat-list" aria-label={t("chat.conversations")}>
          <button onClick={() => { setCreating(true); setOpen(null); }}>{t("chat.new")}</button>
          <QueryState query={list}>
            {conversations.length === 0 ? <p className="muted">{t("chat.none")}</p> : (
              <ul className="plain">
                {conversations.map((c) => (
                  <li key={c.id}>
                    <button className={`link conversation${c.id === open ? " active" : ""}`} onClick={() => { setOpen(c.id!); setCreating(false); }}>
                      <strong>{localized(c.title, "ar") || t(`chat.kind.${c.kind}`)}</strong>
                      {c.supervised && <span className="badge">{t("chat.supervised")}</span>}
                      {(c.unreadCount ?? 0) > 0 && <span className="badge unread" aria-label={t("chat.unread", { count: c.unreadCount })}>{c.unreadCount}</span>}
                      <br />
                      <span className="muted">{typing[c.id!] ? t("chat.typing", { name: typing[c.id!]!.name }) : preview(c.lastMessage, t)}</span>
                    </button>
                  </li>
                ))}
              </ul>
            )}
          </QueryState>
        </section>
        <section className="card chat-pane">
          {creating ? <NewConversation onCreated={(id) => { setCreating(false); setOpen(id); }} />
            : current ? <ConversationView conversation={current} typingName={typing[current.id!]?.name} />
              : <p className="muted">{t("chat.pick")}</p>}
        </section>
      </div>
    </>
  );
}

function preview(m: Message | undefined, t: (k: string) => string): string {
  if (!m) return "";
  if (m.deleted) return t("chat.deleted");
  if (m.kind === "TEXT") return m.body ?? "";
  return t(`chat.attachment.${m.kind}`);
}

function ConversationView({ conversation: c, typingName }: { conversation: Conversation; typingName?: string }) {
  const { t, i18n } = useTranslation();
  const qc = useQueryClient();
  const { me } = useAuth();
  const socket = useChatSocket();
  const [text, setText] = useState("");
  const lastTyping = useRef(0);
  const bottom = useRef<HTMLDivElement>(null);
  const id = c.id!;
  const messages = useQuery({
    queryKey: ["messages", id],
    queryFn: async (): Promise<Shown[]> => {
      const old = qc.getQueryData<Shown[]>(["messages", id]);
      const after = old ? lastSeq(old) : 0;
      const page = unwrap(await api.GET("/api/v1/conversations/{id}/messages", { params: { path: { id }, query: after ? { afterSeq: after, limit: 200 } : { limit: 100 } } }));
      return mergeMessages(old ?? [], page);
    },
  });
  const shown = messages.data ?? [];
  const top = lastSeq(shown);

  // Read receipts: tell the others how far I have read.
  useEffect(() => {
    if (!top || top <= (c.lastReadSeq ?? 0) || c.myRole === "OBSERVER") return;
    if (!socket.send("/app/chat.read", { conversationId: id, lastReadSeq: top })) {
      void api.POST("/api/v1/conversations/{id}/read", { params: { path: { id } }, body: { lastReadSeq: top } });
    }
    qc.setQueryData<Conversation[]>(["conversations"], (old) => old?.map((x) => (x.id === id ? { ...x, unreadCount: 0, lastReadSeq: top } : x)));
  }, [top, id, c.lastReadSeq, c.myRole, socket, qc]);

  useEffect(() => bottom.current?.scrollIntoView?.({ block: "end" }), [shown.length]);

  const send = async (body: string, clientMsgId = newClientMsgId()) => {
    const pending: Shown = { clientMsgId, conversationId: id, senderId: me!.user.id, senderName: me!.user.displayName, kind: "TEXT", body, state: "sending", sentAt: new Date().toISOString() };
    qc.setQueryData<Shown[]>(["messages", id], (old) => [...(old ?? []).filter((m) => m.clientMsgId !== clientMsgId || m.seq != null), pending]);
    if (socket.send("/app/chat.send", { conversationId: id, clientMsgId, kind: "TEXT", body })) return;
    try {
      const stored = unwrap(await api.POST("/api/v1/conversations/{id}/messages", { params: { path: { id } }, body: { clientMsgId, kind: "TEXT", body } }));
      qc.setQueryData<Shown[]>(["messages", id], (old) => mergeMessages(old ?? [], [stored]));
    } catch (e) {
      qc.setQueryData<Shown[]>(["messages", id], (old) => failMessage(old ?? [], clientMsgId, e instanceof ApiError ? e.code : "network"));
    }
  };

  const remove = useMutation({
    mutationFn: async (mid: string) => unwrap(await api.DELETE("/api/v1/messages/{id}", { params: { path: { id: mid } } })),
    onSuccess: () => qc.invalidateQueries({ queryKey: ["messages", id] }),
  });
  const report = useMutation({
    mutationFn: async (mid: string) => unwrap(await api.POST("/api/v1/messages/{id}/report", { params: { path: { id: mid } }, body: { reason: "INAPPROPRIATE" } })),
  });
  const mute = useMutation({
    mutationFn: async (muted: boolean) => unwrap(await api.PATCH("/api/v1/conversations/{id}/settings", { params: { path: { id } }, body: { muted } })),
    onSuccess: () => qc.invalidateQueries({ queryKey: ["conversations"] }),
  });

  const observer = c.myRole === "OBSERVER";
  const canWrite = !observer && (!c.readOnly || c.myRole === "OWNER" || c.myRole === "ADMIN");
  const time = (iso?: string) => (iso ? formatTime(iso, i18n.language) : "");
  return (
    <div className="conversation-view">
      <div className="page-head">
        <h2>{localized(c.title, i18n.language) || t(`chat.kind.${c.kind}`)}</h2>
        <button className="secondary" onClick={() => mute.mutate(!c.muted)}>{c.muted ? t("chat.unmute") : t("chat.mute")}</button>
      </div>
      {c.supervised && <p className="muted" role="note">{observer ? t("chat.observing") : t("chat.supervisedNote")}</p>}
      <QueryState query={messages}>
        <ol className="messages" aria-label={t("chat.messages")}>
          {shown.map((m) => {
            const mine = m.senderId === me?.user.id;
            return (
              <li key={m.id ?? m.clientMsgId} className={`message${mine ? " mine" : ""}${m.state ? ` ${m.state}` : ""}`}>
                {!mine && <strong className="sender">{m.senderName}</strong>}
                <p>{m.deleted ? <em className="muted">{t("chat.deleted")}</em> : m.kind === "TEXT" ? m.body : t(`chat.attachment.${m.kind}`)}</p>
                <span className="muted small">
                  {time(m.sentAt)}
                  {m.pinned && ` · ${t("chat.pinned")}`}
                  {mine && m.state === "sending" && ` · ${t("chat.sending")}`}
                  {mine && m.seq != null && c.kind === "DIRECT" && (seenBy(c, m, me?.user.id) > 0 ? ` · ${t("chat.seen")}` : ` · ${t("chat.sent")}`)}
                  {mine && m.seq != null && c.kind !== "DIRECT" && m.readCount != null && ` · ${t("chat.readBy", { count: m.readCount })}`}
                </span>
                {m.state === "failed" && (
                  <span className="error" role="alert">
                    {t(`errors.${m.error}`, { defaultValue: t("chat.failed") })}{" "}
                    <button className="link" onClick={() => void send(m.body ?? "", m.clientMsgId)}>{t("chat.retry")}</button>
                  </span>
                )}
                {m.seq != null && !m.deleted && (
                  <span className="message-actions">
                    {mine ? <button className="link" onClick={() => remove.mutate(m.id!)}>{t("chat.delete")}</button>
                      : !observer && <button className="link" onClick={() => report.mutate(m.id!)}>{t("chat.report")}</button>}
                  </span>
                )}
              </li>
            );
          })}
        </ol>
        <div ref={bottom} />
      </QueryState>
      {report.isSuccess && <p className="muted" role="status">{t("chat.reported")}</p>}
      <ErrorText error={remove.error ?? report.error} />
      {typingName && <p className="muted small">{t("chat.typing", { name: typingName })}</p>}
      {canWrite ? (
        <form
          className="composer"
          onSubmit={(e) => {
            e.preventDefault();
            const body = text.trim();
            if (!body) return;
            setText("");
            void send(body);
          }}
        >
          <textarea
            aria-label={t("chat.write")} value={text} maxLength={4000} rows={2}
            onChange={(e) => {
              setText(e.target.value);
              if (Date.now() - lastTyping.current > 3000) {
                lastTyping.current = Date.now();
                socket.send("/app/chat.typing", { conversationId: id });
              }
            }}
            onKeyDown={(e) => {
              if (e.key === "Enter" && !e.shiftKey) {
                e.preventDefault();
                e.currentTarget.form?.requestSubmit();
              }
            }}
          />
          <button type="submit" disabled={!text.trim()}>{t("chat.send")}</button>
        </form>
      ) : <p className="muted">{observer ? t("chat.observerCannotWrite") : t("chat.readOnly")}</p>}
    </div>
  );
}

function NewConversation({ onCreated }: { onCreated: (id: string) => void }) {
  const { t, i18n } = useTranslation();
  const qc = useQueryClient();
  const { me } = useAuth();
  const staff = STAFF.includes(me?.activeContext?.roleKey ?? "");
  const [kind, setKind] = useState<"DIRECT" | "GROUP" | "CLASS" | "PARENTS" | "ANNOUNCEMENT">("DIRECT");
  const [q, setQ] = useState("");
  const [picked, setPicked] = useState<Contact[]>([]);
  const [title, setTitle] = useState("");
  const [classId, setClassId] = useState("");
  const { branchId } = useBranch();
  const years = useYears(staff ? branchId : null);
  const classes = useClasses(staff ? pickYear(years.data)?.id : undefined);
  const contacts = useQuery({
    queryKey: ["chat-contacts", q],
    queryFn: async () => unwrap(await api.GET("/api/v1/chat/contacts", { params: { query: { q: q || undefined } } })),
    enabled: !staff || q.trim().length >= 2,
  });
  const create = useMutation({
    mutationFn: async (body: { kind: typeof kind; memberIds?: string[]; title?: { ar: string }; contextRef?: string }) =>
      unwrap(await api.POST("/api/v1/conversations", { body })),
    onSuccess: (c) => {
      void qc.invalidateQueries({ queryKey: ["conversations"] });
      onCreated(c.id!);
    },
  });
  const kinds = staff ? (["DIRECT", "GROUP", "CLASS", "PARENTS", "ANNOUNCEMENT"] as const) : (["DIRECT"] as const);
  const byClass = kind === "CLASS" || kind === "PARENTS";
  const items = useMemo(() => contacts.data ?? [], [contacts.data]);
  return (
    <div>
      <h2>{t("chat.new")}</h2>
      {kinds.length > 1 && (
        <label className="field inline">
          <span>{t("chat.kindLabel")}</span>
          <select value={kind} onChange={(e) => { setKind(e.target.value as typeof kind); setPicked([]); }}>
            {kinds.map((k) => <option key={k} value={k}>{t(`chat.kind.${k}`)}</option>)}
          </select>
        </label>
      )}
      {(kind === "GROUP" || kind === "ANNOUNCEMENT") && (
        <label className="field"><span>{t("chat.groupName")}</span><input value={title} onChange={(e) => setTitle(e.target.value)} /></label>
      )}
      {byClass || kind === "ANNOUNCEMENT" ? (
        <label className="field">
          <span>{t("chat.class")}</span>
          <select value={classId} onChange={(e) => setClassId(e.target.value)}>
            <option value="">{kind === "ANNOUNCEMENT" ? t("chat.noClass") : "—"}</option>
            {(classes.data ?? []).map((c) => <option key={c.id} value={c.id}>{localized(c.name, i18n.language)}</option>)}
          </select>
        </label>
      ) : null}
      {!byClass && (
        <>
          <label className="field">
            <span>{t("chat.findPeople")}</span>
            <input type="search" value={q} onChange={(e) => setQ(e.target.value)} placeholder={staff ? t("chat.searchHint") : ""} />
          </label>
          <QueryState query={{ ...contacts, isPending: contacts.isFetching && !contacts.data }}>
            <ul className="plain" aria-label={t("chat.contacts")}>
              {items.map((p) => (
                <li key={p.userId}>
                  <button
                    className="link"
                    onClick={() => {
                      if (kind === "DIRECT") create.mutate({ kind, memberIds: [p.userId!] });
                      else setPicked((x) => (x.some((y) => y.userId === p.userId) ? x : [...x, p]));
                    }}
                  >
                    {p.displayName}
                  </button>{" "}
                  <span className="muted small">{(p.roleKeys ?? []).map((r) => t(`roles.${r}`, { defaultValue: r })).join("، ")}</span>
                  {!p.allowedNow && <span className="badge">{t(`errors.${p.reason}`)}</span>}
                </li>
              ))}
            </ul>
          </QueryState>
        </>
      )}
      {picked.length > 0 && <p>{t("chat.members")}: {picked.map((p) => p.displayName).join("، ")}</p>}
      {kind !== "DIRECT" && (
        <button
          disabled={create.isPending || (byClass ? !classId : !title.trim() || (kind === "GROUP" && picked.length === 0) || (kind === "ANNOUNCEMENT" && !classId && picked.length === 0))}
          onClick={() => create.mutate({
            kind,
            memberIds: picked.map((p) => p.userId!),
            title: title.trim() ? { ar: title.trim() } : undefined,
            contextRef: classId || undefined,
          })}
        >
          {t("chat.create")}
        </button>
      )}
      <ErrorText error={create.error} />
    </div>
  );
}
