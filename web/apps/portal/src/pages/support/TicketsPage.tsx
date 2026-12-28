import { useState } from "react";
import { useTranslation } from "react-i18next";
import { useMutation, useQuery, useQueryClient } from "@tanstack/react-query";
import { useParams, useNavigate } from "react-router";
import { api, unwrap, type Schemas } from "../../api/client";
import { useAuth } from "../../auth/AuthProvider";
import { ErrorText, QueryState, useDateFormat } from "../../components/ui";

type Ticket = Schemas["Ticket"];
const STATUSES = ["OPEN", "IN_PROGRESS", "WAITING", "RESOLVED", "CLOSED"] as const;
const PRIORITIES = ["LOW", "NORMAL", "HIGH", "URGENT"] as const;
const KINDS = ["COMPLAINT", "SUGGESTION", "REQUEST"] as const;

/** Tickets (R10.3): families raise them; the office and the assignee work them under an SLA. */
export function TicketsPage() {
  const { t } = useTranslation();
  const { id } = useParams();
  const navigate = useNavigate();
  const { can } = useAuth();
  const fmt = useDateFormat();
  const [status, setStatus] = useState("");
  const [creating, setCreating] = useState(false);
  const list = useQuery({
    queryKey: ["tickets", status],
    queryFn: async () => unwrap(await api.GET("/api/v1/tickets", { params: { query: { status: status || undefined, limit: 200 } } })).items ?? [],
    enabled: !id,
  });
  if (id) return <TicketDetail id={id} onBack={() => navigate("/support/tickets")} />;
  return (
    <>
      <div className="page-head">
        <h1>{t("tickets.title")}</h1>
        {can("support:ticket:create") && <button onClick={() => setCreating((x) => !x)}>{creating ? t("common.cancel") : t("tickets.new")}</button>}
      </div>
      {creating && <NewTicket onCreated={(tid) => navigate(`/support/tickets/${tid}`)} />}
      <section className="card">
        <label className="field inline">
          <span>{t("tickets.status")}</span>
          <select value={status} onChange={(e) => setStatus(e.target.value)}>
            <option value="">{t("common.all")}</option>
            {STATUSES.map((s) => <option key={s} value={s}>{t(`tickets.statuses.${s}`)}</option>)}
          </select>
        </label>
        <QueryState query={list}>
          {(list.data ?? []).length === 0 ? <p className="muted">{t("tickets.none")}</p> : (
            <table className="table" aria-label={t("tickets.title")}>
              <thead><tr><th>{t("tickets.number")}</th><th>{t("tickets.subject")}</th><th>{t("tickets.kind")}</th><th>{t("tickets.priority")}</th><th>{t("tickets.status")}</th><th>{t("tickets.due")}</th></tr></thead>
              <tbody>
                {(list.data ?? []).map((x) => (
                  <tr key={x.id} className={x.overdue ? "overdue" : undefined}>
                    <td><button className="link" onClick={() => navigate(`/support/tickets/${x.id}`)}>{x.number}</button></td>
                    <td>{x.subject}{x.studentName && <span className="muted"> — {x.studentName}</span>}</td>
                    <td>{t(`tickets.kinds.${x.kind}`)}</td>
                    <td>{t(`tickets.priorities.${x.priority}`)}</td>
                    <td><span className="badge">{t(`tickets.statuses.${x.status}`)}</span></td>
                    <td>{fmt(x.slaDueAt)}{x.overdue && <span className="badge danger"> {t("tickets.overdue")}</span>}</td>
                  </tr>
                ))}
              </tbody>
            </table>
          )}
        </QueryState>
      </section>
    </>
  );
}

function NewTicket({ onCreated }: { onCreated: (id: string) => void }) {
  const { t } = useTranslation();
  const qc = useQueryClient();
  const [form, setForm] = useState({ kind: "COMPLAINT" as (typeof KINDS)[number], category: "", subject: "", body: "" });
  const create = useMutation({
    mutationFn: async () => unwrap(await api.POST("/api/v1/tickets", { body: { ...form, category: form.category || undefined } })),
    onSuccess: (x) => {
      void qc.invalidateQueries({ queryKey: ["tickets"] });
      onCreated(x.id!);
    },
  });
  return (
    <section className="card">
      <form onSubmit={(e) => { e.preventDefault(); create.mutate(); }}>
        <label className="field">
          <span>{t("tickets.kind")}</span>
          <select value={form.kind} onChange={(e) => setForm({ ...form, kind: e.target.value as (typeof KINDS)[number] })}>
            {KINDS.map((k) => <option key={k} value={k}>{t(`tickets.kinds.${k}`)}</option>)}
          </select>
        </label>
        <label className="field"><span>{t("tickets.category")}</span><input value={form.category} onChange={(e) => setForm({ ...form, category: e.target.value })} maxLength={60} /></label>
        <label className="field"><span>{t("tickets.subject")}</span><input required value={form.subject} onChange={(e) => setForm({ ...form, subject: e.target.value })} maxLength={200} /></label>
        <label className="field"><span>{t("tickets.body")}</span><textarea required rows={4} value={form.body} onChange={(e) => setForm({ ...form, body: e.target.value })} maxLength={5000} /></label>
        <button type="submit" disabled={create.isPending || !form.subject.trim() || !form.body.trim()}>{t("tickets.submit")}</button>
        <ErrorText error={create.error} />
      </form>
    </section>
  );
}

