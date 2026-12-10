import { useEffect, useState } from "react";
import { useTranslation } from "react-i18next";
import { useMutation, useQuery, useQueryClient } from "@tanstack/react-query";
import { api, unwrap, type Schemas } from "../../api/client";
import { isFinished, useJob, type Job } from "../../api/jobs";
import { ErrorText, NameFields, QueryState, useDateFormat } from "../../components/ui";
import { localized } from "../../i18n";
import { formatMoney, parseMoney } from "../../lib/money";
import { normalizePhone } from "../../lib/phone";
import { useSupportSessions } from "./SupportAccessPage";

type Tab = "tenants" | "onboard" | "plans" | "billing" | "support";
type Tenant = Schemas["Tenant"];
type Plan = Schemas["Plan"];
const TABS: Tab[] = ["tenants", "onboard", "plans", "billing", "support"];
const usePlans = () => useQuery({ queryKey: ["platform", "plans"], queryFn: async () => unwrap(await api.GET("/api/v1/platform/plans")) as Plan[] });
const useTenants = (q: string) =>
  useQuery({ queryKey: ["platform", "tenants", q], queryFn: async () => unwrap(await api.GET("/api/v1/platform/tenants", { params: { query: { q: q || undefined, limit: 200 } } })) as { items?: Tenant[] } });

/** The platform console (M33), for the operators of the platform tenant only. */
export function PlatformPage() {
  const { t } = useTranslation();
  const [tab, setTab] = useState<Tab>("tenants");
  return (
    <>
      <div className="page-head"><h1>{t("platform.title")}</h1></div>
      <div className="tabs" role="tablist">{TABS.map((k) => <button key={k} role="tab" aria-selected={tab === k} className={`tab${tab === k ? " active" : ""}`} onClick={() => setTab(k)}>{t(`platform.tabs.${k}`)}</button>)}</div>
      {tab === "tenants" && <Tenants />}
      {tab === "onboard" && <Onboard />}
      {tab === "plans" && <Plans />}
      {tab === "billing" && <Billing />}
      {tab === "support" && <Support />}
    </>
  );
}

function Tenants() {
  const { t, i18n } = useTranslation();
  const qc = useQueryClient();
  const [q, setQ] = useState("");
  const list = useTenants(q);
  const plans = usePlans();
  const [open, setOpen] = useState<string | null>(null);
  const [confirm, setConfirm] = useState<string | null>(null);
  const figures = useQuery({ queryKey: ["platform", "dashboard"], queryFn: async () => unwrap(await api.GET("/api/v1/dashboards/{kind}", { params: { path: { kind: "platform" } } })) as Schemas["Dashboard"] });
  const update = useMutation({
    mutationFn: async (x: { id: string; status?: "ACTIVE" | "SUSPENDED"; planId?: string }) => unwrap(await api.PATCH("/api/v1/platform/tenants/{id}", { params: { path: { id: x.id } }, body: { status: x.status, planId: x.planId }, headers: { "Content-Type": "application/merge-patch+json" } })),
    onSuccess: () => { setConfirm(null); void qc.invalidateQueries({ queryKey: ["platform"] }); },
  });
  return (
    <>
      <div className="stats">{figures.data?.widgets?.map((w) => <div key={w.key}><span className="muted">{localized(w.title!, i18n.language)}</span><strong>{String((w.data as { value?: number })?.value ?? "—")}</strong></div>)}</div>
      <section className="card">
        <label className="field"><span>{t("common.search")}</span><input type="search" value={q} onChange={(e) => setQ(e.target.value)} /></label>
        <QueryState query={list}>
          <table className="table">
            <thead><tr><th>{t("common.name")}</th><th>{t("common.code")}</th><th>{t("platform.type")}</th><th>{t("platform.plan")}</th><th>{t("platform.status")}</th><th /></tr></thead>
            <tbody>
              {list.data?.items?.map((x) => (
                <tr key={x.id}>
                  <td>{x.name && localized(x.name, i18n.language)}</td><td className="mono">{x.code}</td><td>{t(`institutionType.${x.institutionType}`)}</td>
                  <td><select aria-label={t("platform.planOf", { code: x.code })} value={plans.data?.find((p) => p.key === x.planKey)?.id ?? ""} onChange={(e) => update.mutate({ id: x.id!, planId: e.target.value })}><option value="" disabled>—</option>{plans.data?.map((p) => <option key={p.id} value={p.id}>{localized(p.name, i18n.language)}</option>)}</select></td>
                  <td><span className={`badge status-${x.status}`}>{t(`platform.tenantStatus.${x.status}`)}</span></td>
                  <td className="actions">
                    <button className="link" onClick={() => setOpen(open === x.id ? null : x.id!)}>{t("platform.modules")}</button>
                    {x.status === "ACTIVE" && (confirm === x.id
                      ? <><button disabled={update.isPending} onClick={() => update.mutate({ id: x.id!, status: "SUSPENDED" })}>{t("platform.suspendYes")}</button><button className="secondary" onClick={() => setConfirm(null)}>{t("common.cancel")}</button></>
                      : <button className="link" onClick={() => setConfirm(x.id!)}>{t("platform.suspend")}</button>)}
                    {x.status === "SUSPENDED" && <button className="link" disabled={update.isPending} onClick={() => update.mutate({ id: x.id!, status: "ACTIVE" })}>{t("platform.resume")}</button>}
                  </td>
                </tr>
              ))}
            </tbody>
          </table>
        </QueryState>
        <ErrorText error={update.error} />
      </section>
      {open && <Flags key={open} id={open} />}
    </>
  );
}

