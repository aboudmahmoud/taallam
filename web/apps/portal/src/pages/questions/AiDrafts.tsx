import { useState } from "react";
import { useTranslation } from "react-i18next";
import { useMutation, useQuery, useQueryClient } from "@tanstack/react-query";
import { api, unwrap, type Schemas } from "../../api/client";
import { isFinished, useJob } from "../../api/jobs";
import { useAuth } from "../../auth/AuthProvider";
import { ErrorText, QueryState } from "../../components/ui";
import { localized } from "../../i18n";
import { useSubjects } from "../../lib/academic";
import { useTeachingContext, type Syllabus } from "../../lib/teaching";

type Settings = Schemas["AiSettings"];
const TYPES = ["SINGLE_CHOICE", "MULTIPLE_CHOICE", "TRUE_FALSE", "FILL_BLANK", "SHORT_ANSWER", "NUMERIC", "MATCHING", "ORDERING", "ESSAY"] as const satisfies readonly Schemas["QuestionType"][];

/** AI question drafts: the institution accepts the terms once; drafts then wait in the bank until a person approves them. */
export function AiDrafts({ onBack }: { onBack: () => void }) {
  const { t } = useTranslation();
  const settings = useQuery({ queryKey: ["ai-settings"], queryFn: async () => unwrap(await api.GET("/api/v1/ai/settings")) as Settings });
  const s = settings.data;
  return (
    <>
      <div className="page-head"><h1>{t("ai.title")}</h1><button className="secondary" onClick={onBack}>{t("questions.back")}</button></div>
      <QueryState query={settings}>
        {s && !s.configured && <p className="card hint">{t("errors.ai-not-configured")}</p>}
        {s && <Terms settings={s} />}
        {s?.configured && s.accepted && <Generate settings={s} onBack={onBack} />}
      </QueryState>
    </>
  );
}

function Terms({ settings }: { settings: Settings }) {
  const { t } = useTranslation();
  const { can } = useAuth();
  const qc = useQueryClient();
  const owner = can("tenancy:settings:update");
  const [limit, setLimit] = useState(String(settings.dailyLimit));
  const accept = useMutation({
    mutationFn: async () => unwrap(await api.PUT("/api/v1/ai/settings", { body: { termsVersion: settings.termsVersion, dailyLimit: Number(limit) } })) as Settings,
    onSuccess: (s) => qc.setQueryData(["ai-settings"], s),
  });
  const withdraw = useMutation({ mutationFn: async () => unwrap(await api.DELETE("/api/v1/ai/settings")), onSuccess: () => qc.invalidateQueries({ queryKey: ["ai-settings"] }) });
  if (settings.accepted && !owner) return null;
  return (
    <details className="card" open={!settings.accepted}>
      <summary>{settings.accepted ? t("ai.settings") : t("ai.terms")}</summary>
      <ul>{(["sent", "never", "where", "review"] as const).map((k) => <li key={k}>{t(`ai.term.${k}`)}</li>)}</ul>
      {!owner ? <p className="hint">{t("ai.askOwner")}</p> : (
        <form className="row end" onSubmit={(e) => { e.preventDefault(); accept.mutate(); }}>
          <label className="field"><span>{t("ai.dailyLimit")}</span><input required type="number" min={1} max={1000} value={limit} onChange={(e) => setLimit(e.target.value)} /></label>
          <button type="submit" disabled={accept.isPending}>{settings.accepted ? t("common.save") : t("ai.accept")}</button>
          {settings.accepted && <button type="button" className="secondary" disabled={withdraw.isPending} onClick={() => withdraw.mutate()}>{t("ai.withdraw")}</button>}
        </form>
      )}
      <ErrorText error={accept.error ?? withdraw.error} />
    </details>
  );
}