function TicketDetail({ id, onBack }: { id: string; onBack: () => void }) {
  const { t } = useTranslation();
  const qc = useQueryClient();
  const { me, can } = useAuth();
  const fmt = useDateFormat();
  const [comment, setComment] = useState("");
  const [internal, setInternal] = useState(false);
  const ticket = useQuery({ queryKey: ["ticket", id], queryFn: async () => unwrap(await api.GET("/api/v1/tickets/{id}", { params: { path: { id } } })) });
  const refresh = () => {
    void qc.invalidateQueries({ queryKey: ["ticket", id] });
    void qc.invalidateQueries({ queryKey: ["tickets"] });
  };
  const update = useMutation({
    mutationFn: async (body: Partial<Ticket>) =>
      unwrap(await api.PATCH("/api/v1/tickets/{id}", { params: { path: { id }, header: { "If-Match": `"${ticket.data?.version}"` } }, body: body as Ticket })),
    onSuccess: refresh,
  });
  const add = useMutation({
    mutationFn: async () => unwrap(await api.POST("/api/v1/tickets/{id}/comments", { params: { path: { id } }, body: { body: comment, internal } })),
    onSuccess: () => { setComment(""); setInternal(false); refresh(); },
  });
  const x = ticket.data;
  const raiser = x?.raisedBy === me?.user.id;
  const handler = !!x && can("support:ticket:update") && !raiser;
  return (
    <>
      <div className="page-head">
        <h1>{x ? `${x.number} — ${x.subject}` : t("tickets.title")}</h1>
        <button className="secondary" onClick={onBack}>{t("library.back")}</button>
      </div>
      <QueryState query={ticket}>
        {x && (
          <>
            <section className="card">
              <p>{x.body}</p>
              <dl className="facts">
                <dt>{t("tickets.kind")}</dt><dd>{t(`tickets.kinds.${x.kind}`)}</dd>
                <dt>{t("tickets.raisedBy")}</dt><dd>{x.raisedByName}{x.studentName && ` — ${x.studentName}`}</dd>
                <dt>{t("tickets.status")}</dt><dd>{t(`tickets.statuses.${x.status}`)}</dd>
                <dt>{t("tickets.priority")}</dt><dd>{t(`tickets.priorities.${x.priority}`)}</dd>
                <dt>{t("tickets.assignee")}</dt><dd>{x.assigneeName ?? "—"}</dd>
                <dt>{t("tickets.due")}</dt><dd>{fmt(x.slaDueAt)}{x.overdue && ` (${t("tickets.overdue")})`}</dd>
                {x.satisfaction != null && <><dt>{t("tickets.satisfaction")}</dt><dd>{"★".repeat(x.satisfaction)}</dd></>}
              </dl>
              {handler && (
                <div className="row">
                  <label className="field inline">
                    <span>{t("tickets.status")}</span>
                    <select value={x.status} onChange={(e) => update.mutate({ status: e.target.value as Ticket["status"] })}>
                      {STATUSES.map((s) => <option key={s} value={s}>{t(`tickets.statuses.${s}`)}</option>)}
                    </select>
                  </label>
                  <label className="field inline">
                    <span>{t("tickets.priority")}</span>
                    <select value={x.priority} onChange={(e) => update.mutate({ priority: e.target.value as Ticket["priority"] })}>
                      {PRIORITIES.map((s) => <option key={s} value={s}>{t(`tickets.priorities.${s}`)}</option>)}
                    </select>
                  </label>
                  {x.assigneeId !== me?.user.id && <button className="secondary" onClick={() => update.mutate({ assigneeId: me!.user.id })}>{t("tickets.takeIt")}</button>}
                </div>
              )}
              {raiser && x.status === "RESOLVED" && (
                <div className="row" role="group" aria-label={t("tickets.rate")}>
                  <span>{t("tickets.rate")}</span>
                  {[1, 2, 3, 4, 5].map((n) => <button key={n} className="secondary" onClick={() => update.mutate({ status: "CLOSED", satisfaction: n })}>{"★".repeat(n)}</button>)}
                  <button className="link" onClick={() => update.mutate({ status: "OPEN" })}>{t("tickets.reopen")}</button>
                </div>
              )}
              <ErrorText error={update.error} />
            </section>
            <section className="card">
              <h2>{t("tickets.comments")}</h2>
              <ul className="plain">
                {(x.comments ?? []).map((c) => (
                  <li key={c.id} className={c.internal ? "internal" : undefined}>
                    <strong>{c.authorName}</strong> <span className="muted small">{fmt(c.createdAt)}</span>
                    {c.internal && <span className="badge"> {t("tickets.internal")}</span>}
                    <p>{c.body}</p>
                  </li>
                ))}
              </ul>
              {x.status !== "CLOSED" && can("support:ticket:comment") && (
                <form onSubmit={(e) => { e.preventDefault(); add.mutate(); }}>
                  <textarea aria-label={t("tickets.addComment")} value={comment} onChange={(e) => setComment(e.target.value)} maxLength={5000} rows={3} />
                  {handler && <label><input type="checkbox" checked={internal} onChange={(e) => setInternal(e.target.checked)} /> {t("tickets.internalNote")}</label>}
                  <button type="submit" disabled={!comment.trim() || add.isPending}>{t("tickets.addComment")}</button>
                  <ErrorText error={add.error} />
                </form>
              )}
            </section>
          </>
        )}
      </QueryState>
    </>
  );
}
