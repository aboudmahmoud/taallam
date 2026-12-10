import { useState } from "react";
import { useTranslation } from "react-i18next";
import { useMutation, useQuery, useQueryClient } from "@tanstack/react-query";
import { api, unwrap, type Schemas } from "../../api/client";
import { useAuth } from "../../auth/AuthProvider";
import { BranchPicker, ErrorText, NameFields, QueryState } from "../../components/ui";
import { egp, useOwnChildren, type SchoolEvent } from "../../lib/addons";
import { parseMoney } from "../../lib/money";
import { useTeachingContext } from "../../lib/teaching";
import { PayOnline, useL, useMoney, useWhen, WithReason } from "./common";
import { instantOf } from "../../lib/time";

const KINDS = ["EVENT", "TRIP", "MEETING", "COMPETITION"] as const;

/** M34 events and trips: announce, collect guardians' consent and fees, and see who is coming. */
export function EventsPage() {
  const { t } = useTranslation();
  const { can } = useAuth();
  const l = useL();
  const money = useMoney();
  const when = useWhen();
  const qc = useQueryClient();
  const manage = can("addons:events:manage");
  const [creating, setCreating] = useState(false);
  const [open, setOpen] = useState<string | null>(null);
  const events = useQuery({ queryKey: ["school-events"], queryFn: async () => unwrap(await api.GET("/api/v1/addons/events")) as SchoolEvent[] });
  const refresh = () => qc.invalidateQueries({ queryKey: ["school-events"] });
  const cancel = useMutation({
    mutationFn: async (v: { id: string; reason: string }) => unwrap(await api.POST("/api/v1/addons/events/{id}/cancel", { params: { path: { id: v.id } }, body: { reason: v.reason } })),
    onSuccess: refresh,
  });
  if (creating) return <EventForm onDone={() => { setCreating(false); void refresh(); }} onCancel={() => setCreating(false)} />;
  return (
    <>
      <div className="page-head"><h1>{t("addons.events.title")}</h1>{manage && <button onClick={() => setCreating(true)}>{t("addons.events.new")}</button>}</div>
      <QueryState query={events}>
        {events.data?.length === 0 && <p className="muted">{t("addons.events.empty")}</p>}
        {events.data?.map((e) => (
          <section key={e.id} className="card" aria-label={l(e.title)}>
            <h2>{l(e.title)} <span className="badge">{t(`addons.events.kinds.${e.kind}`)}</span>{e.cancelled && <span className="badge danger">{t("addons.cancelled")}</span>}</h2>
            <p>{when(e.startsAt)}{e.location && ` · ${e.location}`}{e.fee && e.fee.amountMinor > 0 && ` · ${money(e.fee)}`}{e.seatsLeft != null && ` · ${t("addons.events.seatsLeft", { count: e.seatsLeft })}`}</p>
            {e.description && <p className="pre">{l(e.description)}</p>}
            {e.requiresConsent && !e.cancelled && <p className="muted small">{t("addons.events.consentBy", { time: when(e.consentDeadline ?? e.startsAt) })}</p>}
            {e.requiresConsent && !e.cancelled && can("addons:events:consent") && <Consents event={e} />}
            {manage && !e.cancelled && (
              <div className="actions">
                {e.requiresConsent && <button className="secondary" aria-expanded={open === e.id} onClick={() => setOpen(open === e.id ? null : e.id!)}>{t("addons.events.answers")}</button>}
                <WithReason label={t("addons.events.cancel")} busy={cancel.isPending} error={cancel.variables?.id === e.id ? cancel.error : null} onConfirm={(reason) => cancel.mutate({ id: e.id!, reason })} />
              </div>
            )}
            {open === e.id && <Answers id={e.id!} />}
          </section>
        ))}
      </QueryState>
    </>
  );
}

/** A guardian's answer for each of their children the event is for. */
function Consents({ event }: { event: SchoolEvent }) {
  const { t } = useTranslation();
  const { can } = useAuth();
  const l = useL();
  const qc = useQueryClient();
  const { children } = useOwnChildren();
  const given = new Map(event.consents?.map((c) => [c.studentId, c]));
  const closed = new Date(event.consentDeadline ?? event.startsAt).getTime() < Date.now();
  const answer = useMutation({
    mutationFn: async (v: { studentId: string; consent: boolean }) => unwrap(await api.POST("/api/v1/addons/events/{id}/consents", { params: { path: { id: event.id! } }, body: v })) as Schemas["EventConsent"],
    onSuccess: () => qc.invalidateQueries({ queryKey: ["school-events"] }),
  });
  return (
    <ul className="list">
      {event.eligibleStudentIds?.map((id) => {
        const now = given.get(id);
        const name = l(children.find((c) => c.id === id)?.name ?? now?.studentName);
        return (
          <li key={id}>
            <span>{name} {now && <span className={now.consent ? "badge ok" : "badge"}>{now.consent ? t("addons.events.agreed") : t("addons.events.declined")}</span>}{now?.paid && <span className="badge ok">{t("addons.events.paid")}</span>}</span>
            <span className="actions">
              {now?.consent && now.invoiceId && !now.paid && can("finance:payment:pay-online") && <PayOnline invoiceId={now.invoiceId} returnPath="/events" />}
              {!closed && !now?.consent && <button disabled={answer.isPending} aria-label={t("addons.events.agreeFor", { name })} onClick={() => answer.mutate({ studentId: id, consent: true })}>{t("addons.events.agree")}</button>}
              {!closed && now?.consent !== false && !now?.paid && <button className="secondary" disabled={answer.isPending} aria-label={t("addons.events.declineFor", { name })} onClick={() => answer.mutate({ studentId: id, consent: false })}>{t("addons.events.decline")}</button>}
            </span>
          </li>
        );
      })}
      <ErrorText error={answer.error} />
    </ul>
  );
}

