import { useState } from "react";
import { useTranslation } from "react-i18next";
import { useParams } from "react-router";
import { useMutation, useQuery, useQueryClient } from "@tanstack/react-query";
import { api, unwrap, uploadFile, type Schemas } from "../../api/client";
import { useAuth } from "../../auth/AuthProvider";
import { BranchPicker, ErrorText, QueryState, today, useBranch, useDateFormat } from "../../components/ui";
import { localized } from "../../i18n";
import { fileUrl } from "../../lib/files";
import { ENTRY_KINDS, MOODS, RATINGS, entryText, useChildren, useNurseryClasses, type DailyReport, type Student } from "../../lib/nursery";
import { Authorizations } from "./PickupPage";
import { formatInstant, localOf } from "../../lib/time";

/** Nursery (M31): staff write the day and rate milestones; a guardian reads their child's day and keeps the pickup list. */
export function NurseryPage() {
  const { t } = useTranslation();
  const { me, can } = useAuth();
  const parent = me?.activeContext?.scopeType === "CHILDREN";
  const { query, branches, branchId, setBranchId } = useBranch();
  const params = useParams();
  const classes = useNurseryClasses(parent ? null : branchId);
  const [classId, setClassId] = useState("");
  const [day, setDay] = useState(params.day ?? today());
  const [picked, setPicked] = useState(params.studentId ?? "");
  const { i18n } = useTranslation();
  const cls = classId || classes.data?.[0]?.id || "";
  const children = useChildren(parent ? null : cls || null, parent);
  const child = children.data?.find((c) => c.id === picked) ?? (parent ? children.data?.[0] : undefined);
  return (
    <>
      <div className="page-head">
        <h1>{t("nursery.title")}</h1>
        <div className="filters">
          {!parent && <BranchPicker branches={branches} value={branchId} onChange={setBranchId} />}
          {!parent && (
            <label className="field inline"><span>{t("nursery.class")}</span>
              <select value={cls} onChange={(e) => { setClassId(e.target.value); setPicked(""); }}>
                {classes.data?.map((c) => <option key={c.id} value={c.id}>{localized(c.name, i18n.language)}</option>)}
              </select>
            </label>
          )}
          {parent && (children.data?.length ?? 0) > 1 && (
            <label className="field inline"><span>{t("nursery.child")}</span>
              <select value={child?.id ?? ""} onChange={(e) => setPicked(e.target.value)}>
                {children.data!.map((c) => <option key={c.id} value={c.id}>{localized(c.fullName, i18n.language)}</option>)}
              </select>
            </label>
          )}
          <label className="field inline"><span>{t("nursery.day")}</span><input type="date" max={today()} value={day} onChange={(e) => e.target.value && setDay(e.target.value)} /></label>
        </div>
      </div>
      {!parent && <QueryState query={query}>{null}</QueryState>}
      {!parent && cls && <ClassDay classId={cls} day={day} students={children.data ?? []} picked={picked} onPick={setPicked} />}
      {!parent && classes.data?.length === 0 && <p className="muted">{t("nursery.noClasses")}</p>}
      {child && <ChildDay key={child.id + day} child={child} day={day} canWrite={can("nursery:daily-report:update")} />}
      {child && <Incidents child={child} canWrite={can("nursery:daily-report:update")} />}
      {child && <Milestones child={child} canRate={can("nursery:milestone:update")} />}
      {child && parent && <Authorizations studentId={child.id!} canManage={can("nursery:pickup:manage")} />}
      {can("tenancy:settings:update") && <Settings />}
    </>
  );
}