function Flags({ id }: { id: string }) {
  const { t } = useTranslation();
  const qc = useQueryClient();
  const key = ["platform", "flags", id];
  const q = useQuery({ queryKey: key, queryFn: async () => unwrap(await api.GET("/api/v1/platform/tenants/{id}/feature-flags", { params: { path: { id } } })) as Record<string, boolean> });
  const save = useMutation({
    mutationFn: async (b: Record<string, boolean>) => unwrap(await api.PUT("/api/v1/platform/tenants/{id}/feature-flags", { params: { path: { id } }, body: b })),
    onSettled: () => qc.invalidateQueries({ queryKey: key }),
  });
  return (
    <section className="card" aria-label={t("platform.modules")}>
      <h2>{t("platform.modules")}</h2>
      <QueryState query={q}>
        <div className="chips">{Object.entries(q.data ?? {}).map(([k, on]) => <label key={k} className="check"><input type="checkbox" checked={on} disabled={save.isPending} onChange={(e) => save.mutate({ [k]: e.target.checked })} />{t(`platform.features.${k}`, { defaultValue: k })}</label>)}</div>
      </QueryState>
      <ErrorText error={save.error} />
    </section>
  );
}

function Onboard() {
  const { t, i18n } = useTranslation();
  const qc = useQueryClient();
  const templates = useQuery({ queryKey: ["platform", "templates"], queryFn: async () => unwrap(await api.GET("/api/v1/platform/templates")) as Schemas["InstitutionTemplate"][] });
  const plans = usePlans();
  const [form, setForm] = useState({ template: "", code: "", name: { ar: "" } as { ar: string; en?: string }, ownerName: "", ownerPhone: "", planId: "" });
  const [jobId, setJobId] = useState<string | null>(null);
  const job = useJob(jobId).data;
  const chosen = templates.data?.find((x) => x.key === form.template);
  const phone = normalizePhone(form.ownerPhone);
  const [key, setKey] = useState(() => crypto.randomUUID());
  const start = useMutation({
    mutationFn: async () =>
      unwrap(await api.POST("/api/v1/platform/tenants", {
        params: { header: { "Idempotency-Key": key } },
        body: { code: form.code, name: form.name, institutionType: chosen!.institutionType, templateKey: chosen!.key, ownerName: form.ownerName, ownerPhone: phone!, planId: form.planId || plans.data![0].id! },
      })) as Job,
    onSuccess: (j) => setJobId(j.id ?? null),
    onError: () => setKey(crypto.randomUUID()),
  });
  useEffect(() => { if (job?.status === "SUCCEEDED") void qc.invalidateQueries({ queryKey: ["platform"] }); }, [job?.status, qc]);
  const again = () => { setJobId(null); setKey(crypto.randomUUID()); start.reset(); setForm({ ...form, code: "", name: { ar: "" }, ownerName: "", ownerPhone: "" }); };
  if (jobId) {
    return (
      <section className="card" aria-live="polite">
        {!isFinished(job) && <><p>{t("platform.settingUp")}</p><div className="progress"><div style={{ inlineSize: `${job?.progress ?? 0}%` }} /><span>{job?.progress ?? 0}%</span></div></>}
        {job?.status === "SUCCEEDED" && <><p className="success">{t("platform.ready", { code: form.code })}</p><p>{t("platform.readyHint")}</p><button onClick={again}>{t("platform.another")}</button></>}
        {job?.status === "FAILED" && <><p className="error" role="alert">{t("platform.failed")} {(job.error as { detail?: string } | null)?.detail}</p><button onClick={() => { setJobId(null); setKey(crypto.randomUUID()); }}>{t("common.retry")}</button></>}
      </section>
    );
  }
  return (
    <section className="card">
      <QueryState query={templates}>
        <form onSubmit={(e) => { e.preventDefault(); start.mutate(); }}>
          <fieldset><legend>{t("platform.chooseTemplate")}</legend>
            <div className="grid-2">{templates.data?.map((x) => <label key={x.key} className="check"><input type="radio" name="template" required checked={form.template === x.key} onChange={() => setForm({ ...form, template: x.key })} /><span><strong>{localized(x.name, i18n.language)}</strong><br /><small className="muted">{localized(x.summary, i18n.language)}</small></span></label>)}</div>
          </fieldset>
          <NameFields value={form.name} onChange={(name) => setForm({ ...form, name })} />
          <div className="row">
            <label className="field"><span>{t("platform.code")}</span><input required dir="ltr" pattern="[a-z0-9-]{3,40}" value={form.code} onChange={(e) => setForm({ ...form, code: e.target.value.toLowerCase() })} /><small>{t("platform.codeHint")}</small></label>
            <label className="field"><span>{t("platform.ownerName")}</span><input required value={form.ownerName} onChange={(e) => setForm({ ...form, ownerName: e.target.value })} /></label>
            <label className="field"><span>{t("platform.ownerPhone")}</span><input required type="tel" dir="ltr" value={form.ownerPhone} onChange={(e) => setForm({ ...form, ownerPhone: e.target.value })} /></label>
            <label className="field"><span>{t("platform.plan")}</span><select value={form.planId} onChange={(e) => setForm({ ...form, planId: e.target.value })}>{plans.data?.map((p) => <option key={p.id} value={p.id}>{localized(p.name, i18n.language)}</option>)}</select></label>
          </div>
          <ErrorText error={start.error} />
          <button type="submit" disabled={!chosen || !phone || !plans.data?.length || start.isPending}>{t("platform.create")}</button>
        </form>
      </QueryState>
    </section>
  );
}

