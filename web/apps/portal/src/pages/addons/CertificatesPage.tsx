import { useState } from "react";
import { useTranslation } from "react-i18next";
import { useMutation, useQuery, useQueryClient } from "@tanstack/react-query";
import { useParams } from "react-router";
import { api, unwrap, type Schemas } from "../../api/client";
import { isFinished, useJob } from "../../api/jobs";
import { useAuth } from "../../auth/AuthProvider";
import { ErrorText, NameFields, QueryState, useDateFormat } from "../../components/ui";
import { downloadFile, placeholders, type Certificate, type CertificateTemplate } from "../../lib/addons";
import { useTeachingContext } from "../../lib/teaching";
import { LanguageToggle } from "../LanguageToggle";
import { Tabs, useL, WithReason } from "./common";

/** M34 certificates: templates, issuing to students, and the certificates a family has received. */
export function CertificatesPage() {
  const { t } = useTranslation();
  const { can } = useAuth();
  const issue = can("addons:certificates:issue");
  const tabs: ("issued" | "issue" | "templates")[] = ["issued", ...(issue ? (["issue", "templates"] as const) : [])];
  const [tab, setTab] = useState(tabs[0]!);
  return (
    <>
      <div className="page-head"><h1>{t("addons.certificates.title")}</h1></div>
      <Tabs tabs={tabs} value={tab} onChange={setTab} label={(x) => t(`addons.certificates.tab.${x}`)} />
      {tab === "issued" && <Issued canRevoke={issue} />}
      {tab === "issue" && <Issue />}
      {tab === "templates" && <Templates />}
    </>
  );
}

function Issued({ canRevoke }: { canRevoke: boolean }) {
  const { t } = useTranslation();
  const date = useDateFormat();
  const qc = useQueryClient();
  const list = useQuery({ queryKey: ["certificates"], queryFn: async () => unwrap(await api.GET("/api/v1/addons/certificates")) as Certificate[] });
  const download = useMutation({ mutationFn: downloadFile });
  const revoke = useMutation({
    mutationFn: async (v: { id: string; reason: string }) => unwrap(await api.POST("/api/v1/addons/certificates/{id}/revoke", { params: { path: { id: v.id } }, body: { reason: v.reason } })),
    onSuccess: () => qc.invalidateQueries({ queryKey: ["certificates"] }),
  });
  return (
    <section className="card">
      <ErrorText error={download.error ?? revoke.error} />
      <QueryState query={list}>
        {list.data?.length === 0 ? <p className="muted">{t("addons.certificates.empty")}</p> : (
          <table className="table">
            <thead><tr><th>{t("common.name")}</th><th>{t("addons.certificates.certificate")}</th><th>{t("addons.certificates.issuedOn")}</th><th>{t("addons.certificates.code")}</th><th /></tr></thead>
            <tbody>
              {list.data?.map((c) => (
                <tr key={c.id}>
                  <td>{c.holderName}</td><td>{c.title}</td><td>{date(c.issuedOn)}</td>
                  <td><a href={`/verify/${encodeURIComponent(c.code)}`} target="_blank" rel="noreferrer"><bdi className="mono">{c.code}</bdi></a></td>
                  <td>{c.revoked ? <span className="badge danger">{t("addons.certificates.revoked")}</span> : (
                    <span className="actions">
                      {c.fileId && <button className="secondary" disabled={download.isPending} onClick={() => download.mutate(c.fileId!)}>{t("addons.certificates.download")}</button>}
                      {canRevoke && <WithReason label={t("addons.certificates.revoke")} busy={revoke.isPending} onConfirm={(reason) => revoke.mutate({ id: c.id, reason })} />}
                    </span>
                  )}</td>
                </tr>
              ))}
            </tbody>
          </table>
        )}
      </QueryState>
    </section>
  );
}

function useTemplates() {
  return useQuery({ queryKey: ["certificate-templates"], queryFn: async () => unwrap(await api.GET("/api/v1/addons/certificates/templates")) as CertificateTemplate[] });
}