function Generate({ settings, onBack }: { settings: Settings; onBack: () => void }) {
  const { t, i18n } = useTranslation();
  const l = (x: { ar: string; en?: string | null } | undefined) => localized(x, i18n.language);
  const qc = useQueryClient();
  const ctx = useTeachingContext();
  const subjects = useSubjects();
  const [pair, setPair] = useState("");
  const [lessonId, setLessonId] = useState("");
  const [types, setTypes] = useState<(typeof TYPES)[number][]>(["SINGLE_CHOICE", "TRUE_FALSE"]);
  const [form, setForm] = useState({ count: "5", difficulty: "", language: "ar" });
  const [jobId, setJobId] = useState<string | null>(null);
  // One choice per subject and grade the caller teaches (or sees).
  const gradeOf = new Map(ctx.classes.data?.map((c) => [c.id, c]));
  const pairs = new Map<string, string>();
  ctx.assignments.data?.forEach((a) => {
    const c = gradeOf.get(a.classSectionId);
    if (c) pairs.set(`${a.subjectId}|${c.gradeNodeId}`, `${l(subjects.data?.find((s) => s.id === a.subjectId)?.name)} — ${l(c.name)}`);
  });
  const [subjectId, gradeNodeId] = (pair || [...pairs.keys()][0] || "").split("|");
  const syllabus = useQuery({
    queryKey: ["syllabus-for-ai", subjectId, gradeNodeId, ctx.year?.id],
    enabled: !!subjectId && !!gradeNodeId && !!ctx.year,
    queryFn: async () => {
      const found = unwrap(await api.GET("/api/v1/syllabi", { params: { query: { subjectId, gradeNodeId, academicYearId: ctx.year!.id } } })) as Syllabus[];
      return found[0] ? (unwrap(await api.GET("/api/v1/syllabi/{id}", { params: { path: { id: found[0].id! } } })) as Syllabus) : null;
    },
  });
  const ask = useMutation({
    mutationFn: async () =>
      unwrap(await api.POST("/api/v1/questions/ai-drafts", {
        body: { lessonId, count: Number(form.count), types, language: form.language as "ar", ...(form.difficulty ? { difficulty: Number(form.difficulty) } : {}) },
      })) as Schemas["Job"],
    onSuccess: (j) => { setJobId(j.id!); void qc.invalidateQueries({ queryKey: ["ai-settings"] }); },
  });
  const job = useJob(jobId);
  const done = isFinished(job.data);
  const result = job.data?.result as { created?: number; dropped?: number } | undefined;
  const problem = (job.data as { error?: { code?: string } } | undefined)?.error?.code;
  return (
    <form className="card" onSubmit={(e) => { e.preventDefault(); setJobId(null); ask.mutate(); }}>
      <p className="muted">{t("ai.used", { used: settings.usedToday, limit: settings.dailyLimit })}</p>
      <div className="row">
        <label className="field"><span>{t("ai.subject")}</span><select value={pair || [...pairs.keys()][0]} onChange={(e) => { setPair(e.target.value); setLessonId(""); }}>{[...pairs].map(([k, v]) => <option key={k} value={k}>{v}</option>)}</select></label>
        <label className="field grow"><span>{t("ai.lesson")}</span>
          <select required value={lessonId} onChange={(e) => setLessonId(e.target.value)}>
            <option value="">—</option>
            {syllabus.data?.units?.map((u) => <optgroup key={u.id} label={l(u.title)}>{u.lessons?.map((x) => <option key={x.id} value={x.id}>{l(x.title)}</option>)}</optgroup>)}
          </select>
          {syllabus.data === null && <small>{t("ai.noSyllabus")}</small>}
        </label>
        <label className="field"><span>{t("ai.count")}</span><input required type="number" min={1} max={20} value={form.count} onChange={(e) => setForm({ ...form, count: e.target.value })} /></label>
        <label className="field"><span>{t("questions.difficulty")}</span><select value={form.difficulty} onChange={(e) => setForm({ ...form, difficulty: e.target.value })}><option value="">{t("ai.mixed")}</option>{[1, 2, 3, 4, 5].map((d) => <option key={d} value={d}>{d}</option>)}</select></label>
        <label className="field"><span>{t("addons.language")}</span><select value={form.language} onChange={(e) => setForm({ ...form, language: e.target.value })}><option value="ar">العربية</option><option value="en">English</option></select></label>
      </div>
      <div className="chips" role="group" aria-label={t("questions.type")}>{TYPES.map((x) => <label key={x} className="check"><input type="checkbox" checked={types.includes(x)} onChange={() => setTypes(types.includes(x) ? types.filter((y) => y !== x) : [...types, x])} />{t(`questions.types.${x}`)}</label>)}</div>
      <button type="submit" disabled={!lessonId || types.length === 0 || ask.isPending || (!!jobId && !done)}>{t("ai.generate")}</button>
      <ErrorText error={ask.error ?? job.error ?? syllabus.error} />
      {jobId && !done && <p className="hint" role="status">{t("ai.working")}</p>}
      {done && job.data?.status === "SUCCEEDED" && (
        <div role="status"><p className="success">{t("ai.created", { count: result?.created ?? 0 })}{!!result?.dropped && ` ${t("ai.dropped", { count: result.dropped })}`}</p>
          <button type="button" className="secondary" onClick={() => { void qc.invalidateQueries({ queryKey: ["questions"] }); onBack(); }}>{t("ai.review")}</button></div>
      )}
      {done && job.data?.status !== "SUCCEEDED" && <p className="error" role="alert">{t(`errors.${problem}`, { defaultValue: t("ai.failed") })}</p>}
    </form>
  );
}
