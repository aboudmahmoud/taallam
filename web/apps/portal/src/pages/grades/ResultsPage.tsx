import { useState } from "react";
import { useTranslation } from "react-i18next";
import { useMutation, useQuery, useQueryClient } from "@tanstack/react-query";
import { api, fetchBlob, saveBlob, unwrap } from "../../api/client";
import { useAuth } from "../../auth/AuthProvider";
import { localized } from "../../i18n";
import { useSubjects } from "../../lib/academic";
import { downloadJobResult, etag } from "../../lib/exams";
import { useTeachingContext } from "../../lib/teaching";
import {
  CATEGORY_KEYS, parseMark, useGradingPeriods,
  type ComputedResult, type GradingScheme, type GradingSettings, type ReportCard, type SchemeCategory,
} from "../../lib/grading";
import { ErrorText, QueryState, useDateFormat } from "../../components/ui";
import { ChildTabs, useFamily } from "../../components/family";

/** Results (M16), report cards (M17) and, for families, the way into an appeal (M18). */
export function ResultsPage() {
  const { t } = useTranslation();
  const { can } = useAuth();
  const staff = can("grading:scheme:view");
  const [tab, setTab] = useState<"results" | "cards" | "schemes">("results");
  return (
    <>
      <div className="page-head"><h1>{t("results.title")}</h1></div>
      <div className="tabs" role="tablist">
        <button role="tab" aria-selected={tab === "results"} className={tab === "results" ? "tab active" : "tab"} onClick={() => setTab("results")}>{t("results.results")}</button>
        <button role="tab" aria-selected={tab === "cards"} className={tab === "cards" ? "tab active" : "tab"} onClick={() => setTab("cards")}>{t("results.reportCards")}</button>
        {staff && <button role="tab" aria-selected={tab === "schemes"} className={tab === "schemes" ? "tab active" : "tab"} onClick={() => setTab("schemes")}>{t("results.schemes")}</button>}
      </div>
      {tab === "results" && (staff ? <ClassResults /> : <MyResults />)}
      {tab === "cards" && <ReportCards staff={staff} />}
      {tab === "schemes" && <Schemes />}
    </>
  );
}

const pct = (n: number | null | undefined) => (n == null ? "—" : `${Number(n).toFixed(2)}%`);

