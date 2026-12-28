import { useRef, useState } from "react";
import { useTranslation } from "react-i18next";
import { useQuery } from "@tanstack/react-query";
import { Download, Printer } from "lucide-react";
import { api, unwrap, type Schemas } from "../../api/client";
import { useAuth } from "../../auth/AuthProvider";
import { localized } from "../../i18n";
import { BranchPicker, ErrorText, QueryState, useBranch } from "../../components/ui";
import { ChildTabs, useFamily } from "../../components/family";
import { pickYear, useMyClasses, useSubjects, useYears } from "../../lib/academic";
import { downloadReport } from "../../lib/analytics";
import { Direction, firstPeriod, floorOf, LevelChart, percent, Spark } from "./LevelChart";

type Table = Schemas["LevelTable"];
type Row = Schemas["LevelRow"];
type Cell = Schemas["LevelCell"];
type Tab = "subjects" | "attendance" | "teachers";
type Picked = { id: string; name: string };

const PATHS = {
  subjects: "/api/v1/analytics/levels/student-subjects",
  attendance: "/api/v1/analytics/levels/student-attendance",
  teachers: "/api/v1/analytics/levels/teachers",
} as const;

/** The three level tables: a student in the subjects, a student's attendance, and the teachers, by week or by month. */
export function LevelsPage() {
  const { t, i18n } = useTranslation();
  const { me, can } = useAuth();
  // A nursery gives no marks: there the level is how regularly a child comes.
  const marks = me?.tenant?.institutionType !== "NURSERY";
  // Learners see themselves and parents their children; nobody else needs to be named to them.
  const home = useFamily();
  const { family, self } = home;
  const tabs: Tab[] = [
    ...(can("analytics:student:view") ? ([...(marks ? ["subjects"] : []), "attendance"] as Tab[]) : []),
    ...(can("analytics:teacher:view") && !family ? (["teachers"] as Tab[]) : []),
  ];
  const [tab, setTab] = useState<Tab>(tabs[0] ?? "subjects");
  const [bucket, setBucket] = useState<"WEEK" | "MONTH">("WEEK");
  const [classId, setClassId] = useState("");
  const [subjectId, setSubjectId] = useState("");
  const [picked, setPicked] = useState<Picked | null>(null);
  const [failed, setFailed] = useState<unknown>(null);

  const { query: places, branches, branchId, setBranchId } = useBranch();
  const years = useYears(branchId);
  const classes = useMyClasses(family ? undefined : pickYear(years.data)?.id);
  const loading = family ? home.loading : places.isFetching || years.isFetching || classes.isFetching;
  const subjects = useSubjects();
  const name = (v: { ar: string; en?: string | null } | null | undefined) => (v ? localized(v as { ar: string; en?: string }, i18n.language) : "");
  const chosenClass = classId || classes.data?.[0]?.id || "";
  const own = home.child;
  const student: Picked | null = family ? (own ? { id: own.id!, name: name(own.fullName) } : null) : picked;

  const query: Record<string, string> | null =
    tab === "teachers" ? { bucket, ...(branchId ? { branchId } : {}) }
      : self ? { bucket }
      : student ? { bucket, studentId: student.id }
        : !family && chosenClass ? { bucket, classId: chosenClass, ...(tab === "subjects" && subjectId ? { subjectId } : {}) }
          : null;
  const table = useQuery({
    queryKey: ["levels", tab, query],
    enabled: !!query,
    queryFn: async () => unwrap(await api.GET(PATHS[tab], { params: { query: query as never } })) as Table,
  });
  const save = async (format: "XLSX" | "PDF") => {
    setFailed(null);
    try {
      await downloadReport(PATHS[tab], query!, format, `levels-${tab}`);
    } catch (e) {
      setFailed(e);
    }
  };
  const choose = (k: Tab) => { setTab(k); if (k === "teachers") setPicked(null); };

  return (
    <>
      <div className="page-head">
        <div><h1>{t("levels.title")}</h1><p className="muted">{t(`levels.about.${tab}`)}</p></div>
        {query && (
          <div className="actions">
            <button type="button" className="secondary" onClick={() => void save("XLSX")}><Download aria-hidden /> Excel</button>
            <button type="button" className="secondary" onClick={() => void save("PDF")}><Printer aria-hidden /> PDF</button>
          </div>
        )}
      </div>
      <div className="level-bar">
        <div className="tabs" role="tablist">
          {tabs.map((k) => <button type="button" key={k} role="tab" aria-selected={tab === k} className={tab === k ? "tab active" : "tab"} onClick={() => choose(k)}>{t(`levels.tabs.${k}`)}</button>)}
        </div>
        <div className="tabs" role="group" aria-label={t("levels.by")}>
          {(["WEEK", "MONTH"] as const).map((b) => <button type="button" key={b} aria-pressed={bucket === b} className={bucket === b ? "tab active" : "tab"} onClick={() => setBucket(b)}>{t(`levels.${b}`)}</button>)}
        </div>
      </div>
      <section className="card">
        {!family && !student && (
          <div className="filters">
            <BranchPicker branches={branches} value={branchId} onChange={(id) => { setBranchId(id); setClassId(""); }} />
            {tab !== "teachers" && (
              <label className="field">
                <span>{t("levels.class")}</span>
                <select value={chosenClass} onChange={(e) => setClassId(e.target.value)}>{classes.data?.map((c) => <option key={c.id} value={c.id}>{name(c.name)}</option>)}</select>
              </label>
            )}
            {tab === "subjects" && (
              <label className="field">
                <span>{t("levels.subject")}</span>
                <select value={subjectId} onChange={(e) => setSubjectId(e.target.value)}>
                  <option value="">{t("levels.allSubjects")}</option>
                  {subjects.data?.filter((s) => classes.subjectIds?.has(s.id!) ?? true).map((s) => <option key={s.id} value={s.id}>{name(s.name)}</option>)}
                </select>
              </label>
            )}
          </div>
        )}
        {!family && student && (
          <div className="page-head"><h2>{student.name}</h2><button type="button" className="secondary" onClick={() => setPicked(null)}>{t("levels.backToClass")}</button></div>
        )}
        <ChildTabs family={home} />
        <ErrorText error={failed} />
        {query ? (
          <QueryState query={table}>
            {table.data && <LevelView key={`${tab}-${student?.id ?? chosenClass}`} table={table.data} tab={tab} caption={t(`levels.tabs.${tab}`)} onPick={!family && tab !== "teachers" && !student ? setPicked : undefined} ofOne={self || !!student} first={t(tab === "teachers" ? "levels.teacher" : tab === "subjects" && (self || student) ? "levels.subject" : "levels.student")} />}
          </QueryState>
        ) : (
          <p className="muted">{loading ? t("common.loading") : t("levels.none")}</p>
        )}
      </section>
    </>
  );
}

