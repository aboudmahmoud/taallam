import { useState } from "react";
import { useTranslation } from "react-i18next";
import { useMutation, useQuery, useQueryClient } from "@tanstack/react-query";
import { api, unwrap, type Schemas } from "../../api/client";
import { useAuth } from "../../auth/AuthProvider";
import { localized } from "../../i18n";
import { leaves, pickYear, useClasses, useSubjects, useTree, useYears, type StructureNode } from "../../lib/academic";
import { BranchPicker, ErrorText, NameFields, QueryState, useBranch, useDateFormat } from "../../components/ui";

type NodeType = Schemas["StructureNodeType"];
type Term = Schemas["Term"];
const STEPS = ["structure", "year", "subjects", "classes"] as const;
type Step = (typeof STEPS)[number];

/** Default two-level structure offered on first setup; schools can rename or deepen it. */
const DEFAULT_TYPES: NodeType[] = [
  { key: "STAGE", label: { ar: "مرحلة", en: "Stage" }, depth: 0 },
  { key: "GRADE", label: { ar: "صف", en: "Grade" }, depth: 1 },
];

/** School setup wizard: structure tree → academic year and terms → subjects → classes. Each step saves on its own. */
export function SetupPage() {
  const { t } = useTranslation();
  const [step, setStep] = useState<Step>("structure");
  const { branches, branchId, setBranchId } = useBranch();
  return (
    <>
      <div className="page-head">
        <h1>{t("setup.title")}</h1>
        <BranchPicker branches={branches} value={branchId} onChange={setBranchId} />
      </div>
      <ol className="steps" role="tablist">
        {STEPS.map((s, i) => (
          <li key={s}>
            <button role="tab" aria-selected={step === s} className={step === s ? "tab active" : "tab"} onClick={() => setStep(s)}>
              {i + 1}. {t(`setup.steps.${s}`)}
            </button>
          </li>
        ))}
      </ol>
      {branchId && step === "structure" && <StructureStep branchId={branchId} />}
      {branchId && step === "year" && <YearStep branchId={branchId} />}
      {step === "subjects" && <SubjectsStep />}
      {branchId && step === "classes" && <ClassesStep branchId={branchId} />}
    </>
  );
}

function StructureStep({ branchId }: { branchId: string }) {
  const { t, i18n } = useTranslation();
  const { can } = useAuth();
  const qc = useQueryClient();
  const types = useQuery({ queryKey: ["node-types"], queryFn: async () => unwrap(await api.GET("/api/v1/structure/node-types")) as NodeType[] });
  const tree = useTree(branchId);
  const initTypes = useMutation({
    mutationFn: async () => unwrap(await api.PUT("/api/v1/structure/node-types", { body: DEFAULT_TYPES })),
    onSuccess: () => void qc.invalidateQueries({ queryKey: ["node-types"] }),
  });
  const typeAt = (depth: number) => types.data?.find((x) => x.depth === depth);

  return (
    <section className="card">
      <h2>{t("setup.steps.structure")}</h2>
      <QueryState query={types}>
        {types.data?.length === 0 ? (
          <div>
            <p className="muted">{t("setup.noTypes")}</p>
            {can("academic:structure:update") && (
              <button className="primary narrow" disabled={initTypes.isPending} onClick={() => initTypes.mutate()}>{t("setup.useDefaultTypes")}</button>
            )}
            <ErrorText error={initTypes.error} />
          </div>
        ) : (
          <>
            <p className="hint">{types.data?.map((x) => localized(x.label, i18n.language)).join(" ← ")}</p>
            <QueryState query={tree}>
              <ul className="tree">
                {tree.data?.map((n) => <TreeNode key={n.id} node={n} depth={0} branchId={branchId} typeAt={typeAt} />)}
              </ul>
              {can("academic:structure:create") && typeAt(0) && <AddNode branchId={branchId} type={typeAt(0)!} />}
            </QueryState>
          </>
        )}
      </QueryState>
    </section>
  );
}

function TreeNode({ node, depth, branchId, typeAt }: { node: StructureNode; depth: number; branchId: string; typeAt: (d: number) => NodeType | undefined }) {
  const { i18n } = useTranslation();
  const { can } = useAuth();
  const childType = typeAt(depth + 1);
  return (
    <li>
      <span className="mono" dir="ltr">{node.code}</span> {localized(node.name, i18n.language)}
      {(node.children?.length ?? 0) > 0 && (
        <ul>{node.children!.map((c) => <TreeNode key={c.id} node={c} depth={depth + 1} branchId={branchId} typeAt={typeAt} />)}</ul>
      )}
      {childType && can("academic:structure:create") && <AddNode branchId={branchId} parentId={node.id} type={childType} compact />}
    </li>
  );
}