function MyResults() {
  const { t, i18n } = useTranslation();
  const { can } = useAuth();
  const subjects = useSubjects();
  const names = new Map((subjects.data ?? []).map((s) => [s.id, s.name]));
  const [appealing, setAppealing] = useState<ComputedResult | null>(null);
  const fmt = useDateFormat();
  const home = useFamily();
  const [view, setView] = useState<"periods" | "exams">("periods");
  const [shown, setShown] = useState(20);
  const studentId = home.child?.id;
  const list = useQuery({
    queryKey: ["results", "mine", studentId],
    enabled: !home.parent || !!studentId,
    queryFn: async () => unwrap(await api.GET("/api/v1/results", { params: { query: { studentId } } })) as ComputedResult[],
  });
  // The year, terms and months say how the student does; the single exams are a list of their own, the newest first.
  const order = ["YEAR", "TERM", "MONTH", "RANGE"];
  const rows = (list.data ?? []).filter((r) => (r.periodKind === "EXAM") === (view === "exams"))
    .sort((a, b) => order.indexOf(a.periodKind!) - order.indexOf(b.periodKind!) || (b.heldOn ?? b.from ?? "").localeCompare(a.heldOn ?? a.from ?? ""));
  const paper = useMutation({
    mutationFn: async (r: ComputedResult) => {
      const { blob, fileName } = await fetchBlob(`/api/v1/results/exams/${r.periodRef}/students/${r.studentId}/paper?lang=${i18n.language}`);
      saveBlob(blob, fileName ?? "result.pdf");
    },
  });
  return (
    <section className="card">
      <ChildTabs family={home} />
      <div className="tabs" role="group" aria-label={t("results.period")}>
        {(["periods", "exams"] as const).map((v) => <button type="button" key={v} aria-pressed={view === v} className={view === v ? "tab active" : "tab"} onClick={() => setView(v)}>{t(`results.view.${v}`)}</button>)}
      </div>
      <QueryState query={list}>
        {rows.length === 0 ? <p className="muted">{t("results.none")}</p> : (
          <table className="table" aria-label={t("results.results")}>
            <thead><tr><th>{t("results.subject")}</th><th>{t("results.period")}</th><th>{t("results.percent")}</th><th>{t("results.grade")}</th><th>{t("results.rank")}</th><th>{t("results.classAverage")}</th><th /></tr></thead>
            <tbody>
              {rows.slice(0, shown).map((r) => (
                <tr key={`${r.studentId}-${r.subjectId}-${r.periodKind}-${r.periodRef}`}>
                  <td>{localized(names.get(r.subjectId), i18n.language)}</td>
                  <td>{r.title ? localized(r.title, i18n.language) : t(`results.kinds.${r.periodKind}`)}{r.heldOn && <small className="muted"> {fmt(r.heldOn)}</small>}</td>
                  <td>{pct(r.percent)}{r.status === "INCOMPLETE" && <span className="badge warn">{t("results.incomplete")}</span>}</td>
                  <td>{r.letter ?? (r.passed == null ? "—" : t(r.passed ? "results.passed" : "results.failed"))}</td>
                  <td>{r.classRank != null ? `${r.classRank} / ${r.classSize}` : "—"}</td>
                  <td>{pct(r.classAverage)}</td>
                  <td>
                    {r.periodKind === "EXAM" && <button className="small secondary" disabled={paper.isPending} onClick={() => paper.mutate(r)}>{t("results.paper")}</button>}
                    {r.periodKind === "EXAM" && can("grading:appeal:create") && <button className="small secondary" onClick={() => setAppealing(r)}>{t("appeals.file")}</button>}
                  </td>
                </tr>
              ))}
            </tbody>
          </table>
        )}
        {rows.length > shown && <div className="actions"><button className="secondary" onClick={() => setShown(shown + 20)}>{t("common.more")}</button></div>}
      </QueryState>
      <ErrorText error={paper.error} />
      {appealing && <FileAppeal result={appealing} onDone={() => setAppealing(null)} />}
    </section>
  );
}

function FileAppeal({ result, onDone }: { result: ComputedResult; onDone: () => void }) {
  const { t } = useTranslation();
  const qc = useQueryClient();
  const [reason, setReason] = useState("");
  const file = useMutation({
    mutationFn: async () => unwrap(await api.POST("/api/v1/appeals", { body: { assessmentId: result.periodRef!, studentId: result.studentId!, reason } })),
    onSuccess: () => void qc.invalidateQueries({ queryKey: ["appeals"] }),
  });
  if (file.data) {
    return (
      <div role="status" className="card">
        <p>{t(file.data.status === "AWAITING_PAYMENT" ? "appeals.awaitingPayment" : "appeals.filed", { fee: file.data.fee ? (file.data.fee.amountMinor / 100).toFixed(2) : "" })}</p>
        <button onClick={onDone}>{t("common.close")}</button>
      </div>
    );
  }
  return (
    <form className="card" onSubmit={(e) => { e.preventDefault(); file.mutate(); }}>
      <h3>{t("appeals.file")}</h3>
      <label className="field"><span>{t("appeals.reason")}</span><textarea dir="auto" rows={4} minLength={10} maxLength={2000} required value={reason} onChange={(e) => setReason(e.target.value)} /></label>
      <div className="actions">
        <button type="submit" disabled={file.isPending || reason.trim().length < 10}>{t("appeals.send")}</button>
        <button type="button" className="secondary" onClick={onDone}>{t("common.cancel")}</button>
      </div>
      <ErrorText error={file.error} />
    </form>
  );
}