function ClassDay({ classId, day, students, picked, onPick }: { classId: string; day: string; students: Student[]; picked: string; onPick: (id: string) => void }) {
  const { t, i18n } = useTranslation();
  const { can } = useAuth();
  const qc = useQueryClient();
  const reports = useQuery({
    queryKey: ["nursery", "reports", classId, day],
    queryFn: async () => unwrap(await api.GET("/api/v1/nursery/daily-reports", { params: { query: { classId, day } } })) as DailyReport[],
  });
  const send = useMutation({
    mutationFn: async () => unwrap(await api.POST("/api/v1/nursery/daily-reports/send", { body: { classId, day } })) as { sent?: number },
    onSuccess: () => qc.invalidateQueries({ queryKey: ["nursery", "reports"] }),
  });
  const drafts = reports.data?.filter((r) => r.status === "DRAFT").length ?? 0;
  return (
    <section className="card">
      <QueryState query={reports}>
        <table className="table" aria-label={t("nursery.classDay")}>
          <thead><tr><th>{t("nursery.child")}</th><th>{t("nursery.mood")}</th><th>{t("nursery.entries")}</th><th>{t("nursery.status")}</th><th /></tr></thead>
          <tbody>
            {students.map((s) => {
              const r = reports.data?.find((x) => x.studentId === s.id);
              return (
                <tr key={s.id} aria-selected={picked === s.id}>
                  <td>{localized(s.fullName, i18n.language)}</td>
                  <td>{r?.mood ? t(`nursery.moods.${r.mood}`) : "—"}</td>
                  <td>{r?.entries?.length ?? 0}</td>
                  <td>{r ? <span className={`badge${r.status === "SENT" ? " ok" : ""}`}>{t(`nursery.statuses.${r.status}`)}</span> : t("nursery.notWritten")}</td>
                  <td><button className="link" onClick={() => onPick(s.id!)}>{t("nursery.open")}</button></td>
                </tr>
              );
            })}
          </tbody>
        </table>
        {students.length === 0 && <p className="muted">{t("nursery.noChildren")}</p>}
      </QueryState>
      {can("nursery:daily-report:publish") && (
        <div className="actions">
          <button disabled={drafts === 0 || send.isPending} onClick={() => send.mutate()}>{t("nursery.send", { count: drafts })}</button>
          {send.data && <span className="success" role="status">{t("nursery.sent", { count: send.data.sent ?? 0 })}</span>}
        </div>
      )}
      <ErrorText error={send.error} />
    </section>
  );
}

function ChildDay({ child, day, canWrite }: { child: Student; day: string; canWrite: boolean }) {
  const { t, i18n } = useTranslation();
  const date = useDateFormat();
  const qc = useQueryClient();
  const key = ["nursery", "reports", "child", child.id, day];
  const report = useQuery({
    queryKey: key,
    queryFn: async () => (unwrap(await api.GET("/api/v1/nursery/daily-reports", { params: { query: { studentId: child.id!, day } } })) as DailyReport[])[0] ?? null,
  });
  const [kind, setKind] = useState<string>("MEAL");
  const [at, setAt] = useState(() => localOf(new Date()).slice(11));
  const [note, setNote] = useState("");
  const save = useMutation({
    mutationFn: async (b: Partial<DailyReport>) => unwrap(await api.POST("/api/v1/nursery/daily-reports", { body: { studentId: child.id!, day, ...b } as DailyReport })) as DailyReport,
    onSuccess: () => { setNote(""); void qc.invalidateQueries({ queryKey: ["nursery", "reports"] }); },
  });
  const photo = useMutation({
    mutationFn: async (f: File) => save.mutateAsync({ entries: [{ kind: "PHOTO", at, photoFileId: await uploadFile(f, "NURSERY_PHOTO") }] }),
  });
  const r = report.data;
  return (
    <section className="card" aria-label={t("nursery.childDay")}>
      <h2>{localized(child.fullName, i18n.language)} — {date(day)}</h2>
      <QueryState query={report}>
        {!r && !canWrite && <p className="muted">{t("nursery.noReport")}</p>}
        {canWrite ? (
          <div className="segmented" role="group" aria-label={t("nursery.mood")}>
            {MOODS.map((m) => <button key={m} className={`secondary${r?.mood === m ? " on" : ""}`} aria-pressed={r?.mood === m} onClick={() => save.mutate({ mood: m })}>{t(`nursery.moods.${m}`)}</button>)}
          </div>
        ) : r?.mood && <p>{t("nursery.mood")}: <strong>{t(`nursery.moods.${r.mood}`)}</strong></p>}
        <ul className="item-list">
          {r?.entries?.map((e) => (
            <li key={e.id}><span className="mono" dir="ltr">{e.at}</span> <span className="badge">{t(`nursery.kinds.${e.kind}`)}</span> {entryText(e)}{e.photoFileId && <Photo fileId={e.photoFileId} />}</li>
          ))}
        </ul>
        {r?.notes && <p className="pre">{r.notes}</p>}
        {canWrite && (
          <form className="row end" onSubmit={(e) => { e.preventDefault(); save.mutate({ entries: [{ kind: kind as "MEAL", at, data: note.trim() ? { note: note.trim() } : {} }] }); }}>
            <label className="field"><span>{t("nursery.kind")}</span><select value={kind} onChange={(e) => setKind(e.target.value)}>{ENTRY_KINDS.map((k) => <option key={k} value={k}>{t(`nursery.kinds.${k}`)}</option>)}</select></label>
            <label className="field"><span>{t("nursery.time")}</span><input type="time" required value={at} onChange={(e) => setAt(e.target.value)} /></label>
            <label className="field grow"><span>{t("nursery.note")}</span><input maxLength={500} value={note} onChange={(e) => setNote(e.target.value)} /></label>
            <button type="submit" disabled={save.isPending}>{t("nursery.addEntry")}</button>
            <label className="field"><span>{t("nursery.photo")}</span><input type="file" accept="image/jpeg,image/png" disabled={photo.isPending} onChange={(e) => { const f = e.target.files?.[0]; if (f) photo.mutate(f); e.target.value = ""; }} /></label>
          </form>
        )}
        <ErrorText error={save.error ?? photo.error} />
      </QueryState>
    </section>
  );
}