function AddNode({ branchId, parentId, type, compact }: { branchId: string; parentId?: string; type: NodeType; compact?: boolean }) {
  const { t, i18n } = useTranslation();
  const qc = useQueryClient();
  const [open, setOpen] = useState(!compact);
  const [code, setCode] = useState("");
  const [name, setName] = useState<{ ar: string; en?: string }>({ ar: "" });
  const add = useMutation({
    mutationFn: async () => unwrap(await api.POST("/api/v1/structure/nodes", { body: { branchId, parentId, typeId: type.id!, code: code.trim(), name } })),
    onSuccess: () => {
      setCode("");
      setName({ ar: "" });
      void qc.invalidateQueries({ queryKey: ["tree", branchId] });
    },
  });
  const label = t("setup.addNode", { type: localized(type.label, i18n.language) });
  if (!open) return <button className="link" onClick={() => setOpen(true)}>+ {label}</button>;
  return (
    <form
      className="row end compact"
      onSubmit={(e) => {
        e.preventDefault();
        add.mutate();
      }}
    >
      <label className="field"><span>{t("common.code")}</span><input dir="ltr" required value={code} onChange={(e) => setCode(e.target.value)} /></label>
      <NameFields value={name} onChange={setName} />
      <button className="secondary" disabled={add.isPending}>{label}</button>
      <ErrorText error={add.error} />
    </form>
  );
}

function YearStep({ branchId }: { branchId: string }) {
  const { t, i18n } = useTranslation();
  const { can } = useAuth();
  const qc = useQueryClient();
  const fmt = useDateFormat();
  const years = useYears(branchId);
  const [form, setForm] = useState({ name: { ar: "" } as { ar: string; en?: string }, startsOn: "", endsOn: "" });
  const create = useMutation({
    mutationFn: async () => unwrap(await api.POST("/api/v1/academic-years", { body: { branchId, ...form } })),
    onSuccess: () => {
      setForm({ name: { ar: "" }, startsOn: "", endsOn: "" });
      void qc.invalidateQueries({ queryKey: ["years", branchId] });
    },
  });
  const activate = useMutation({
    mutationFn: async (id: string) => unwrap(await api.POST("/api/v1/academic-years/{id}/activate", { params: { path: { id } } })),
    onSuccess: () => void qc.invalidateQueries({ queryKey: ["years", branchId] }),
  });
  return (
    <section className="card">
      <h2>{t("setup.steps.year")}</h2>
      <QueryState query={years}>
        <ul className="list">
          {years.data?.map((y) => (
            <li key={y.id}>
              <div>
                <strong>{localized(y.name, i18n.language)}</strong> <span className={`badge year-${y.status}`}>{t(`yearStatus.${y.status}`)}</span>
                <div className="muted">{fmt(y.startsOn)} – {fmt(y.endsOn)}</div>
                <Terms yearId={y.id!} start={y.startsOn} end={y.endsOn} editable={y.status !== "CLOSED" && can("academic:year:update")} />
              </div>
              {y.status === "PLANNED" && can("academic:year:update") && (
                <button className="secondary" disabled={activate.isPending} onClick={() => window.confirm(t("setup.confirmActivate")) && activate.mutate(y.id!)}>
                  {t("setup.activate")}
                </button>
              )}
            </li>
          ))}
        </ul>
        <ErrorText error={activate.error} />
      </QueryState>
      {can("academic:year:create") && (
        <form
          onSubmit={(e) => {
            e.preventDefault();
            create.mutate();
          }}
        >
          <h3>{t("setup.newYear")}</h3>
          <NameFields value={form.name} onChange={(name) => setForm({ ...form, name })} />
          <div className="row">
            <label className="field"><span>{t("common.from")}</span><input type="date" required value={form.startsOn} onChange={(e) => setForm({ ...form, startsOn: e.target.value })} /></label>
            <label className="field"><span>{t("common.to")}</span><input type="date" required value={form.endsOn} onChange={(e) => setForm({ ...form, endsOn: e.target.value })} /></label>
          </div>
          <ErrorText error={create.error} />
          <button className="primary narrow" disabled={create.isPending}>{t("common.save")}</button>
        </form>
      )}
    </section>
  );
}