function ClassResults() {
  const { t, i18n } = useTranslation();
  const ctx = useTeachingContext();
  const periods = useGradingPeriods(ctx.year?.id);
  const subjects = useSubjects();
  const [classId, setClassId] = useState("");
  const [subjectId, setSubjectId] = useState("");
  const [periodRef, setPeriodRef] = useState("");
  const list = useQuery({
    queryKey: ["results", classId, subjectId, periodRef],
    enabled: !!classId,
    queryFn: async () => unwrap(await api.GET("/api/v1/results", {
      params: { query: { classId, subjectId: subjectId || undefined, periodKind: periodRef ? "MONTH" : undefined, periodRef: periodRef || undefined } },
    })) as ComputedResult[],
  });
  const names = new Map((subjects.data ?? []).map((s) => [s.id, s.name]));
  const rows = (list.data ?? []).filter((r) => r.periodKind !== "EXAM" || !periodRef).slice().sort((a, b) => (a.classRank ?? 1e9) - (b.classRank ?? 1e9));
  return (
    <section className="card">
      <div className="row">
        <label className="field"><span>{t("results.class")}</span>
          <select value={classId} onChange={(e) => setClassId(e.target.value)}>
            <option value="">—</option>
            {(ctx.classes.data ?? []).map((c) => <option key={c.id} value={c.id}>{localized(c.name, i18n.language)}</option>)}
          </select>
        </label>
        <label className="field"><span>{t("results.subject")}</span>
          <select value={subjectId} onChange={(e) => setSubjectId(e.target.value)}>
            <option value="">{t("common.all")}</option>
            {(subjects.data ?? []).map((s) => <option key={s.id} value={s.id}>{localized(s.name, i18n.language)}</option>)}
          </select>
        </label>
        <label className="field"><span>{t("results.period")}</span>
          <select value={periodRef} onChange={(e) => setPeriodRef(e.target.value)}>
            <option value="">{t("common.all")}</option>
            {(periods.data ?? []).map((p) => <option key={p.id} value={p.id}>{localized(p.name, i18n.language)}</option>)}
          </select>
        </label>
      </div>
      {classId && (
        <QueryState query={list}>
          {rows.length === 0 ? <p className="muted">{t("results.none")}</p> : (
            <table className="table" aria-label={t("results.results")}>
              <thead><tr><th>{t("results.rank")}</th><th>{t("homework.student")}</th><th>{t("results.subject")}</th><th>{t("results.period")}</th><th>{t("results.percent")}</th><th>{t("results.grade")}</th><th>{t("results.published")}</th></tr></thead>
              <tbody>
                {rows.map((r) => (
                  <tr key={`${r.studentId}-${r.subjectId}-${r.periodKind}-${r.periodRef}`}>
                    <td>{r.classRank ?? "—"}</td>
                    <td dir="ltr">{r.studentId?.slice(0, 8)}</td>
                    <td>{localized(names.get(r.subjectId), i18n.language)}</td>
                    <td>{t(`results.kinds.${r.periodKind}`)}</td>
                    <td>{pct(r.percent)}</td>
                    <td>{r.letter ?? (r.passed == null ? "—" : t(r.passed ? "results.passed" : "results.failed"))}</td>
                    <td>{r.published ? "✓" : t("results.preview")}</td>
                  </tr>
                ))}
              </tbody>
            </table>
          )}
        </QueryState>
      )}
    </section>
  );
}

