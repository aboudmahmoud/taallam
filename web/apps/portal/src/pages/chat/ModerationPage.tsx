import { useEffect, useState } from "react";
import { useTranslation } from "react-i18next";
import { useMutation, useQuery, useQueryClient } from "@tanstack/react-query";
import { api, unwrap, type Schemas } from "../../api/client";
import { isFinished, useJob } from "../../api/jobs";
import { useAuth } from "../../auth/AuthProvider";
import { ErrorText, QueryState } from "../../components/ui";
import { fileUrl } from "../../lib/files";

type Report = Schemas["MessageReport"];
type Policy = Schemas["ChatPolicy"];
type Rule = NonNullable<Policy["rules"]>[number];
type Tab = "reports" | "export" | "policy";
const STATUSES = ["OPEN", "ACTIONED", "DISMISSED"] as const;
const ROLES = ["owner", "branch-manager", "supervisor", "teacher", "accountant", "registrar", "student", "parent", "external-learner"];

/** Chat moderation (R24): reported messages, copies of conversations for an investigation, and the rules of the chat. */
export function ModerationPage() {
  const { t } = useTranslation();
  const { can } = useAuth();
  const tabs: Tab[] = [
    ...(can("chat:moderation:view") ? (["reports"] as const) : []),
    ...(can("chat:moderation:export") ? (["export"] as const) : []),
    ...(can("chat:policy:view") ? (["policy"] as const) : []),
  ];
  const [tab, setTab] = useState<Tab>(tabs[0] ?? "reports");
  const [conversationId, setConversationId] = useState<string | null>(null);
  return (
    <>
      <h1>{t("moderation.title")}</h1>
      <div className="tabs" role="tablist">
        {tabs.map((x) => <button key={x} role="tab" aria-selected={tab === x} className={tab === x ? "tab active" : "tab"} onClick={() => setTab(x)}>{t(`moderation.tab.${x}`)}</button>)}
      </div>
      {tab === "reports" && <Reports onExport={can("chat:moderation:export") ? (id) => { setConversationId(id); setTab("export"); } : undefined} />}
      {tab === "export" && <Export conversationId={conversationId} onClear={() => setConversationId(null)} />}
      {tab === "policy" && <PolicyTab />}
    </>
  );
}

function Reports({ onExport }: { onExport?: (conversationId: string) => void }) {
  const { t, i18n } = useTranslation();
  const qc = useQueryClient();
  const [status, setStatus] = useState<(typeof STATUSES)[number]>("OPEN");
  const list = useQuery({
    queryKey: ["message-reports", status],
    queryFn: async () => unwrap(await api.GET("/api/v1/chat/moderation/reports", { params: { query: { status } } })) as Report[],
  });
  const decide = useMutation({
    mutationFn: async (d: { id: string; status: "ACTIONED" | "DISMISSED" }) =>
      unwrap(await api.POST("/api/v1/chat/moderation/reports/{id}/decision", { params: { path: { id: d.id } }, body: { status: d.status } })),
    onSettled: () => qc.invalidateQueries({ queryKey: ["message-reports"] }),
  });
  const when = new Intl.DateTimeFormat(i18n.language === "en" ? "en-GB" : "ar-EG", { dateStyle: "medium", timeStyle: "short" });
  const at = (iso?: string) => (iso ? when.format(new Date(iso)) : "");
  return (
    <>
      <div className="row end"><label className="field">
        <span>{t("moderation.show")}</span>
        <select value={status} onChange={(e) => setStatus(e.target.value as typeof status)}>{STATUSES.map((s) => <option key={s} value={s}>{t(`moderation.status.${s}`)}</option>)}</select>
      </label></div>
      <ErrorText error={decide.error} />
      <QueryState query={list}>
        {(list.data ?? []).length === 0 ? <p className="muted">{t(`moderation.none.${status}`)}</p> : list.data!.map((r) => (
          <section key={r.id} className="card" aria-label={t("moderation.reportOf", { name: r.message?.senderName ?? "" })}>
            <div className="page-head">
              <h2>{r.message?.senderName ?? t("moderation.unknownSender")}</h2>
              <span className={r.reason === "SAFETY" || r.reason === "HARASSMENT" ? "badge danger" : "badge"}>{t(`moderation.reason.${r.reason}`)}</span>
            </div>
            {r.message ? (
              <blockquote className="reported">
                {r.message.body || t(`chat.attachment.${r.message.kind}`, { defaultValue: "" })}
                <footer className="muted small">{at(r.message.sentAt)}{r.message.deleted && ` · ${t("moderation.hidden")}`}</footer>
              </blockquote>
            ) : <p className="muted">{t("moderation.gone")}</p>}
            <p className="muted">{r.reporterName ? t("moderation.by", { name: r.reporterName, at: at(r.createdAt) }) : t("moderation.byFilter", { at: at(r.createdAt) })}</p>
            {r.note && <p><strong>{t("moderation.note")}:</strong> {r.note}</p>}
            <div className="row">
              {r.status === "OPEN" && (
                <>
                  <button disabled={decide.isPending} onClick={() => decide.mutate({ id: r.id!, status: "ACTIONED" })}>{t("moderation.hide")}</button>
                  <button className="secondary" disabled={decide.isPending} onClick={() => decide.mutate({ id: r.id!, status: "DISMISSED" })}>{t("moderation.dismiss")}</button>
                </>
              )}
              {onExport && <button className="secondary" onClick={() => onExport(r.conversationId!)}>{t("moderation.exportThis")}</button>}
            </div>
          </section>
        ))}
      </QueryState>
    </>
  );
}