function Issue() {
  const { t } = useTranslation();
  const l = useL();
  const qc = useQueryClient();
  const ctx = useTeachingContext();
  const templates = useTemplates();
  const [templateId, setTemplateId] = useState("");
  const [classId, setClassId] = useState("");
  const [picked, setPicked] = useState<string[]>([]);
  const [fields, setFields] = useState<Record<string, string>>({});
  const [jobId, setJobId] = useState<string | null>(null);
  const template = templates.data?.find((x) => x.id === templateId) ?? templates.data?.[0];
  const students = useQuery({
    queryKey: ["class-students", classId],
    enabled: !!classId,
    queryFn: async () => (unwrap(await api.GET("/api/v1/students", { params: { query: { classId, limit: 200 } } })) as { items?: Schemas["Student"][] }).items ?? [],
  });
  const names = placeholders(template?.body ?? "");
  const job = useJob(jobId);
  const done = isFinished(job.data);
  const issue = useMutation({
    mutationFn: async () => unwrap(await api.POST("/api/v1/addons/certificates", { body: { templateId: template!.id!, recipientIds: picked, fields: Object.fromEntries(names.map((n) => [n, fields[n] ?? ""])) } })) as Schemas["Job"],
    onSuccess: (j) => { setJobId(j.id!); setPicked([]); void qc.invalidateQueries({ queryKey: ["certificates"] }); },
  });
  return (
    <QueryState query={templates}>
      {!template ? <p className="muted">{t("addons.certificates.noTemplates")}</p> : (
        <form className="card" onSubmit={(e) => { e.preventDefault(); issue.mutate(); }}>
          <div className="row">
            <label className="field"><span>{t("addons.certificates.template")}</span><select value={template.id} onChange={(e) => setTemplateId(e.target.value)}>{templates.data?.map((x) => <option key={x.id} value={x.id}>{l(x.title)}</option>)}</select></label>
            <label className="field"><span>{t("addons.certificates.class")}</span><select value={classId} onChange={(e) => { setClassId(e.target.value); setPicked([]); }}><option value="">—</option>{ctx.classes.data?.map((c) => <option key={c.id} value={c.id}>{l(c.name)}</option>)}</select></label>
            {names.map((n) => <label key={n} className="field"><span>{n}</span><input required value={fields[n] ?? ""} onChange={(e) => setFields({ ...fields, [n]: e.target.value })} /></label>)}
          </div>
          {classId && (
            <QueryState query={students}>
              <button type="button" className="link" onClick={() => setPicked(picked.length === students.data?.length ? [] : (students.data ?? []).map((s) => s.id!))}>{t("addons.certificates.everyone")}</button>
              <div className="chips">{students.data?.map((s) => <label key={s.id} className="check"><input type="checkbox" checked={picked.includes(s.id!)} onChange={() => setPicked(picked.includes(s.id!) ? picked.filter((x) => x !== s.id) : [...picked, s.id!])} />{l(s.fullName)}</label>)}</div>
            </QueryState>
          )}
          <button type="submit" disabled={picked.length === 0 || issue.isPending || (!!jobId && !done)}>{t("addons.certificates.issue", { count: picked.length })}</button>
          <ErrorText error={issue.error ?? job.error} />
          {jobId && <p role="status" className={job.data?.status === "FAILED" ? "error" : "hint"}>{!done ? t("addons.certificates.working") : job.data?.status === "SUCCEEDED" ? t("addons.certificates.done") : t("addons.certificates.failed")}</p>}
        </form>
      )}
    </QueryState>
  );
}

