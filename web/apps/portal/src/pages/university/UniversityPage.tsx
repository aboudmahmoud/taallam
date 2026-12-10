import { useState } from "react";
import { useTranslation } from "react-i18next";
import { useMutation, useQuery, useQueryClient } from "@tanstack/react-query";
import { api, unwrap, type Schemas } from "../../api/client";
import { useAuth } from "../../auth/AuthProvider";
import { BranchPicker, ErrorText, NameFields, QueryState, today, useBranch } from "../../components/ui";
import { localized } from "../../i18n";
import { leaves, pickYear, useTree, useYears } from "../../lib/academic";
import { active, credits, parseRule, ruleText, type Course, type Registration, type Section, type Standing } from "../../lib/university";
import { formatInstant, instantOf, localOf } from "../../lib/time";

type Tab = "register" | "courses" | "sections" | "window";

/** University (M32): students register within the window and follow their GPA; the office runs the catalogue; instructors enter letters. */
export function UniversityPage() {
  const { t, i18n } = useTranslation();
  const { me, can } = useAuth();
  const student = me?.activeContext?.scopeType === "SELF";
  const { branches, branchId, setBranchId } = useBranch();
  const year = pickYear(useYears(branchId).data);
  const terms = useQuery({
    queryKey: ["terms", year?.id], enabled: !!year?.id,
    queryFn: async () => unwrap(await api.GET("/api/v1/academic-years/{id}/terms", { params: { path: { id: year!.id! } } })) as Schemas["Term"][],
  });
  const [picked, setPicked] = useState("");
  const term = picked || terms.data?.find((x) => x.startsOn <= today() && x.endsOn >= today())?.id || terms.data?.[0]?.id || "";
  const tabs: Tab[] = student ? ["register", "courses"] : ["sections", "courses", ...(can("university:settings:update") ? (["window"] as Tab[]) : [])];
  const [tab, setTab] = useState<Tab>(tabs[0]);
  return (
    <>
      <div className="page-head">
        <h1>{t("university.title")}</h1>
        <div className="filters">
          <BranchPicker branches={branches} value={branchId} onChange={setBranchId} />
          <label className="field inline"><span>{t("university.term")}</span><select value={term} onChange={(e) => setPicked(e.target.value)}>{terms.data?.map((x) => <option key={x.id} value={x.id}>{localized(x.name, i18n.language)}</option>)}</select></label>
        </div>
      </div>
      <div className="tabs" role="tablist">{tabs.map((k) => <button key={k} role="tab" aria-selected={tab === k} className={`tab${tab === k ? " active" : ""}`} onClick={() => setTab(k)}>{t(`university.tabs.${k}`)}</button>)}</div>
      {tab === "register" && term && <Register termId={term} />}
      {tab === "courses" && <Courses branchId={branchId} />}
      {tab === "sections" && term && <Sections termId={term} branchId={branchId} />}
      {tab === "window" && term && <Window termId={term} />}
    </>
  );
}

const useCourses = () => useQuery({ queryKey: ["university", "courses"], queryFn: async () => unwrap(await api.GET("/api/v1/university/courses")) as Course[] });
const useSections = (termId: string) =>
  useQuery({ queryKey: ["university", "sections", termId], queryFn: async () => unwrap(await api.GET("/api/v1/university/sections", { params: { query: { termId } } })) as Section[] });
const useWindow = (termId: string) =>
  useQuery({
    queryKey: ["university", "window", termId], retry: false,
    queryFn: async () => { const r = await api.GET("/api/v1/university/registration-windows/{id}", { params: { path: { id: termId } } }); return r.response.status === 404 ? null : (unwrap(r) as Schemas["RegistrationWindow"]); },
  });

function Times({ section }: { section: Section }) {
  const { t } = useTranslation();
  return <>{section.meetings?.map((m, i) => <span key={i} className="badge">{t(`days.${m.dayOfWeek}`)} <bdi dir="ltr">{m.startsAt}–{m.endsAt}</bdi></span>)}</>;
}