/** The chart and, under it, the same numbers as a table; a row's trend puts that row on the chart. */
export function LevelView({ table, tab, caption, first, ofOne, onPick }: { table: Table; tab: Tab; caption: string; first: string; ofOne: boolean; onPick?: (p: Picked) => void }) {
  const { t } = useTranslation();
  // One student's subjects open on all of them together; a class opens on its first student.
  const [chosen, setChosen] = useState<number | null>(ofOne ? null : 0);
  const top = useRef<HTMLDivElement>(null);
  if (table.rows.length === 0) return <p className="muted">{t("levels.none")}</p>;
  const shown = chosen != null && chosen < table.rows.length ? chosen : null;
  return (
    <>
      <div ref={top} className="level-top">
        <LevelChart table={table} chosen={shown} onChoose={setChosen} fallbackName={caption} pickLabel={t("levels.chart.show")} averageName={t(ofOne ? "levels.allSubjects" : tab === "teachers" ? "levels.chart.teachersAverage" : "levels.chart.classAverage")} />
      </div>
      <LevelGrid table={table} tab={tab} caption={caption} first={first} onPick={onPick} chosen={shown} onChoose={(i) => { setChosen(i); top.current?.scrollIntoView?.({ block: "start", behavior: "smooth" }); }} />
    </>
  );
}