function Answers({ id }: { id: string }) {
  const { t } = useTranslation();
  const l = useL();
  const list = useQuery({ queryKey: ["school-events", id, "consents"], queryFn: async () => unwrap(await api.GET("/api/v1/addons/events/{id}/consents", { params: { path: { id } } })) as Schemas["EventConsent"][] });
  return (
    <QueryState query={list}>
      {list.data?.length === 0 ? <p className="muted">{t("addons.events.noAnswers")}</p> : (
        <table className="table">
          <thead><tr><th>{t("addons.student")}</th><th>{t("addons.events.answer")}</th><th>{t("addons.events.fee")}</th></tr></thead>
          <tbody>{list.data?.map((c) => <tr key={c.studentId}><td>{l(c.studentName)}</td><td>{c.consent ? t("addons.events.agreed") : t("addons.events.declined")}{c.note && <small className="muted"> · {c.note}</small>}</td><td>{c.paid == null ? "—" : c.paid ? t("addons.events.paid") : t("addons.events.unpaid")}</td></tr>)}</tbody>
        </table>
      )}
    </QueryState>
  );
}

const iso = (local: string) => (local ? instantOf(local) : undefined);

function EventForm({ onDone, onCancel }: { onDone: () => void; onCancel: () => void }) {
  const { t } = useTranslation();
  const l = useL();
  const ctx = useTeachingContext();
  const [title, setTitle] = useState<{ ar: string; en?: string }>({ ar: "" });
  const [form, setForm] = useState({ kind: "EVENT" as (typeof KINDS)[number], startsAt: "", endsAt: "", location: "", description: "", fee: "", capacity: "", deadline: "", consent: false });
  const [classes, setClasses] = useState<string[]>([]);
  const set = (p: Partial<typeof form>) => setForm({ ...form, ...p });
  const fee = form.fee.trim() ? parseMoney(form.fee) : 0;
  const needsConsent = form.kind === "TRIP" || (fee ?? 0) > 0 || form.consent;
  const save = useMutation({
    mutationFn: async () =>
      unwrap(await api.POST("/api/v1/addons/events", {
        body: {
          kind: form.kind, title, startsAt: iso(form.startsAt)!, endsAt: iso(form.endsAt), location: form.location || undefined, description: form.description ? { ar: form.description } : undefined,
          fee: fee ? egp(fee) : undefined, capacity: Number(form.capacity) || undefined, requiresConsent: needsConsent, consentDeadline: needsConsent ? iso(form.deadline) : undefined,
          audienceClassIds: classes, branchId: ctx.branchId ?? undefined,
        },
      })),
    onSuccess: onDone,
  });
  return (
    <form className="card" onSubmit={(e) => { e.preventDefault(); save.mutate(); }}>
      <div className="page-head"><h1>{t("addons.events.new")}</h1><BranchPicker branches={ctx.branches} value={ctx.branchId} onChange={ctx.setBranchId} /></div>
      <NameFields value={title} onChange={setTitle} />
      <div className="row">
        <label className="field"><span>{t("addons.events.kind")}</span><select value={form.kind} onChange={(e) => set({ kind: e.target.value as "EVENT" })}>{KINDS.map((k) => <option key={k} value={k}>{t(`addons.events.kinds.${k}`)}</option>)}</select></label>
        <label className="field"><span>{t("addons.events.startsAt")}</span><input required type="datetime-local" value={form.startsAt} onChange={(e) => set({ startsAt: e.target.value })} /></label>
        <label className="field"><span>{t("addons.events.endsAt")}</span><input type="datetime-local" min={form.startsAt} value={form.endsAt} onChange={(e) => set({ endsAt: e.target.value })} /></label>
        <label className="field"><span>{t("addons.events.location")}</span><input maxLength={200} value={form.location} onChange={(e) => set({ location: e.target.value })} /></label>
      </div>
      <label className="field"><span>{t("addons.events.description")}</span><textarea rows={3} maxLength={4000} value={form.description} onChange={(e) => set({ description: e.target.value })} /></label>
      <div className="row">
        <label className="field"><span>{t("addons.events.fee")}</span><input inputMode="decimal" value={form.fee} onChange={(e) => set({ fee: e.target.value })} /></label>
        <label className="field"><span>{t("addons.events.capacity")}</span><input type="number" min={1} value={form.capacity} onChange={(e) => set({ capacity: e.target.value })} /></label>
        {needsConsent && <label className="field"><span>{t("addons.events.deadline")}</span><input type="datetime-local" max={form.startsAt} value={form.deadline} onChange={(e) => set({ deadline: e.target.value })} /></label>}
      </div>
      <label className="check"><input type="checkbox" checked={needsConsent} disabled={form.kind === "TRIP" || (fee ?? 0) > 0} onChange={(e) => set({ consent: e.target.checked })} />{t("addons.events.needsConsent")}</label>
      <fieldset><legend>{t("addons.events.classes")}</legend>
        <div className="chips">{ctx.classes.data?.map((c) => <label key={c.id} className="check"><input type="checkbox" checked={classes.includes(c.id!)} onChange={() => setClasses(classes.includes(c.id!) ? classes.filter((x) => x !== c.id) : [...classes, c.id!])} />{l(c.name)}</label>)}</div>
        <small className="muted">{t("addons.events.classesHint")}</small>
      </fieldset>
      <ErrorText error={save.error} />
      <div className="actions"><button type="submit" disabled={fee === null || save.isPending}>{t("addons.events.publish")}</button><button type="button" className="secondary" onClick={onCancel}>{t("common.cancel")}</button></div>
    </form>
  );
}