function Register({ termId }: { termId: string }) {
  const { t, i18n } = useTranslation();
  const { me } = useAuth();
  const qc = useQueryClient();
  const sections = useSections(termId);
  const courses = useCourses();
  const window = useWindow(termId);
  const mine = useQuery({ queryKey: ["university", "registrations", termId], queryFn: async () => unwrap(await api.GET("/api/v1/university/registrations", { params: { query: { termId } } })) as Registration[] });
  const studentId = me?.activeContext?.scopeId;
  const standing = useQuery({
    queryKey: ["university", "standing", studentId], enabled: !!studentId,
    queryFn: async () => unwrap(await api.GET("/api/v1/university/students/{id}/standing", { params: { path: { id: studentId! } } })) as Standing,
  });
  const refresh = () => qc.invalidateQueries({ queryKey: ["university"] });
  const register = useMutation({
    mutationFn: async (sectionId: string) => unwrap(await api.POST("/api/v1/university/registrations", { params: { header: { "Idempotency-Key": crypto.randomUUID() } }, body: { sectionId } })) as Registration,
    onSuccess: refresh,
  });
  const [confirm, setConfirm] = useState("");
  const drop = useMutation({ mutationFn: async (id: string) => unwrap(await api.POST("/api/v1/university/registrations/{id}/drop", { params: { path: { id } } })), onSuccess: () => { setConfirm(""); void refresh(); } });
  const now = new Date().toISOString();
  const open = !!window.data && window.data.opensAt <= now && now <= window.data.closesAt;
  const rule = new Map(courses.data?.map((c) => [c.id, ruleText(c.prerequisite)]));
  const list = mine.data ?? [];
  const taken = new Set(list.filter((r) => active(r) || r.status === "COMPLETED").map((r) => r.courseCode));
  const s = standing.data;
  return (
    <>
      {s && (
        <div className="stats">
          <div><span className="muted">{t("university.cumulative")}</span><strong>{s.cumulativeGpa?.toFixed(2) ?? "—"}</strong></div>
          <div><span className="muted">{t("university.termGpa")}</span><strong>{s.termGpa?.toFixed(2) ?? "—"}</strong></div>
          <div><span className="muted">{t("university.earned")}</span><strong>{s.creditsEarned ?? 0}</strong></div>
          <div><span className="muted">{t("university.standing")}</span><strong>{t(`university.standings.${s.standing}`)}</strong></div>
          <div><span className="muted">{t("university.load")}</span><strong>{credits(list)} / {s.maxCredits}</strong></div>
        </div>
      )}
      <section className="card" aria-label={t("university.mine")}>
        <h2>{t("university.mine")}</h2>
        <QueryState query={mine}>
          {list.length === 0 && <p className="muted">{t("university.none")}</p>}
          <ul className="list">
            {list.map((r) => (
              <li key={r.id}>
                <span><span className="mono">{r.courseCode}</span> {localized(r.courseTitle!, i18n.language)} <span className={`badge${r.status === "REGISTERED" ? " ok" : ""}`}>{t(`university.statuses.${r.status}`)}{r.waitlistPosition ? ` #${r.waitlistPosition}` : ""}</span>{r.finalLetter && <strong> {r.finalLetter}</strong>}</span>
                {active(r) && (confirm === r.id
                  ? <span className="actions"><button disabled={drop.isPending} onClick={() => drop.mutate(r.id!)}>{t("university.dropYes")}</button><button className="secondary" onClick={() => setConfirm("")}>{t("common.cancel")}</button></span>
                  : <button className="link" onClick={() => setConfirm(r.id!)}>{t("university.drop")}</button>)}
              </li>
            ))}
          </ul>
        </QueryState>
        <ErrorText error={drop.error} />
      </section>
      <section className="card" aria-label={t("university.available")}>
        <h2>{t("university.available")}</h2>
        {window.isSuccess && !open && <p className="hint">{window.data && now < window.data.opensAt ? t("university.opensAt", { at: formatInstant(window.data.opensAt, i18n.language) }) : t("university.closed")}</p>}
        <QueryState query={sections}>
          <table className="table">
            <thead><tr><th>{t("university.course")}</th><th>{t("university.credits")}</th><th>{t("university.times")}</th><th>{t("university.prerequisite")}</th><th>{t("university.seats")}</th><th /></tr></thead>
            <tbody>
              {sections.data?.map((x) => {
                const free = x.capacity - (x.enrolled ?? 0);
                return (
                  <tr key={x.id}>
                    <td><span className="mono">{x.courseCode}</span> {localized(x.courseTitle!, i18n.language)} <small className="muted">{x.code}{x.instructorName && ` · ${localized(x.instructorName, i18n.language)}`}</small></td>
                    <td>{x.creditHours}</td><td><Times section={x} /></td><td><bdi dir="ltr">{rule.get(x.courseId) || "—"}</bdi></td><td>{Math.max(0, free)}</td>
                    <td>{open && !taken.has(x.courseCode) && <button className="secondary" disabled={register.isPending} onClick={() => register.mutate(x.id!)}>{free > 0 ? t("university.register") : t("university.wait")}</button>}</td>
                  </tr>
                );
              })}
            </tbody>
          </table>
        </QueryState>
        <ErrorText error={register.error} />
      </section>
    </>
  );
}

