import { useState } from "react";
import { useTranslation } from "react-i18next";
import { useMutation, useQuery, useQueryClient } from "@tanstack/react-query";
import { api, unwrap, type Schemas } from "../../api/client";
import { useAuth } from "../../auth/AuthProvider";
import { localized } from "../../i18n";
import { ErrorText, QueryState, today, useDateFormat } from "../../components/ui";

type Plan = Schemas["ImprovementPlan"];
type Goal = NonNullable<Plan["goals"]>[number];

/** Problems of a plan before saving: dates in order, at least one described goal. */
export function planProblems(p: Pick<Plan, "startsOn" | "reviewsOn" | "goals">): string[] {
  const out: string[] = [];
  if (!p.startsOn || !p.reviewsOn || p.reviewsOn < p.startsOn) out.push("dates");
  if (!p.goals?.length) out.push("goals");
  else if (p.goals.some((g) => !g.description?.ar?.trim())) out.push("description");
  return out;
}

/** Improvement plans (R10.4): staff write and review them; families see the ones shared with them. */
export function PlansPage() {
  const { t, i18n } = useTranslation();
  const { can } = useAuth();
  const fmt = useDateFormat();
  const [editing, setEditing] = useState<Plan | null>(null);
  const list = useQuery({ queryKey: ["plans"], queryFn: async () => unwrap(await api.GET("/api/v1/improvement-plans", { params: { query: {} } })) });
  const students = useQuery({
    queryKey: ["plan-students"],
    queryFn: async () => unwrap(await api.GET("/api/v1/students", { params: { query: { limit: 200 } } })).items ?? [],
    enabled: can("support:improvement-plan:create"),
  });
  if (editing) return <PlanForm plan={editing} students={students.data ?? []} onDone={() => setEditing(null)} />;
  return (
    <>
      <div className="page-head">
        <h1>{t("plans.title")}</h1>
        {can("support:improvement-plan:create") && (
          <button onClick={() => setEditing({ studentId: "", startsOn: today(), reviewsOn: today(), parentVisible: false, goals: [{ description: { ar: "" }, status: "OPEN", followUps: [] }] })}>
            {t("plans.new")}
          </button>
        )}
      </div>
      <section className="card">
        <QueryState query={list}>
          {(list.data ?? []).length === 0 ? <p className="muted">{t("plans.none")}</p> : (
            <ul className="plain">
              {(list.data ?? []).map((p) => (
                <li key={p.id} className="card">
                  <strong>{p.studentName}</strong> — <span className="badge">{t(`plans.status.${p.status}`)}</span>
                  <p className="muted small">{t("plans.owner")}: {p.ownerName} · {t("plans.reviewsOn")}: {fmt(p.reviewsOn)} {p.parentVisible && `· ${t("plans.visible")}`}</p>
                  <ol>
                    {(p.goals ?? []).map((g) => (
                      <li key={g.id}>
                        {localized(g.description, i18n.language)} {g.measure && <span className="muted">({g.measure})</span>}{" "}
                        <span className="badge">{t(`plans.goalStatus.${g.status}`)}</span>
                        {(g.followUps ?? []).length > 0 && (
                          <ul>{(g.followUps ?? []).map((f, i) => <li key={i} className="small">{fmt(f.dueOn)}{f.doneOn ? ` ✓ ${fmt(f.doneOn)}` : ""}{f.note ? ` — ${f.note}` : ""}</li>)}</ul>
                        )}
                      </li>
                    ))}
                  </ol>
                  {can("support:improvement-plan:update") && <button className="secondary" onClick={() => setEditing(p)}>{t("plans.edit")}</button>}
                </li>
              ))}
            </ul>
          )}
        </QueryState>
      </section>
    </>
  );
}