/** A copy of conversations for an investigation. The server writes it, audits the reason and lets only this person download it. */
function Export({ conversationId, onClear }: { conversationId: string | null; onClear: () => void }) {
  const { t } = useTranslation();
  const [q, setQ] = useState("");
  const [person, setPerson] = useState<{ id: string; name: string } | null>(null);
  const [from, setFrom] = useState("");
  const [to, setTo] = useState("");
  const [reason, setReason] = useState("");
  const [jobId, setJobId] = useState<string | null>(null);
  const job = useJob(jobId);
  const people = useQuery({
    queryKey: ["chat-contacts", q],
    enabled: !conversationId && q.trim().length >= 2,
    queryFn: async () => unwrap(await api.GET("/api/v1/chat/contacts", { params: { query: { q: q.trim() } } })),
  });
  const start = useMutation({
    mutationFn: async () => unwrap(await api.POST("/api/v1/chat/moderation/exports", {
      body: {
        reason: reason.trim(),
        ...(conversationId ? { conversationIds: [conversationId] } : { userId: person!.id }),
        ...(from ? { from: new Date(`${from}T00:00:00`).toISOString() } : {}),
        ...(to ? { to: new Date(`${to}T23:59:59`).toISOString() } : {}),
      },
    })) as { id?: string },
    onSuccess: (j) => setJobId(j.id ?? null),
  });
  const download = useMutation({ mutationFn: async (id: string) => { window.open(await fileUrl(id), "_blank", "noopener"); } });
  const result = job.data?.result as { jsonFileId?: string; pdfFileId?: string | null; conversations?: number } | undefined;
  const running = !!jobId && !isFinished(job.data);
  return (
    <form className="card" onSubmit={(e) => { e.preventDefault(); start.mutate(); }}>
      <h2>{t("moderation.exportTitle")}</h2>
      <p className="muted">{t("moderation.exportIntro")}</p>
      {conversationId ? (
        <p><span className="badge">{t("moderation.fromReport")}</span> <button type="button" className="link" onClick={onClear}>{t("moderation.chooseOther")}</button></p>
      ) : (
        <div className="field">
          <label className="field">
            <span>{t("moderation.person")}</span>
            <input type="search" value={q} placeholder={person?.name ?? t("chat.searchHint")} onChange={(e) => setQ(e.target.value)} />
          </label>
          {person && <p><span className="badge">{person.name}</span></p>}
          {q.trim().length >= 2 && (
            <ul className="plain picker" aria-label={t("chat.contacts")}>
              {(people.data ?? []).map((p) => (
                <li key={p.userId}><button type="button" className="link" onClick={() => { setPerson({ id: p.userId!, name: p.displayName! }); setQ(""); }}>{p.displayName}</button> <span className="muted small">{(p.roleKeys ?? []).map((r) => t(`roles.${r}`, { defaultValue: r })).join("، ")}</span></li>
              ))}
              {people.data?.length === 0 && <li className="muted">{t("moderation.nobody")}</li>}
            </ul>
          )}
        </div>
      )}
      <div className="row">
        <label className="field"><span>{t("moderation.from")}</span><input type="date" value={from} max={to || undefined} onChange={(e) => setFrom(e.target.value)} /></label>
        <label className="field"><span>{t("moderation.to")}</span><input type="date" value={to} min={from || undefined} onChange={(e) => setTo(e.target.value)} /></label>
      </div>
      <label className="field"><span>{t("moderation.exportReason")}</span><textarea required minLength={10} maxLength={1000} rows={3} value={reason} onChange={(e) => setReason(e.target.value)} /></label>
      <button type="submit" disabled={start.isPending || running || reason.trim().length < 10 || (!conversationId && !person)}>{t("moderation.exportRun")}</button>
      {running && <p role="status" className="muted">{t("moderation.exporting", { percent: job.data?.progress ?? 0 })}</p>}
      {job.data?.status === "FAILED" && <p role="alert" className="error">{t("moderation.exportFailed")}</p>}
      {job.data?.status === "SUCCEEDED" && (
        <div role="status">
          <p>{t("moderation.exported", { count: result?.conversations ?? 0 })}</p>
          <div className="row">
            {result?.pdfFileId && <button type="button" onClick={() => download.mutate(result.pdfFileId!)}>PDF</button>}
            {result?.jsonFileId && <button type="button" className="secondary" onClick={() => download.mutate(result.jsonFileId!)}>JSON</button>}
          </div>
        </div>
      )}
      <ErrorText error={start.error ?? download.error} />
    </form>
  );
}