function ReportCards({ staff }: { staff: boolean }) {
  const { t, i18n } = useTranslation();
  const { can } = useAuth();
  const fmt = useDateFormat();
  const ctx = useTeachingContext();
  const periods = useGradingPeriods(ctx.year?.id);
  const [periodId, setPeriodId] = useState("");
  const [classIds, setClassIds] = useState<string[]>([]);
  const cards = useQuery({ queryKey: ["report-cards"], queryFn: async () => unwrap(await api.GET("/api/v1/report-cards", { params: { query: {} } })) as ReportCard[], enabled: !staff });
  const generate = useMutation({
    mutationFn: async () => unwrap(await api.POST("/api/v1/report-cards", { body: { gradingPeriodId: periodId, classIds, locale: i18n.language as "ar" | "en" } })),
  });
  const download = useMutation({ mutationFn: (fileId: string) => downloadJobResult(fileId) });
  const periodName = new Map((periods.data ?? []).map((p) => [p.id, p.name]));
  return (
    <section className="card">
      {staff && can("grading:report-card:generate") && (
        <form onSubmit={(e) => { e.preventDefault(); generate.mutate(); }}>
          <div className="row">
            <label className="field"><span>{t("results.period")}</span>
              <select required value={periodId} onChange={(e) => setPeriodId(e.target.value)}>
                <option value="">—</option>
                {(periods.data ?? []).map((p) => <option key={p.id} value={p.id}>{localized(p.name, i18n.language)}</option>)}
              </select>
            </label>
          </div>
          <fieldset className="row">
            <legend>{t("online.classes")}</legend>
            {(ctx.classes.data ?? []).map((c) => (
              <label key={c.id} className="check">
                <input type="checkbox" checked={classIds.includes(c.id!)} onChange={(e) => setClassIds(e.target.checked ? [...classIds, c.id!] : classIds.filter((x) => x !== c.id))} />
                {localized(c.name, i18n.language)}
              </label>
            ))}
          </fieldset>
          <button type="submit" disabled={generate.isPending || !periodId || classIds.length === 0}>{t("results.generate")}</button>
          {generate.data && <p role="status">{t("results.generating")}</p>}
          <ErrorText error={generate.error} />
        </form>
      )}
      {!staff && (
        <QueryState query={cards}>
          {(cards.data ?? []).length === 0 ? <p className="muted">{t("results.noCards")}</p> : (
            <table className="table" aria-label={t("results.reportCards")}>
              <thead><tr><th>{t("results.period")}</th><th>{t("results.revision")}</th><th>{t("results.issued")}</th><th /></tr></thead>
              <tbody>
                {(cards.data ?? []).map((c) => (
                  <tr key={c.id}>
                    <td>{localized(periodName.get(c.gradingPeriodId), i18n.language) || "—"}</td>
                    <td>{c.revision}{c.reason ? ` — ${c.reason}` : ""}</td>
                    <td>{fmt(c.releasedAt)}</td>
                    <td><button className="small" disabled={download.isPending} onClick={() => download.mutate(c.fileId!)}>{t("results.download")}</button></td>
                  </tr>
                ))}
              </tbody>
            </table>
          )}
        </QueryState>
      )}
      <ErrorText error={download.error} />
    </section>
  );
}

type SchemeDraft = Omit<GradingScheme, "categories"> & { categories: SchemeCategory[] };

/** Weights must add up to 100 and each category may appear once. */
export function schemeProblems(s: SchemeDraft): string[] {
  const out: string[] = [];
  const total = s.categories.reduce((sum, c) => sum + Number(c.weight || 0), 0);
  if (Math.abs(total - 100) > 0.001) out.push("weights");
  if (new Set(s.categories.map((c) => c.key)).size !== s.categories.length) out.push("duplicate");
  if (s.categories.length === 0) out.push("empty");
  return out;
}