function Plans() {
  const { t, i18n } = useTranslation();
  const qc = useQueryClient();
  const list = usePlans();
  const [form, setForm] = useState<{ key: string; name: { ar: string; en?: string }; pricing: "PER_STUDENT" | "PER_MODULE" | "FLAT"; price: string; billingCycle: "MONTHLY" | "TERMLY" | "YEARLY"; modules: string[] } | null>(null);
  const all = [...new Set(list.data?.flatMap((p) => p.modules ?? []))].sort();
  const save = useMutation({
    mutationFn: async () => unwrap(await api.POST("/api/v1/platform/plans", { body: { key: form!.key, name: form!.name, pricing: form!.pricing, billingCycle: form!.billingCycle, modules: form!.modules, price: { amountMinor: parseMoney(form!.price, "EGP")!, currency: "EGP" } } })),
    onSuccess: () => { setForm(null); void qc.invalidateQueries({ queryKey: ["platform", "plans"] }); },
  });
  return (
    <section className="card">
      <QueryState query={list}>
        <table className="table"><thead><tr><th>{t("platform.plan")}</th><th>{t("platform.price")}</th><th>{t("platform.cycle")}</th><th>{t("platform.modules")}</th></tr></thead>
          <tbody>{list.data?.map((p) => <tr key={p.id}><td>{localized(p.name, i18n.language)} <span className="mono muted">{p.key}</span></td><td>{formatMoney(p.price, i18n.language)} {t(`platform.pricing.${p.pricing}`)}</td><td>{t(`platform.cycles.${p.billingCycle}`)}</td><td>{p.modules?.length ?? 0}</td></tr>)}</tbody></table>
      </QueryState>
      {!form && <button className="secondary" onClick={() => setForm({ key: "", name: { ar: "" }, pricing: "PER_STUDENT", price: "", billingCycle: "MONTHLY", modules: all })}>{t("platform.addPlan")}</button>}
      {form && (
        <form onSubmit={(e) => { e.preventDefault(); save.mutate(); }}>
          <NameFields value={form.name} onChange={(name) => setForm({ ...form, name })} />
          <div className="row">
            <label className="field"><span>{t("common.code")}</span><input required dir="ltr" pattern="[a-z0-9-]{2,40}" value={form.key} onChange={(e) => setForm({ ...form, key: e.target.value })} /></label>
            <label className="field"><span>{t("platform.price")}</span><input required inputMode="decimal" dir="ltr" value={form.price} onChange={(e) => setForm({ ...form, price: e.target.value })} /></label>
            <label className="field"><span>{t("platform.basis")}</span><select value={form.pricing} onChange={(e) => setForm({ ...form, pricing: e.target.value as "FLAT" })}>{["PER_STUDENT", "PER_MODULE", "FLAT"].map((x) => <option key={x} value={x}>{t(`platform.pricing.${x}`)}</option>)}</select></label>
            <label className="field"><span>{t("platform.cycle")}</span><select value={form.billingCycle} onChange={(e) => setForm({ ...form, billingCycle: e.target.value as "YEARLY" })}>{["MONTHLY", "TERMLY", "YEARLY"].map((x) => <option key={x} value={x}>{t(`platform.cycles.${x}`)}</option>)}</select></label>
          </div>
          <div className="chips">{all.map((k) => <label key={k} className="check"><input type="checkbox" checked={form.modules.includes(k)} onChange={(e) => setForm({ ...form, modules: e.target.checked ? [...form.modules, k] : form.modules.filter((x) => x !== k) })} />{t(`platform.features.${k}`, { defaultValue: k })}</label>)}</div>
          <ErrorText error={save.error} />
          <div className="actions"><button type="submit" disabled={save.isPending || parseMoney(form.price, "EGP") == null || form.modules.length === 0}>{t("common.save")}</button><button type="button" className="secondary" onClick={() => setForm(null)}>{t("common.cancel")}</button></div>
        </form>
      )}
    </section>
  );
}