function Courses({ branchId }: { branchId: string | null }) {
  const { t, i18n } = useTranslation();
  const { can } = useAuth();
  const qc = useQueryClient();
  const list = useCourses();
  const departments = leaves(useTree(can("university:course:create") ? branchId : null).data);
  const [form, setForm] = useState<{ id?: string; code: string; title: { ar: string; en?: string }; creditHours: string; departmentNodeId: string; rule: string } | null>(null);
  const [ruleError, setRuleError] = useState(false);
  const save = useMutation({
    mutationFn: async (prerequisite: object | null) => {
      const body = { departmentNodeId: form!.departmentNodeId || departments[0]?.id, code: form!.code, title: form!.title, creditHours: Number(form!.creditHours), ...(prerequisite ? { prerequisite } : {}) } as Course;
      return unwrap(form!.id ? await api.PUT("/api/v1/university/courses/{id}", { params: { path: { id: form!.id } }, body }) : await api.POST("/api/v1/university/courses", { body }));
    },
    onSuccess: () => { setForm(null); void qc.invalidateQueries({ queryKey: ["university", "courses"] }); },
  });
  const submit = () => {
    try { const rule = parseRule(form!.rule); setRuleError(false); save.mutate(rule); } catch { setRuleError(true); }
  };
  return (
    <section className="card">
      {can("university:course:create") && !form && <div className="actions"><button onClick={() => setForm({ code: "", title: { ar: "" }, creditHours: "3", departmentNodeId: departments[0]?.id ?? "", rule: "" })}>{t("university.addCourse")}</button></div>}
      {form && (
        <form onSubmit={(e) => { e.preventDefault(); submit(); }}>
          <div className="row">
            <label className="field"><span>{t("common.code")}</span><input required dir="ltr" maxLength={20} value={form.code} onChange={(e) => setForm({ ...form, code: e.target.value })} /></label>
            <label className="field"><span>{t("university.credits")}</span><input required type="number" min="0.5" max="30" step="0.5" value={form.creditHours} onChange={(e) => setForm({ ...form, creditHours: e.target.value })} /></label>
            <label className="field"><span>{t("university.department")}</span><select required value={form.departmentNodeId} onChange={(e) => setForm({ ...form, departmentNodeId: e.target.value })}>{departments.map((d) => <option key={d.id} value={d.id}>{localized(d.name, i18n.language)}</option>)}</select></label>
          </div>
          <NameFields value={form.title} onChange={(title) => setForm({ ...form, title })} />
          <label className="field"><span>{t("university.prerequisite")}</span><input dir="ltr" placeholder="MATH101 (C) + (CS101 / CS102)" value={form.rule} onChange={(e) => setForm({ ...form, rule: e.target.value })} /><small>{t("university.ruleHint")}</small></label>
          {ruleError && <p className="error" role="alert">{t("university.ruleError")}</p>}
          <ErrorText error={save.error} />
          <div className="actions"><button type="submit" disabled={save.isPending}>{t("common.save")}</button><button type="button" className="secondary" onClick={() => setForm(null)}>{t("common.cancel")}</button></div>
        </form>
      )}
      <QueryState query={list}>
        <table className="table">
          <thead><tr><th>{t("common.code")}</th><th>{t("university.course")}</th><th>{t("university.credits")}</th><th>{t("university.prerequisite")}</th><th /></tr></thead>
          <tbody>
            {list.data?.map((c) => (
              <tr key={c.id}><td className="mono">{c.code}</td><td>{localized(c.title, i18n.language)}</td><td>{c.creditHours}</td><td><bdi dir="ltr">{ruleText(c.prerequisite) || "—"}</bdi></td>
                <td>{can("university:course:create") && <button className="link" onClick={() => setForm({ id: c.id, code: c.code, title: { ar: c.title.ar, en: c.title.en ?? undefined }, creditHours: String(c.creditHours), departmentNodeId: c.departmentNodeId, rule: ruleText(c.prerequisite) })}>{t("common.edit")}</button>}</td></tr>
            ))}
          </tbody>
        </table>
      </QueryState>
    </section>
  );
}