function Schemes() {
  const { t, i18n } = useTranslation();
  const { can } = useAuth();
  const qc = useQueryClient();
  const ctx = useTeachingContext();
  const subjects = useSubjects();
  const yearId = ctx.year?.id;
  const list = useQuery({
    queryKey: ["schemes", yearId], enabled: !!yearId,
    queryFn: async () => unwrap(await api.GET("/api/v1/grading-schemes", { params: { query: { academicYearId: yearId! } } })) as GradingScheme[],
  });
  const blank = (): SchemeDraft => ({
    academicYearId: yearId!, scaleKind: "PERCENT", passThreshold: 50, rounding: "HALF_UP", decimals: 2, rankMethod: "COMPETITION", absentPolicy: "ZERO", excusedPolicy: "EXCLUDE",
    categories: [{ key: "MONTHLY", name: { ar: "الامتحانات الشهرية" }, weight: 60, aggregation: "AVERAGE" }, { key: "CLASSWORK", name: { ar: "أعمال السنة" }, weight: 40, aggregation: "AVERAGE" }],
  });
  const [draft, setDraft] = useState<SchemeDraft | null>(null);
  const problems = draft ? schemeProblems(draft) : [];
  const save = useMutation({
    mutationFn: async () => draft!.id
      ? unwrap(await api.PUT("/api/v1/grading-schemes/{id}", { params: { path: { id: draft!.id! }, header: etag(draft!.version) }, body: draft! }))
      : unwrap(await api.POST("/api/v1/grading-schemes", { body: draft! })),
    onSuccess: () => { setDraft(null); void qc.invalidateQueries({ queryKey: ["schemes", yearId] }); },
  });
  const cat = (i: number, patch: Partial<SchemeCategory>) => setDraft({ ...draft!, categories: draft!.categories.map((c, j) => (j === i ? { ...c, ...patch } : c)) });
  return (
    <>
      <section className="card">
        <QueryState query={list}>
          {(list.data ?? []).length === 0 ? <p className="muted">{t("results.noSchemes")}</p> : (
            <table className="table" aria-label={t("results.schemes")}>
              <thead><tr><th>{t("results.subject")}</th><th>{t("results.scale")}</th><th>{t("results.categories")}</th><th>{t("results.version")}</th><th /></tr></thead>
              <tbody>
                {(list.data ?? []).map((s) => (
                  <tr key={s.id}>
                    <td>{s.subjectId ? localized((subjects.data ?? []).find((x) => x.id === s.subjectId)?.name, i18n.language) : t("results.allSubjects")}</td>
                    <td>{t(`results.scales.${s.scaleKind}`)}</td>
                    <td>{(s.categories ?? []).map((c) => `${t(`grades.categories.${c.key}`)} ${c.weight}%`).join("، ")}</td>
                    <td>{s.schemeVersion}</td>
                    <td>{can("grading:scheme:update") && <button className="small secondary" onClick={() => setDraft({ ...s, categories: [...(s.categories ?? [])] })}>{t("common.edit")}</button>}</td>
                  </tr>
                ))}
              </tbody>
            </table>
          )}
        </QueryState>
        {!draft && can("grading:scheme:create") && yearId && <button onClick={() => setDraft(blank())}>{t("results.newScheme")}</button>}
      </section>
      {draft && (
        <form className="card" onSubmit={(e) => { e.preventDefault(); save.mutate(); }}>
          <h2>{draft.id ? t("common.edit") : t("results.newScheme")}</h2>
          <div className="row">
            <label className="field"><span>{t("results.subject")}</span>
              <select value={draft.subjectId ?? ""} onChange={(e) => setDraft({ ...draft, subjectId: e.target.value || undefined })}>
                <option value="">{t("results.allSubjects")}</option>
                {(subjects.data ?? []).map((s) => <option key={s.id} value={s.id}>{localized(s.name, i18n.language)}</option>)}
              </select>
            </label>
            <label className="field"><span>{t("results.scale")}</span>
              <select value={draft.scaleKind} onChange={(e) => setDraft({ ...draft, scaleKind: e.target.value as SchemeDraft["scaleKind"] })}>
                {(["PERCENT", "LETTER", "GPA", "PASS_FAIL"] as const).map((k) => <option key={k} value={k}>{t(`results.scales.${k}`)}</option>)}
              </select>
            </label>
            <label className="field"><span>{t("results.passThreshold")}</span><input inputMode="decimal" value={String(draft.passThreshold ?? "")} onChange={(e) => setDraft({ ...draft, passThreshold: parseMark(e.target.value) ?? 0 })} /></label>
            <label className="field"><span>{t("results.absentPolicy")}</span>
              <select value={draft.absentPolicy} onChange={(e) => setDraft({ ...draft, absentPolicy: e.target.value as SchemeDraft["absentPolicy"] })}>
                {(["ZERO", "EXCLUDE", "MAKEUP_REQUIRED"] as const).map((k) => <option key={k} value={k}>{t(`results.absent.${k}`)}</option>)}
              </select>
            </label>
            <label className="field"><span>{t("results.rankMethod")}</span>
              <select value={draft.rankMethod} onChange={(e) => setDraft({ ...draft, rankMethod: e.target.value as SchemeDraft["rankMethod"] })}>
                {(["COMPETITION", "DENSE", "NONE"] as const).map((k) => <option key={k} value={k}>{t(`results.ranks.${k}`)}</option>)}
              </select>
            </label>
          </div>
          <table className="table" aria-label={t("results.categories")}>
            <thead><tr><th>{t("grades.category")}</th><th>{t("results.weight")}</th><th>{t("results.aggregation")}</th><th /></tr></thead>
            <tbody>
              {draft.categories.map((c, i) => (
                <tr key={i}>
                  <td>
                    <select aria-label={t("grades.category")} value={c.key} onChange={(e) => cat(i, { key: e.target.value as SchemeCategory["key"], name: { ar: t(`grades.categories.${e.target.value}`) } })}>
                      {CATEGORY_KEYS.map((k) => <option key={k} value={k}>{t(`grades.categories.${k}`)}</option>)}
                    </select>
                  </td>
                  <td><input aria-label={t("results.weightFor", { n: i + 1 })} inputMode="decimal" size={5} value={String(c.weight)} onChange={(e) => cat(i, { weight: parseMark(e.target.value) ?? 0 })} /></td>
                  <td>
                    <select aria-label={t("results.aggregation")} value={c.aggregation} onChange={(e) => cat(i, { aggregation: e.target.value as SchemeCategory["aggregation"] })}>
                      {(["AVERAGE", "SUM", "BEST_OF_N", "DROP_LOWEST_N", "LATEST"] as const).map((k) => <option key={k} value={k}>{t(`results.aggregations.${k}`)}</option>)}
                    </select>
                    {(c.aggregation === "BEST_OF_N" || c.aggregation === "DROP_LOWEST_N") && <input aria-label="n" inputMode="numeric" size={3} value={String(c.n ?? "")} onChange={(e) => cat(i, { n: parseMark(e.target.value) ?? undefined })} />}
                  </td>
                  <td><button type="button" className="small secondary" onClick={() => setDraft({ ...draft, categories: draft.categories.filter((_, j) => j !== i) })}>{t("common.remove")}</button></td>
                </tr>
              ))}
            </tbody>
          </table>
          <button type="button" className="secondary" onClick={() => setDraft({ ...draft, categories: [...draft.categories, { key: "CUSTOM", name: { ar: t("grades.categories.CUSTOM") }, weight: 0, aggregation: "AVERAGE" }] })}>{t("results.addCategory")}</button>
          {problems.map((p) => <p key={p} className="error" role="alert">{t(`results.problems.${p}`)}</p>)}
          <div className="actions">
            <button type="submit" disabled={save.isPending || problems.length > 0}>{t("common.save")}</button>
            <button type="button" className="secondary" onClick={() => setDraft(null)}>{t("common.cancel")}</button>
          </div>
          <ErrorText error={save.error} />
        </form>
      )}
      {can("grading:scheme:update") && <AppealSettings />}
    </>
  );
}