function PolicyTab() {
  const policy = useQuery({ queryKey: ["chat-policy"], queryFn: async () => unwrap(await api.GET("/api/v1/chat/policy")) as Policy });
  return <QueryState query={policy}>{policy.data && <PolicyForm saved={policy.data} />}</QueryState>;
}

function PolicyForm({ saved }: { saved: Policy }) {
  const { t } = useTranslation();
  const { can } = useAuth();
  const qc = useQueryClient();
  const [p, setP] = useState(saved);
  const [terms, setTerms] = useState((saved.profanityTerms ?? []).join("\n"));
  useEffect(() => { setP(saved); setTerms((saved.profanityTerms ?? []).join("\n")); }, [saved]);
  const save = useMutation({
    mutationFn: async () => unwrap(await api.PUT("/api/v1/chat/policy", {
      params: { header: { "If-Match": `"${saved.version}"` } },
      body: { ...p, profanityTerms: [...new Set(terms.split("\n").map((x) => x.trim()).filter(Boolean))] },
    })) as Policy,
    onSuccess: (next) => qc.setQueryData(["chat-policy"], next),
  });
  const editable = can("chat:policy:update");
  const quiet = p.quietHours ?? {};
  const role = (r: string) => (r === "*" ? t("moderation.anyone") : t(`roles.${r}`, { defaultValue: r }));
  const setRule = (i: number, change: Partial<Rule>) => setP({ ...p, rules: p.rules!.map((r, k) => (k === i ? { ...r, ...change } : r)) });
  const toggle = (list: string[] | undefined, r: string) => (list?.includes(r) ? list.filter((x) => x !== r) : [...(list ?? []), r]);
  return (
    <form onSubmit={(e) => { e.preventDefault(); save.mutate(); }}>
      <fieldset className="bare" disabled={!editable}>
        <section className="card">
          <h2>{t("moderation.general")}</h2>
          <label className="check"><input type="checkbox" checked={p.enabled ?? false} onChange={(e) => setP({ ...p, enabled: e.target.checked })} /> {t("moderation.enabled")}</label>
          <label className="field"><span>{t("moderation.retention")}</span><input type="number" required min={30} max={3650} value={p.retentionDays ?? ""} onChange={(e) => setP({ ...p, retentionDays: e.target.valueAsNumber })} /></label>
        </section>
        <section className="card">
          <h2>{t("moderation.quiet")}</h2>
          <p className="muted">{t("moderation.quietHelp")}</p>
          <div className="row">
            <label className="field"><span>{t("moderation.from")}</span><input type="time" value={quiet.from ?? ""} onChange={(e) => setP({ ...p, quietHours: { ...quiet, from: e.target.value || undefined } })} /></label>
            <label className="field"><span>{t("moderation.to")}</span><input type="time" value={quiet.to ?? ""} onChange={(e) => setP({ ...p, quietHours: { ...quiet, to: e.target.value || undefined } })} /></label>
          </div>
          <div className="row" role="group" aria-label={t("moderation.quietFor")}>
            {ROLES.map((r) => <label key={r} className="check"><input type="checkbox" checked={quiet.appliesToRoles?.includes(r) ?? false} onChange={() => setP({ ...p, quietHours: { ...quiet, appliesToRoles: toggle(quiet.appliesToRoles, r) } })} /> {role(r)}</label>)}
          </div>
        </section>
        <section className="card">
          <h2>{t("moderation.words")}</h2>
          <label className="field">
            <span>{t("moderation.wordAction")}</span>
            <select value={p.profanityAction} onChange={(e) => setP({ ...p, profanityAction: e.target.value as Policy["profanityAction"] })}>
              {(["BLOCK", "MASK", "FLAG"] as const).map((a) => <option key={a} value={a}>{t(`moderation.action.${a}`)}</option>)}
            </select>
          </label>
          <label className="field"><span>{t("moderation.wordList")}</span><textarea rows={5} value={terms} onChange={(e) => setTerms(e.target.value)} /></label>
        </section>
        <section className="card">
          <h2>{t("moderation.who")}</h2>
          <div className="scroll-x">
            <table className="table" aria-label={t("moderation.who")}>
              <thead><tr>{["sender", "recipient", "allowed", "direct", "supervised", "from", "to"].map((h) => <th key={h}>{t(`moderation.${h}`)}</th>)}</tr></thead>
              <tbody>
                {(p.rules ?? []).map((r, i) => {
                  const name = `${role(r.senderRole)} ← ${role(r.recipientRole)}`;
                  return (
                    <tr key={i}>
                      <td>{role(r.senderRole)}</td><td>{role(r.recipientRole)}</td>
                      <td><input type="checkbox" aria-label={`${t("moderation.allowed")}: ${name}`} checked={r.allowed} onChange={(e) => setRule(i, { allowed: e.target.checked })} /></td>
                      <td><input type="checkbox" aria-label={`${t("moderation.direct")}: ${name}`} disabled={!r.allowed} checked={r.directAllowed ?? true} onChange={(e) => setRule(i, { directAllowed: e.target.checked })} /></td>
                      <td><input type="checkbox" aria-label={`${t("moderation.supervised")}: ${name}`} disabled={!r.allowed} checked={r.supervised ?? false} onChange={(e) => setRule(i, { supervised: e.target.checked })} /></td>
                      <td><input type="time" aria-label={`${t("moderation.from")}: ${name}`} disabled={!r.allowed} value={r.fromTime ?? ""} onChange={(e) => setRule(i, { fromTime: e.target.value || undefined })} /></td>
                      <td><input type="time" aria-label={`${t("moderation.to")}: ${name}`} disabled={!r.allowed} value={r.toTime ?? ""} onChange={(e) => setRule(i, { toTime: e.target.value || undefined })} /></td>
                    </tr>
                  );
                })}
              </tbody>
            </table>
          </div>
        </section>
        {editable && <button type="submit" disabled={save.isPending}>{t("common.save")}</button>}
        {save.isSuccess && <span role="status" className="muted"> {t("moderation.saved")}</span>}
        <ErrorText error={save.error} />
      </fieldset>
    </form>
  );
}