function Billing() {
  const { t, i18n } = useTranslation();
  const date = useDateFormat();
  const qc = useQueryClient();
  const tenants = useTenants("");
  const code = new Map(tenants.data?.items?.map((x) => [x.id, x.code]));
  const invoices = useQuery({ queryKey: ["platform", "invoices"], queryFn: async () => unwrap(await api.GET("/api/v1/platform/invoices")) as Schemas["PlatformInvoice"][] });
  const usage = useQuery({ queryKey: ["platform", "usage"], queryFn: async () => unwrap(await api.GET("/api/v1/platform/usage")) as Schemas["UsageRecord"][] });
  const settle = useMutation({
    mutationFn: async (x: { id: string; status: "PAID" | "VOID" }) => unwrap(await api.POST("/api/v1/platform/invoices/{id}/settlement", { params: { path: { id: x.id } }, body: { status: x.status } })),
    onSuccess: () => qc.invalidateQueries({ queryKey: ["platform", "invoices"] }),
  });
  const mb = new Intl.NumberFormat(i18n.language === "ar" ? "ar-EG" : "en-GB", { maximumFractionDigits: 1 });
  return (
    <>
      <section className="card"><h2>{t("platform.invoices")}</h2>
        <QueryState query={invoices}>
          {invoices.data?.length === 0 && <p className="muted">{t("platform.noInvoices")}</p>}
          <table className="table"><thead><tr><th>{t("platform.institution")}</th><th>{t("platform.period")}</th><th>{t("platform.quantity")}</th><th>{t("platform.amount")}</th><th>{t("platform.dueOn")}</th><th>{t("platform.status")}</th><th /></tr></thead>
            <tbody>{invoices.data?.map((i) => <tr key={i.id}><td className="mono">{code.get(i.tenantId)}</td><td><bdi dir="ltr">{i.period}</bdi></td><td>{i.quantity}</td><td>{formatMoney(i.amount!, i18n.language)}</td><td>{date(i.dueOn)}</td><td><span className={`badge${i.status === "OVERDUE" ? " warn" : ""}`}>{t(`platform.invoiceStatus.${i.status}`)}</span></td>
              <td>{(i.status === "ISSUED" || i.status === "OVERDUE") && <button className="link" disabled={settle.isPending} onClick={() => settle.mutate({ id: i.id!, status: "PAID" })}>{t("platform.markPaid")}</button>}</td></tr>)}</tbody></table>
        </QueryState>
        <ErrorText error={settle.error} />
      </section>
      <section className="card"><h2>{t("platform.usage")}</h2>
        <QueryState query={usage}>
          <table className="table"><thead><tr><th>{t("platform.institution")}</th><th>{t("platform.day")}</th><th>{t("platform.students")}</th><th>{t("platform.users")}</th><th>{t("platform.storage")}</th><th>SMS</th><th>PDF</th></tr></thead>
            <tbody>{usage.data?.slice(0, 200).map((u) => <tr key={`${u.tenantId}${u.day}`}><td className="mono">{code.get(u.tenantId)}</td><td>{date(u.day)}</td><td>{u.activeStudents}</td><td>{u.activeUsers}</td><td>{mb.format((u.storageBytes ?? 0) / 1_048_576)} MB</td><td>{u.smsSent}</td><td>{u.pdfRendered}</td></tr>)}</tbody></table>
        </QueryState>
      </section>
    </>
  );
}