/** Edits a year's terms as one list (the server replaces them atomically and rejects overlaps). */
function Terms({ yearId, start, end, editable }: { yearId: string; start: string; end: string; editable: boolean }) {
  const { t, i18n } = useTranslation();
  const qc = useQueryClient();
  const fmt = useDateFormat();
  const terms = useQuery({
    queryKey: ["terms", yearId],
    queryFn: async () => unwrap(await api.GET("/api/v1/academic-years/{id}/terms", { params: { path: { id: yearId } } })) as Term[],
  });
  const [draft, setDraft] = useState<Term[] | null>(null);
  const save = useMutation({
    mutationFn: async (list: Term[]) => unwrap(await api.PUT("/api/v1/academic-years/{id}/terms", { params: { path: { id: yearId } }, body: list })),
    onSuccess: () => {
      setDraft(null);
      void qc.invalidateQueries({ queryKey: ["terms", yearId] });
    },
  });
  if (!draft) {
    return (
      <div className="terms">
        {terms.data?.map((x) => <span key={x.id} className="badge">{localized(x.name, i18n.language)}: {fmt(x.startsOn)} – {fmt(x.endsOn)}</span>)}
        {editable && (
          <button
            className="link"
            onClick={() =>
              setDraft(
                terms.data?.length
                  ? terms.data
                  : [
                      { name: { ar: "الفصل الدراسي الأول", en: "Term 1" }, ordinal: 1, startsOn: start, endsOn: start },
                      { name: { ar: "الفصل الدراسي الثاني", en: "Term 2" }, ordinal: 2, startsOn: end, endsOn: end },
                    ],
              )
            }
          >
            {t("setup.editTerms")}
          </button>
        )}
      </div>
    );
  }
  const update = (i: number, patch: Partial<Term>) => setDraft(draft.map((x, j) => (j === i ? { ...x, ...patch } : x)));
  return (
    <form
      className="terms-edit"
      onSubmit={(e) => {
        e.preventDefault();
        save.mutate(draft.map((x, i) => ({ ...x, ordinal: i + 1 })));
      }}
    >
      {draft.map((x, i) => (
        <div key={i} className="row end compact">
          <NameFields value={x.name} onChange={(name) => update(i, { name })} />
          <label className="field"><span>{t("common.from")}</span><input type="date" required min={start} max={end} value={x.startsOn} onChange={(e) => update(i, { startsOn: e.target.value })} /></label>
          <label className="field"><span>{t("common.to")}</span><input type="date" required min={start} max={end} value={x.endsOn} onChange={(e) => update(i, { endsOn: e.target.value })} /></label>
          <button type="button" className="link" onClick={() => setDraft(draft.filter((_, j) => j !== i))}>{t("common.remove")}</button>
        </div>
      ))}
      <div className="row">
        <button type="button" className="link" onClick={() => setDraft([...draft, { name: { ar: "" }, ordinal: draft.length + 1, startsOn: start, endsOn: end }])}>+ {t("setup.addTerm")}</button>
        <button className="secondary" disabled={save.isPending}>{t("common.save")}</button>
        <button type="button" className="link" onClick={() => setDraft(null)}>{t("common.cancel")}</button>
      </div>
      <ErrorText error={save.error} />
    </form>
  );
}