function LevelGrid({ table, tab, caption, first, onPick, chosen, onChoose }: { table: Table; tab: Tab; caption: string; first: string; onPick?: (p: Picked) => void; chosen: number | null; onChoose: (i: number | null) => void }) {
  const { t, i18n } = useTranslation();
  const ar = i18n.language === "ar";
  const head = new Intl.DateTimeFormat(ar ? "ar-EG" : "en-GB", table.bucket === "WEEK" ? { day: "numeric", month: "short", timeZone: "UTC" } : { month: "long", timeZone: "UTC" });
  const what = (c: Cell) => [
    c.level ? t(`levels.level.${c.level}`) : t("levels.noData"),
    tab !== "attendance" && c.marks != null ? t("levels.marks", { value: percent(c.marks) }) : null,
    c.attendance != null ? t("levels.attendance", { value: percent(c.attendance) }) : null,
  ].filter(Boolean).join(" · ");
  const start = firstPeriod(table);
  const floor = floorOf(table);
  const cell = (c: Cell, key: string) => <td key={key} title={what(c)}><span className={`level ${c.level ?? "NONE"}`}>{percent(c.percent)}</span></td>;
  const cells = (r: Row, i: number | null) => (
    <>
      <td><span className={`level whole ${r.overall.level ?? "NONE"}`} title={what(r.overall)}>{percent(r.overall.percent)}{r.overall.level && <small>{t(`levels.level.${r.overall.level}`)}</small>}</span></td>
      <td>{r.overall.percent == null ? "—" : <button type="button" className="trend" title={t("levels.chart.showRow")} aria-pressed={table.rows.length > 1 ? chosen === i : undefined} onClick={() => onChoose(i)}><Direction way={r.direction} /><Spark row={r} floor={floor} /></button>}</td>
      {r.cells.slice(start).map((c, i) => cell(c, table.periods[start + i].key))}
    </>
  );
  return (
    <>
      <ul className="level-legend">
        {table.scale.map((s, i) => (
          <li key={s.level}><span className={`level ${s.level}`} aria-hidden />{t(`levels.level.${s.level}`)} <span className="muted" dir="ltr">{i === 0 ? `≥ ${s.from}%` : `${s.from}–${table.scale[i - 1].from}%`}</span></li>
        ))}
      </ul>
      <div className="level-scroll">
        <table className="table levels" aria-label={caption}>
          <thead><tr><th scope="col">{first}</th><th scope="col">{t("levels.overall")}</th><th scope="col">{t("levels.trend")}</th>{table.periods.slice(start).map((p) => <th scope="col" key={p.key}>{head.format(new Date(`${p.startsOn}T00:00:00Z`))}</th>)}</tr></thead>
          <tbody>
            {table.rows.map((r, i) => {
              const label = r.name ? localized(r.name as { ar: string; en?: string }, i18n.language) : "—";
              return (
                <tr key={r.id ?? i} className={table.rows.length > 1 && chosen === i ? "chosen" : undefined}>
                  <th scope="row">{onPick && r.id ? <button type="button" className="link" onClick={() => onPick({ id: r.id!, name: label })}>{label}</button> : label}{r.detail && <small>{r.detail}</small>}</th>
                  {cells(r, i)}
                </tr>
              );
            })}
          </tbody>
          {table.rows.length > 1 && <tfoot><tr><th scope="row">{t("levels.average")}</th>{cells(table.average as Row, null)}</tr></tfoot>}
        </table>
      </div>
    </>
  );
}