function Sections({ termId, branchId }: { termId: string; branchId: string | null }) {
  const { t, i18n } = useTranslation();
  const { can } = useAuth();
  const qc = useQueryClient();
  const list = useSections(termId);
  const [open, setOpen] = useState<string | null>(null);
  const create = can("university:course:create");
  const courses = useCourses();
  const rooms = useQuery({ queryKey: ["rooms", branchId], enabled: create && !!branchId, queryFn: async () => unwrap(await api.GET("/api/v1/rooms", { params: { query: { branchId: branchId! } } })) as Schemas["Room"][] });
  const staff = useQuery({ queryKey: ["staff", "university"], enabled: create, queryFn: async () => (unwrap(await api.GET("/api/v1/staff", { params: { query: { limit: 200 } } })) as { items?: Schemas["Staff"][] }).items ?? [] });
  const [form, setForm] = useState<{ courseId: string; code: string; capacity: string; instructorId: string; roomId: string; day: string; from: string; to: string } | null>(null);
  const save = useMutation({
    mutationFn: async () =>
      unwrap(await api.POST("/api/v1/university/sections", {
        body: {
          termId, courseId: form!.courseId, code: form!.code, capacity: Number(form!.capacity), ...(form!.instructorId ? { instructorId: form!.instructorId } : {}), ...(form!.roomId ? { roomId: form!.roomId } : {}),
          meetings: [{ dayOfWeek: Number(form!.day), startsAt: form!.from, endsAt: form!.to }],
        },
      })),
    onSuccess: () => { setForm(null); void qc.invalidateQueries({ queryKey: ["university", "sections"] }); },
  });
  return (
    <>
      <section className="card">
        {create && !form && <div className="actions"><button disabled={!courses.data?.length} onClick={() => setForm({ courseId: courses.data![0].id!, code: "01", capacity: "40", instructorId: "", roomId: "", day: "7", from: "09:00", to: "10:30" })}>{t("university.addSection")}</button></div>}
        {form && (
          <form onSubmit={(e) => { e.preventDefault(); save.mutate(); }}>
            <div className="row">
              <label className="field grow"><span>{t("university.course")}</span><select value={form.courseId} onChange={(e) => setForm({ ...form, courseId: e.target.value })}>{courses.data?.map((c) => <option key={c.id} value={c.id}>{c.code} — {localized(c.title, i18n.language)}</option>)}</select></label>
              <label className="field"><span>{t("common.code")}</span><input required maxLength={20} value={form.code} onChange={(e) => setForm({ ...form, code: e.target.value })} /></label>
              <label className="field"><span>{t("university.capacity")}</span><input required type="number" min="1" max="5000" value={form.capacity} onChange={(e) => setForm({ ...form, capacity: e.target.value })} /></label>
              <label className="field"><span>{t("university.instructor")}</span><select value={form.instructorId} onChange={(e) => setForm({ ...form, instructorId: e.target.value })}><option value="">—</option>{staff.data?.map((s) => <option key={s.id} value={s.id}>{localized(s.fullName, i18n.language)}</option>)}</select></label>
              <label className="field"><span>{t("university.hall")}</span><select value={form.roomId} onChange={(e) => setForm({ ...form, roomId: e.target.value })}><option value="">—</option>{rooms.data?.map((r) => <option key={r.id} value={r.id}>{localized(r.name, i18n.language)}</option>)}</select></label>
              <label className="field"><span>{t("university.day")}</span><select value={form.day} onChange={(e) => setForm({ ...form, day: e.target.value })}>{[6, 7, 1, 2, 3, 4, 5].map((d) => <option key={d} value={d}>{t(`days.${d}`)}</option>)}</select></label>
              <label className="field"><span>{t("common.from")}</span><input type="time" required value={form.from} onChange={(e) => setForm({ ...form, from: e.target.value })} /></label>
              <label className="field"><span>{t("common.to")}</span><input type="time" required value={form.to} onChange={(e) => setForm({ ...form, to: e.target.value })} /></label>
            </div>
            <ErrorText error={save.error} />
            <div className="actions"><button type="submit" disabled={save.isPending}>{t("common.save")}</button><button type="button" className="secondary" onClick={() => setForm(null)}>{t("common.cancel")}</button></div>
          </form>
        )}
        <QueryState query={list}>
          <table className="table">
            <thead><tr><th>{t("university.course")}</th><th>{t("university.times")}</th><th>{t("university.hall")}</th><th>{t("university.instructor")}</th><th>{t("university.enrolled")}</th><th /></tr></thead>
            <tbody>
              {list.data?.map((x) => (
                <tr key={x.id} aria-selected={open === x.id}>
                  <td><span className="mono">{x.courseCode}-{x.code}</span> {localized(x.courseTitle!, i18n.language)}</td><td><Times section={x} /></td><td>{x.roomName ? localized(x.roomName, i18n.language) : "—"}</td><td>{x.instructorName ? localized(x.instructorName, i18n.language) : "—"}</td>
                  <td>{x.enrolled} / {x.capacity}{!!x.waitlisted && <span className="badge">{t("university.waiting", { count: x.waitlisted })}</span>}</td>
                  <td>{can("university:registration:view") && <button className="link" onClick={() => setOpen(open === x.id ? null : x.id!)}>{t("university.roster")}</button>}</td>
                </tr>
              ))}
            </tbody>
          </table>
          {list.data?.length === 0 && <p className="muted">{t("university.noSections")}</p>}
        </QueryState>
      </section>
      {open && <Roster key={open} sectionId={open} />}
    </>
  );
}