function SubjectsStep() {
  const { t, i18n } = useTranslation();
  const { can } = useAuth();
  const qc = useQueryClient();
  const subjects = useSubjects();
  const [code, setCode] = useState("");
  const [name, setName] = useState<{ ar: string; en?: string }>({ ar: "" });
  const [category, setCategory] = useState<Schemas["Subject"]["category"]>("CORE");
  const add = useMutation({
    mutationFn: async () => unwrap(await api.POST("/api/v1/subjects", { body: { code: code.trim(), name, category } })),
    onSuccess: () => {
      setCode("");
      setName({ ar: "" });
      void qc.invalidateQueries({ queryKey: ["subjects"] });
    },
  });
  return (
    <section className="card">
      <h2>{t("setup.steps.subjects")}</h2>
      <QueryState query={subjects}>
        <div className="chips">
          {subjects.data?.map((s) => (
            <span key={s.id} className="badge"><span dir="ltr" className="mono">{s.code}</span> {localized(s.name, i18n.language)} · {t(`subjectCategory.${s.category}`)}</span>
          ))}
        </div>
      </QueryState>
      {can("academic:subject:create") && (
        <form
          className="row end"
          onSubmit={(e) => {
            e.preventDefault();
            add.mutate();
          }}
        >
          <label className="field"><span>{t("common.code")}</span><input dir="ltr" required value={code} onChange={(e) => setCode(e.target.value)} /></label>
          <NameFields value={name} onChange={setName} />
          <label className="field">
            <span>{t("setup.category")}</span>
            <select value={category} onChange={(e) => setCategory(e.target.value as typeof category)}>
              {(["CORE", "ELECTIVE", "ACTIVITY"] as const).map((c) => <option key={c} value={c}>{t(`subjectCategory.${c}`)}</option>)}
            </select>
          </label>
          <button className="secondary" disabled={add.isPending}>{t("common.add")}</button>
        </form>
      )}
      <ErrorText error={add.error} />
    </section>
  );
}

function ClassesStep({ branchId }: { branchId: string }) {
  const { t, i18n } = useTranslation();
  const lng = i18n.language;
  const { can } = useAuth();
  const qc = useQueryClient();
  const year = pickYear(useYears(branchId).data);
  const grades = leaves(useTree(branchId).data);
  const classes = useClasses(year?.id);
  const [gradeId, setGradeId] = useState("");
  const [sections, setSections] = useState("A,B,C");
  const [capacity, setCapacity] = useState("30");
  const grade = grades.find((g) => g.id === gradeId);

  /** Creates one class per section letter (G1-A, G1-B, …); stops at the first refusal, such as a code that exists, keeping those already made. */
  const bulk = useMutation({
    mutationFn: async () => {
      const letters = sections.split(/[,،\s]+/).map((s) => s.trim()).filter(Boolean);
      for (const letter of letters) {
        unwrap(
          await api.POST("/api/v1/classes", {
            body: {
              gradeNodeId: gradeId, academicYearId: year!.id!, code: `${grade!.code}-${letter}`,
              name: { ar: `${grade!.name.ar} ${letter}`, en: grade!.name.en ? `${grade!.name.en} ${letter}` : undefined },
              capacity: capacity ? Number(capacity) : undefined,
            },
          }),
        );
      }
    },
    onSettled: () => void qc.invalidateQueries({ queryKey: ["classes", year?.id] }),
  });

  if (!year) return <section className="card"><p className="muted">{t("setup.needYear")}</p></section>;
  return (
    <section className="card">
      <h2>{t("setup.steps.classes")} · {localized(year.name, lng)}</h2>
      <QueryState query={classes}>
        <table className="table">
          <thead><tr><th>{t("common.code")}</th><th>{t("common.name")}</th><th>{t("setup.grade")}</th><th>{t("setup.enrolled")}</th></tr></thead>
          <tbody>
            {classes.data?.map((c) => (
              <tr key={c.id}>
                <td dir="ltr" className="mono">{c.code}</td>
                <td>{localized(c.name, lng)}</td>
                <td>{localized(grades.find((g) => g.id === c.gradeNodeId)?.name, lng)}</td>
                <td>{c.enrolledCount ?? 0}{c.capacity ? ` / ${c.capacity}` : ""}</td>
              </tr>
            ))}
          </tbody>
        </table>
      </QueryState>
      {can("academic:class:create") && (
        <form
          className="row end"
          onSubmit={(e) => {
            e.preventDefault();
            bulk.mutate();
          }}
        >
          <label className="field">
            <span>{t("setup.grade")}</span>
            <select required value={gradeId} onChange={(e) => setGradeId(e.target.value)}>
              <option value="" disabled>—</option>
              {grades.map((g) => <option key={g.id} value={g.id}>{localized(g.name, lng)}</option>)}
            </select>
          </label>
          <label className="field"><span>{t("setup.sections")}</span><input dir="ltr" required value={sections} onChange={(e) => setSections(e.target.value)} /></label>
          <label className="field"><span>{t("setup.capacity")}</span><input type="number" min={1} value={capacity} onChange={(e) => setCapacity(e.target.value)} /></label>
          <button className="secondary" disabled={bulk.isPending}>{t("setup.createClasses")}</button>
        </form>
      )}
      <ErrorText error={bulk.error} />
    </section>
  );
}