function Support() {
  const { t } = useTranslation();
  const qc = useQueryClient();
  const tenants = useTenants("");
  const list = useSupportSessions();
  const code = new Map(tenants.data?.items?.map((x) => [x.id, x.code]));
  const [form, setForm] = useState({ tenantId: "", reason: "", minutes: "30" });
  const ask = useMutation({
    mutationFn: async () => unwrap(await api.POST("/api/v1/support-access/requests", { body: { tenantId: form.tenantId, reason: form.reason, durationMinutes: Number(form.minutes) } })),
    onSuccess: () => { setForm({ ...form, reason: "" }); void qc.invalidateQueries({ queryKey: ["support-access"] }); },
  });
  const [found, setFound] = useState<{ id: string; text: string } | null>(null);
  const [path, setPath] = useState("/api/v1/jobs");
  // The support token stays in memory, is used for one read at a time, and never replaces the operator's own session.
  const look = useMutation({
    mutationFn: async (id: string) => {
      const tok = unwrap(await api.POST("/api/v1/support-access/requests/{id}/token", { params: { path: { id } } })) as { accessToken: string };
      const res = await fetch(path, { headers: { Authorization: `Bearer ${tok.accessToken}` } });
      return { id, text: `${res.status}\n${JSON.stringify(await res.json().catch(() => null), null, 2)}` };
    },
    onSuccess: setFound,
  });
  return (
    <section className="card">
      <form className="row end" onSubmit={(e) => { e.preventDefault(); ask.mutate(); }}>
        <label className="field"><span>{t("platform.institution")}</span><select required value={form.tenantId} onChange={(e) => setForm({ ...form, tenantId: e.target.value })}><option value="" disabled>—</option>{tenants.data?.items?.map((x) => <option key={x.id} value={x.id}>{x.code}</option>)}</select></label>
        <label className="field grow"><span>{t("platform.reason")}</span><input required minLength={10} maxLength={500} value={form.reason} onChange={(e) => setForm({ ...form, reason: e.target.value })} /></label>
        <label className="field"><span>{t("platform.duration")}</span><input required type="number" min="5" max="240" value={form.minutes} onChange={(e) => setForm({ ...form, minutes: e.target.value })} /></label>
        <button type="submit" disabled={ask.isPending}>{t("platform.ask")}</button>
      </form>
      <ErrorText error={ask.error} />
      <QueryState query={list}>
        <ul className="item-list">
          {list.data?.map((s) => (
            <li key={s.id}><span className="mono">{code.get(s.tenantId) ?? s.tenantId}</span> <span className={`badge${s.status === "ACTIVE" ? " ok" : ""}`}>{t(`platform.sessions.${s.status}`)}</span> {s.reason}
              {s.status === "ACTIVE" && <form className="row end" onSubmit={(e) => { e.preventDefault(); look.mutate(s.id!); }}><label className="field grow"><span>{t("platform.path")}</span><input dir="ltr" required pattern="/api/v1/.*" value={path} onChange={(e) => setPath(e.target.value)} /></label><button type="submit" disabled={look.isPending}>{t("platform.look")}</button></form>}
              {found && found.id === s.id && <pre dir="ltr" className="mono" style={{ maxBlockSize: "24rem", overflow: "auto" }}>{found.text}</pre>}
            </li>
          ))}
        </ul>
      </QueryState>
      <ErrorText error={look.error} />
    </section>
  );
}
