import { useState } from "react";
import { useTranslation } from "react-i18next";
import { useMutation, useQuery, useQueryClient } from "@tanstack/react-query";
import { api, unwrap, type Schemas } from "../../api/client";
import { isFinished, useJob, type Job } from "../../api/jobs";
import { ErrorText, QueryState, useBranch, useDateFormat } from "../../components/ui";
import { pickYear, useClasses, useYears } from "../../lib/academic";
import { instantOf } from "../../lib/time";

const ROLES = ["parent", "student", "teacher", "supervisor", "accountant", "registrar"] as const;
const blank = { title: "", titleEn: "", body: "", bodyEn: "", roles: [] as string[], classIds: [] as string[], sms: false, critical: false, at: "" };

/** Announcements (R25): the office writes once and chooses who reads it, now or at a later time. */
export function AnnouncementsPage() {
  const { t, i18n } = useTranslation();
  const l = (x?: { ar: string; en?: string | null } | null) => (i18n.language === "en" && x?.en) || x?.ar || "";
  const fmt = useDateFormat();
  const qc = useQueryClient();
  const { branchId } = useBranch();
  const classes = useClasses(pickYear(useYears(branchId).data)?.id);
  const [form, setForm] = useState(blank);
  const [jobId, setJobId] = useState<string | null>(null);
  const job = useJob(jobId);
  const done = isFinished(job.data);
  const list = useQuery({ queryKey: ["announcements", done && jobId], queryFn: async () => unwrap(await api.GET("/api/v1/announcements")) as Schemas["Announcement"][] });
  const toggle = (key: "roles" | "classIds", v: string) => setForm((f) => ({ ...f, [key]: f[key].includes(v) ? f[key].filter((x) => x !== v) : [...f[key], v] }));
  const send = useMutation({
    mutationFn: async () => unwrap(await api.POST("/api/v1/announcements", {
      params: { header: { "Idempotency-Key": crypto.randomUUID() } },
      body: {
        title: { ar: form.title, en: form.titleEn || undefined }, body: { ar: form.body, en: form.bodyEn || undefined },
        audience: { roles: form.roles, classIds: form.classIds }, channels: form.sms ? ["IN_APP", "PUSH", "SMS"] : ["IN_APP", "PUSH"], critical: form.critical,
        scheduledAt: form.at ? instantOf(form.at) : undefined,
      },
    })) as Job,
    onSuccess: (j) => { setJobId(j.id!); setForm(blank); void qc.invalidateQueries({ queryKey: ["announcements"] }); },
  });
  const recipients = (job.data?.result as { recipients?: number | null } | undefined)?.recipients;
  return (
    <>
      <h1>{t("announcements.title")}</h1>
      <form className="card" onSubmit={(e) => { e.preventDefault(); send.mutate(); }}>
        <div className="row">
          <label className="field"><span>{t("announcements.subject")}</span><input required maxLength={200} value={form.title} onChange={(e) => setForm({ ...form, title: e.target.value })} /></label>
          <label className="field"><span>{t("announcements.subjectEn")}</span><input dir="ltr" maxLength={200} value={form.titleEn} onChange={(e) => setForm({ ...form, titleEn: e.target.value })} /></label>
        </div>
        <div className="row">
          <label className="field"><span>{t("announcements.body")}</span><textarea required rows={4} maxLength={4000} value={form.body} onChange={(e) => setForm({ ...form, body: e.target.value })} /></label>
          <label className="field"><span>{t("announcements.bodyEn")}</span><textarea dir="ltr" rows={4} maxLength={4000} value={form.bodyEn} onChange={(e) => setForm({ ...form, bodyEn: e.target.value })} /></label>
        </div>
        <fieldset>
          <legend>{t("announcements.who")}</legend>
          <div className="chips">{ROLES.map((r) => <label key={r} className="check"><input type="checkbox" checked={form.roles.includes(r)} onChange={() => toggle("roles", r)} />{t(`announcements.roles.${r}`)}</label>)}</div>
        </fieldset>
        <details>
          <summary>{t("announcements.classes", { count: form.classIds.length })}</summary>
          <div className="chips">{classes.data?.map((c) => <label key={c.id} className="check"><input type="checkbox" checked={form.classIds.includes(c.id!)} onChange={() => toggle("classIds", c.id!)} />{l(c.name)}</label>)}</div>
        </details>
        <p className="hint">{t(form.classIds.length > 0 && form.roles.length === 0 ? "announcements.classHint" : form.roles.length === 0 ? "announcements.everyoneHint" : "announcements.languageHint")}</p>
        <div className="row">
          <label className="field"><span>{t("announcements.at")}</span><input type="datetime-local" value={form.at} onChange={(e) => setForm({ ...form, at: e.target.value })} /></label>
          <label className="check"><input type="checkbox" checked={form.sms} onChange={(e) => setForm({ ...form, sms: e.target.checked })} />{t("announcements.sms")}</label>
          <label className="check"><input type="checkbox" checked={form.critical} onChange={(e) => setForm({ ...form, critical: e.target.checked })} />{t("announcements.critical")}</label>
        </div>
        <button type="submit" disabled={send.isPending || !form.title.trim() || !form.body.trim()}>{t(form.at ? "announcements.schedule" : "announcements.send")}</button>
        <ErrorText error={send.error ?? job.error} />
        {jobId && (
          <p role="status" className={job.data?.status === "FAILED" ? "error" : "hint"}>
            {!done ? t("announcements.sending") : job.data?.status === "FAILED" ? t("announcements.failed") : recipients == null ? t("announcements.scheduled") : t("announcements.done", { count: recipients })}
          </p>
        )}
      </form>
      <section className="card">
        <h2>{t("announcements.history")}</h2>
        <QueryState query={list}>
          {(list.data ?? []).length === 0 ? <p className="muted">{t("announcements.none")}</p> : (
            <table className="table" aria-label={t("announcements.history")}>
              <thead><tr><th>{t("announcements.subject")}</th><th>{t("announcements.when")}</th><th>{t("announcements.count")}</th><th>{t("announcements.by")}</th></tr></thead>
              <tbody>
                {list.data!.map((a) => (
                  <tr key={a.id}>
                    <td><strong>{l(a.title)}</strong><br /><span className="muted">{l(a.body)}</span></td>
                    <td>{a.sentAt ? fmt(a.sentAt) : <span className="badge">{t("announcements.waiting", { at: fmt(a.scheduledAt) })}</span>}</td>
                    <td>{a.recipients ?? "—"}</td>
                    <td>{a.createdByName}</td>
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