export function Photo({ fileId }: { fileId: string }) {
  const { t } = useTranslation();
  const url = useQuery({ queryKey: ["file", fileId], staleTime: 4 * 60_000, queryFn: () => fileUrl(fileId) });
  return url.data ? <img className="doc-image" style={{ maxInlineSize: "16rem", display: "block" }} src={url.data} alt={t("nursery.photo")} /> : null;
}

function Incidents({ child, canWrite }: { child: Student; canWrite: boolean }) {
  const { t, i18n } = useTranslation();
  const qc = useQueryClient();
  const list = useQuery({
    queryKey: ["nursery", "incidents", child.id],
    queryFn: async () => unwrap(await api.GET("/api/v1/nursery/incidents", { params: { query: { studentId: child.id! } } })) as Schemas["Incident"][],
  });
  const [form, setForm] = useState<{ kind: "INJURY"; description: string; actionTaken: string; notifyParentNow: boolean } | null>(null);
  const save = useMutation({
    mutationFn: async () => unwrap(await api.POST("/api/v1/nursery/incidents", { body: { ...form!, studentId: child.id!, at: new Date().toISOString() } })),
    onSuccess: () => { setForm(null); void qc.invalidateQueries({ queryKey: ["nursery", "incidents"] }); },
  });
  if (!canWrite && !list.data?.length) return null;
  return (
    <section className="card" aria-label={t("nursery.incidents")}>
      <h2>{t("nursery.incidents")}</h2>
      <QueryState query={list}>
        <ul className="item-list">
          {list.data?.map((i) => (
            <li key={i.id}><span className="badge">{t(`nursery.incidentKinds.${i.kind}`)}</span> <span className="muted">{formatInstant(i.at, i18n.language)}</span><p className="pre">{i.description}</p>{i.actionTaken && <p className="muted">{t("nursery.actionTaken")}: {i.actionTaken}</p>}</li>
          ))}
        </ul>
      </QueryState>
      {canWrite && !form && <button className="secondary" onClick={() => setForm({ kind: "INJURY", description: "", actionTaken: "", notifyParentNow: true })}>{t("nursery.addIncident")}</button>}
      {form && (
        <form onSubmit={(e) => { e.preventDefault(); save.mutate(); }}>
          <div className="row">
            <label className="field"><span>{t("nursery.kind")}</span><select value={form.kind} onChange={(e) => setForm({ ...form, kind: e.target.value as "INJURY" })}>{["INJURY", "ILLNESS", "BEHAVIOR", "MEDICATION", "OTHER"].map((k) => <option key={k} value={k}>{t(`nursery.incidentKinds.${k}`)}</option>)}</select></label>
            <label className="field grow"><span>{t("nursery.description")}</span><input required maxLength={2000} value={form.description} onChange={(e) => setForm({ ...form, description: e.target.value })} /></label>
            <label className="field grow"><span>{t("nursery.actionTaken")}</span><input maxLength={2000} value={form.actionTaken} onChange={(e) => setForm({ ...form, actionTaken: e.target.value })} /></label>
          </div>
          <label className="check"><input type="checkbox" checked={form.notifyParentNow} onChange={(e) => setForm({ ...form, notifyParentNow: e.target.checked })} />{t("nursery.notifyNow")}</label>
          <div className="actions"><button type="submit" disabled={save.isPending}>{t("common.save")}</button><button type="button" className="secondary" onClick={() => setForm(null)}>{t("common.cancel")}</button></div>
          <ErrorText error={save.error} />
        </form>
      )}
    </section>
  );
}