function PlanForm({ plan, students, onDone }: { plan: Plan; students: { id?: string; fullName?: { ar: string; en?: string } }[]; onDone: () => void }) {
  const { t, i18n } = useTranslation();
  const qc = useQueryClient();
  const [p, setP] = useState<Plan>(plan);
  const problems = planProblems(p);
  const save = useMutation({
    mutationFn: async () =>
      p.id
        ? unwrap(await api.PUT("/api/v1/improvement-plans/{id}", { params: { path: { id: p.id }, header: { "If-Match": `"${p.version}"` } }, body: p }))
        : unwrap(await api.POST("/api/v1/improvement-plans", { body: p })),
    onSuccess: () => {
      void qc.invalidateQueries({ queryKey: ["plans"] });
      onDone();
    },
  });
  const setGoal = (i: number, g: Partial<Goal>) => setP({ ...p, goals: (p.goals ?? []).map((x, j) => (j === i ? { ...x, ...g } : x)) });
  return (
    <>
      <div className="page-head">
        <h1>{p.id ? t("plans.edit") : t("plans.new")}</h1>
        <button className="secondary" onClick={onDone}>{t("common.cancel")}</button>
      </div>
      <section className="card">
        <form onSubmit={(e) => { e.preventDefault(); if (problems.length === 0) save.mutate(); }}>
          {!p.id && (
            <label className="field">
              <span>{t("plans.student")}</span>
              <select required value={p.studentId} onChange={(e) => setP({ ...p, studentId: e.target.value })}>
                <option value="">—</option>
                {students.map((s) => <option key={s.id} value={s.id}>{localized(s.fullName, i18n.language)}</option>)}
              </select>
            </label>
          )}
          <label className="field"><span>{t("plans.startsOn")}</span><input type="date" value={p.startsOn} onChange={(e) => setP({ ...p, startsOn: e.target.value })} /></label>
          <label className="field"><span>{t("plans.reviewsOn")}</span><input type="date" value={p.reviewsOn} onChange={(e) => setP({ ...p, reviewsOn: e.target.value })} /></label>
          {p.id && (
            <label className="field">
              <span>{t("plans.statusLabel")}</span>
              <select value={p.status} onChange={(e) => setP({ ...p, status: e.target.value as Plan["status"] })}>
                {(["ACTIVE", "COMPLETED", "CANCELLED"] as const).map((s) => <option key={s} value={s}>{t(`plans.status.${s}`)}</option>)}
              </select>
            </label>
          )}
          <label><input type="checkbox" checked={!!p.parentVisible} onChange={(e) => setP({ ...p, parentVisible: e.target.checked })} /> {t("plans.parentVisible")}</label>
          <h2>{t("plans.goals")}</h2>
          {(p.goals ?? []).map((g, i) => (
            <fieldset key={g.id ?? i} className="card">
              <legend>{t("plans.goal", { n: i + 1 })}</legend>
              <label className="field"><span>{t("plans.description")}</span><input value={g.description?.ar ?? ""} onChange={(e) => setGoal(i, { description: { ...g.description, ar: e.target.value } })} /></label>
              <label className="field"><span>{t("plans.measure")}</span><input value={g.measure ?? ""} onChange={(e) => setGoal(i, { measure: e.target.value })} /></label>
              <label className="field inline">
                <span>{t("plans.statusLabel")}</span>
                <select value={g.status} onChange={(e) => setGoal(i, { status: e.target.value as Goal["status"] })}>
                  {(["OPEN", "MET", "NOT_MET"] as const).map((s) => <option key={s} value={s}>{t(`plans.goalStatus.${s}`)}</option>)}
                </select>
              </label>
              {(g.followUps ?? []).map((f, k) => (
                <div key={k} className="row">
                  <label className="field inline"><span>{t("plans.dueOn")}</span><input type="date" value={f.dueOn ?? ""} onChange={(e) => setGoal(i, { followUps: (g.followUps ?? []).map((x, j) => (j === k ? { ...x, dueOn: e.target.value } : x)) })} /></label>
                  <label className="field inline"><span>{t("plans.doneOn")}</span><input type="date" value={f.doneOn ?? ""} onChange={(e) => setGoal(i, { followUps: (g.followUps ?? []).map((x, j) => (j === k ? { ...x, doneOn: e.target.value || undefined } : x)) })} /></label>
                  <label className="field inline"><span>{t("plans.note")}</span><input value={f.note ?? ""} onChange={(e) => setGoal(i, { followUps: (g.followUps ?? []).map((x, j) => (j === k ? { ...x, note: e.target.value } : x)) })} /></label>
                </div>
              ))}
              <button type="button" className="link" onClick={() => setGoal(i, { followUps: [...(g.followUps ?? []), { dueOn: p.reviewsOn }] })}>{t("plans.addFollowUp")}</button>{" "}
              <button type="button" className="link" onClick={() => setP({ ...p, goals: (p.goals ?? []).filter((_, j) => j !== i) })}>{t("plans.removeGoal")}</button>
            </fieldset>
          ))}
          <button type="button" className="secondary" onClick={() => setP({ ...p, goals: [...(p.goals ?? []), { description: { ar: "" }, status: "OPEN", followUps: [] }] })}>{t("plans.addGoal")}</button>
          {problems.map((x) => <p key={x} className="error" role="alert">{t(`plans.problems.${x}`)}</p>)}
          <button type="submit" disabled={problems.length > 0 || save.isPending || !p.studentId}>{t("common.save")}</button>
          <ErrorText error={save.error} />
        </form>
      </section>
    </>
  );
}