function AppealSettings() {
  const { t } = useTranslation();
  const qc = useQueryClient();
  const settings = useQuery({ queryKey: ["grading-settings"], queryFn: async () => unwrap(await api.GET("/api/v1/grading/settings")) as GradingSettings });
  const [form, setForm] = useState<{ days: string; fee: string } | null>(null);
  const shown = form ?? { days: String(settings.data?.appealWindowDays ?? 7), fee: ((settings.data?.appealFeeMinor ?? 0) / 100).toFixed(2) };
  const save = useMutation({
    mutationFn: async () => unwrap(await api.PUT("/api/v1/grading/settings", {
      body: { appealWindowDays: parseMark(shown.days) ?? 7, appealFeeMinor: Math.round((parseMark(shown.fee) ?? 0) * 100), currency: settings.data?.currency ?? "EGP" },
    })),
    onSuccess: (s) => { setForm(null); qc.setQueryData(["grading-settings"], s); },
  });
  return (
    <form className="card" onSubmit={(e) => { e.preventDefault(); save.mutate(); }}>
      <h2>{t("results.appealSettings")}</h2>
      <QueryState query={settings}>
        <div className="row">
          <label className="field"><span>{t("results.appealWindow")}</span><input inputMode="numeric" value={shown.days} onChange={(e) => setForm({ ...shown, days: e.target.value })} /></label>
          <label className="field"><span>{t("results.appealFee", { currency: settings.data?.currency ?? "EGP" })}</span><input inputMode="decimal" value={shown.fee} onChange={(e) => setForm({ ...shown, fee: e.target.value })} /></label>
        </div>
        <button type="submit" disabled={save.isPending || !form}>{t("common.save")}</button>
        <ErrorText error={save.error} />
      </QueryState>
    </form>
  );
}