/** The students of a section, with the final letters its instructor enters. */
function Roster({ sectionId }: { sectionId: string }) {
  const { t, i18n } = useTranslation();
  const { can } = useAuth();
  const qc = useQueryClient();
  const list = useQuery({ queryKey: ["university", "roster", sectionId], queryFn: async () => unwrap(await api.GET("/api/v1/university/registrations", { params: { query: { sectionId } } })) as Registration[] });
  const rules = useQuery({ queryKey: ["university", "rules"], queryFn: async () => unwrap(await api.GET("/api/v1/university/rules")) as Schemas["UniversityRules"] });
  const [edits, setEdits] = useState<Record<string, string>>({});
  const save = useMutation({
    mutationFn: async () => unwrap(await api.POST("/api/v1/university/sections/{id}/grades", { params: { path: { id: sectionId } }, body: Object.entries(edits).map(([studentId, letter]) => ({ studentId, letter })) })),
    onSuccess: () => { setEdits({}); void qc.invalidateQueries({ queryKey: ["university"] }); },
  });
  const enter = can("university:grade:enter");
  return (
    <section className="card" aria-label={t("university.roster")}>
      <h2>{t("university.roster")}</h2>
      <QueryState query={list}>
        <table className="table">
          <thead><tr><th>{t("common.code")}</th><th>{t("common.name")}</th><th>{t("university.status")}</th><th>{t("university.letter")}</th></tr></thead>
          <tbody>
            {list.data?.map((r) => (
              <tr key={r.id}>
                <td className="mono">{r.studentCode}</td><td>{r.studentName && localized(r.studentName, i18n.language)}</td><td>{t(`university.statuses.${r.status}`)}</td>
                <td>{enter && (r.status === "REGISTERED" || r.status === "COMPLETED")
                  ? <select aria-label={t("university.letterOf", { name: r.studentName ? localized(r.studentName, i18n.language) : "" })} value={edits[r.studentId!] ?? r.finalLetter ?? ""} onChange={(e) => setEdits({ ...edits, [r.studentId!]: e.target.value })}><option value="" disabled>—</option>{rules.data?.letters?.map((l) => <option key={l.letter}>{l.letter}</option>)}</select>
                  : r.finalLetter ?? "—"}</td>
              </tr>
            ))}
          </tbody>
        </table>
      </QueryState>
      {enter && <button disabled={Object.keys(edits).length === 0 || save.isPending} onClick={() => save.mutate()}>{t("university.saveLetters", { count: Object.keys(edits).length })}</button>}
      <ErrorText error={save.error} />
    </section>
  );
}

const local = (iso?: string) => (iso ? localOf(iso) : "");

function Window({ termId }: { termId: string }) {
  const { t } = useTranslation();
  const qc = useQueryClient();
  const q = useWindow(termId);
  const save = useMutation({
    mutationFn: async (f: FormData) => {
      const at = (k: string) => instantOf(String(f.get(k)));
      return unwrap(await api.PUT("/api/v1/university/registration-windows/{id}", { params: { path: { id: termId } }, body: { opensAt: at("opensAt"), closesAt: at("closesAt"), withdrawUntil: at("withdrawUntil") } }));
    },
    onSuccess: () => qc.invalidateQueries({ queryKey: ["university", "window"] }),
  });
  return (
    <section className="card">
      <QueryState query={q}>
        <form key={termId} className="row end" onSubmit={(e) => { e.preventDefault(); save.mutate(new FormData(e.currentTarget)); }}>
          {(["opensAt", "closesAt", "withdrawUntil"] as const).map((k) => <label key={k} className="field"><span>{t(`university.window.${k}`)}</span><input required type="datetime-local" name={k} defaultValue={local(q.data?.[k])} /></label>)}
          <button type="submit" disabled={save.isPending}>{t("common.save")}</button>
        </form>
        {save.isSuccess && <p className="success" role="status">{t("university.saved")}</p>}
        <ErrorText error={save.error} />
      </QueryState>
    </section>
  );
}