function Milestones({ child, canRate }: { child: Student; canRate: boolean }) {
  const { t, i18n } = useTranslation();
  const qc = useQueryClient();
  const [all, setAll] = useState(false);
  const list = useQuery({
    queryKey: ["nursery", "milestones", child.id],
    queryFn: async () => unwrap(await api.GET("/api/v1/nursery/milestones", { params: { query: { studentId: child.id! } } })) as Schemas["MilestoneProgress"][],
  });
  const rate = useMutation({
    mutationFn: async (b: { milestoneId: string; rating: (typeof RATINGS)[number] }) => unwrap(await api.POST("/api/v1/nursery/milestones", { body: { studentId: child.id!, ...b } })),
    onSuccess: () => qc.invalidateQueries({ queryKey: ["nursery", "milestones", child.id] }),
  });
  return (
    <section className="card" aria-label={t("nursery.milestones")}>
      <div className="page-head"><h2>{t("nursery.milestones")}</h2><label className="check"><input type="checkbox" checked={all} onChange={(e) => setAll(e.target.checked)} />{t("nursery.allAges")}</label></div>
      <QueryState query={list}>
        {list.data?.map((a, n) => {
          const shown = (a.milestones ?? []).filter((m) => all || m.due || m.rating);
          return shown.length === 0 ? null : (
            <div key={n}>
              <h3>{localized(a.skillArea!, i18n.language)}</h3>
              <ul className="list">
                {shown.map((m) => (
                  <li key={m.milestoneId}>
                    <span>{localized(m.description!, i18n.language)} <small className="muted">{t("nursery.months", { from: m.ageFromMonths, to: m.ageToMonths })}</small></span>
                    {canRate ? (
                      <span className="segmented" role="group" aria-label={localized(m.description!, i18n.language)}>
                        {RATINGS.map((x) => <button key={x} className={`secondary${m.rating === x ? " on" : ""}`} aria-pressed={m.rating === x} disabled={rate.isPending} onClick={() => rate.mutate({ milestoneId: m.milestoneId!, rating: x })}>{t(`nursery.ratings.${x}`)}</button>)}
                      </span>
                    ) : <span className="badge">{m.rating ? t(`nursery.ratings.${m.rating}`) : t("nursery.notRated")}</span>}
                  </li>
                ))}
              </ul>
            </div>
          );
        })}
      </QueryState>
      <ErrorText error={rate.error} />
    </section>
  );
}

function Settings() {
  const { t } = useTranslation();
  const qc = useQueryClient();
  const q = useQuery({ queryKey: ["nursery", "settings"], queryFn: async () => unwrap(await api.GET("/api/v1/nursery/settings")) as Schemas["NurserySettings"] });
  const save = useMutation({
    mutationFn: async (b: Schemas["NurserySettings"]) => unwrap(await api.PUT("/api/v1/nursery/settings", { body: b })) as Schemas["NurserySettings"],
    onSuccess: (s) => qc.setQueryData(["nursery", "settings"], s),
  });
  if (!q.data) return null;
  const s = q.data;
  return (
    <section className="card" aria-label={t("nursery.settings")}>
      <h2>{t("nursery.settings")}</h2>
      <div className="row end">
        <label className="check"><input type="checkbox" checked={s.autoSend} onChange={(e) => save.mutate({ ...s, autoSend: e.target.checked })} />{t("nursery.autoSend")}</label>
        <label className="field inline"><span>{t("nursery.sendAt")}</span><input type="time" key={s.sendAt} defaultValue={s.sendAt} onBlur={(e) => e.target.value && e.target.value !== s.sendAt && save.mutate({ ...s, sendAt: e.target.value })} /></label>
      </div>
      <ErrorText error={save.error} />
    </section>
  );
}