function Templates() {
  const { t } = useTranslation();
  const l = useL();
  const qc = useQueryClient();
  const templates = useTemplates();
  const [editing, setEditing] = useState<CertificateTemplate | null>(null);
  const refresh = () => qc.invalidateQueries({ queryKey: ["certificate-templates"] });
  const save = useMutation({
    mutationFn: async (b: CertificateTemplate) => {
      const body = { title: b.title, body: b.body, locale: b.locale, signatory: b.signatory || undefined };
      return b.id ? unwrap(await api.PUT("/api/v1/addons/certificates/templates/{id}", { params: { path: { id: b.id } }, body })) : unwrap(await api.POST("/api/v1/addons/certificates/templates", { body }));
    },
    onSuccess: () => { setEditing(null); void refresh(); },
  });
  const remove = useMutation({ mutationFn: async (id: string) => unwrap(await api.DELETE("/api/v1/addons/certificates/templates/{id}", { params: { path: { id } } })), onSuccess: refresh });
  return (
    <section className="card">
      {!editing && <button onClick={() => setEditing({ title: { ar: "" }, body: `${t("addons.certificates.sampleStart")} {{institution}} ${t("addons.certificates.sampleMiddle")} {{name}} `, locale: "ar", signatory: "" })}>{t("addons.certificates.newTemplate")}</button>}
      {editing && (
        <form onSubmit={(e) => { e.preventDefault(); save.mutate(editing); }}>
          <NameFields value={editing.title} onChange={(title) => setEditing({ ...editing, title })} />
          <label className="field"><span>{t("addons.certificates.body")}</span><textarea required rows={5} maxLength={4000} value={editing.body} onChange={(e) => setEditing({ ...editing, body: e.target.value })} /><small>{t("addons.certificates.bodyHintText")} <bdi dir="ltr">{"{{name}} {{institution}} {{date}}"}</bdi> {t("addons.certificates.bodyHintOwn")}</small></label>
          <div className="row">
            <label className="field"><span>{t("addons.language")}</span><select value={editing.locale ?? "ar"} onChange={(e) => setEditing({ ...editing, locale: e.target.value as "ar" })}><option value="ar">العربية</option><option value="en">English</option></select></label>
            <label className="field"><span>{t("addons.certificates.signatory")}</span><input maxLength={200} value={editing.signatory ?? ""} onChange={(e) => setEditing({ ...editing, signatory: e.target.value })} /></label>
          </div>
          <div className="actions"><button type="submit" disabled={save.isPending}>{t("common.save")}</button><button type="button" className="secondary" onClick={() => setEditing(null)}>{t("common.cancel")}</button></div>
        </form>
      )}
      <ErrorText error={save.error ?? remove.error} />
      <QueryState query={templates}>
        <ul className="list">{templates.data?.map((x) => <li key={x.id}><span>{l(x.title)}</span><span className="actions"><button className="link" onClick={() => setEditing(x)}>{t("common.edit")}</button><button className="link" disabled={remove.isPending} onClick={() => remove.mutate(x.id!)}>{t("common.delete")}</button></span></li>)}</ul>
      </QueryState>
    </section>
  );
}

/** The page behind a certificate's QR code. Anyone may open it; it says only what the certificate itself says. */
export function VerifyPage() {
  const { t } = useTranslation();
  const date = useDateFormat();
  const { code = "" } = useParams();
  const check = useQuery({ queryKey: ["verify", code], retry: false, queryFn: async () => unwrap(await api.GET("/api/v1/public/certificates/{code}", { params: { path: { code } } })) });
  const c = check.data;
  return (
    <main className="auth-page">
      <section className="card auth-card">
        <header><h1>{t("addons.certificates.verifyTitle")}</h1><bdi className="mono muted">{code}</bdi></header>
        <QueryState query={check}>
          {c?.valid ? (
            <>
              <p className="success" role="status">{t("addons.certificates.valid")}</p>
              <dl className="facts">
                <dt>{t("common.name")}</dt><dd>{c.holderName}</dd>
                <dt>{t("addons.certificates.certificate")}</dt><dd>{c.title}</dd>
                <dt>{t("addons.certificates.institution")}</dt><dd>{c.institution}</dd>
                <dt>{t("addons.certificates.issuedOn")}</dt><dd>{date(c.issuedOn)}</dd>
              </dl>
            </>
          ) : <p className="error" role="alert">{t("addons.certificates.invalid")}</p>}
        </QueryState>
        <footer><LanguageToggle /></footer>
      </section>
    </main>
  );
}
