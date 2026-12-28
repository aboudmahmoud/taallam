import { useEffect, useMemo, useState } from "react";
import { useTranslation } from "react-i18next";
import { useMutation, useQuery, useQueryClient } from "@tanstack/react-query";
import { api, unwrap, type Schemas } from "../../api/client";
import { useAuth } from "../../auth/AuthProvider";
import { localized } from "../../i18n";
import { pickYear, useMyClasses, useYears } from "../../lib/academic";
import { ErrorText, QueryState, today, useBranch } from "../../components/ui";
import { ChildTabs, useFamily } from "../../components/family";
import { formatTime } from "../../lib/time";

type Session = Schemas["AttendanceSession"];
type Status = Schemas["AttendanceStatus"];
type Student = Schemas["StudentSummary"];
type SummaryRow = Schemas["AttendanceSummaryRow"];
type StaffDay = Schemas["StaffAttendance"];

const STATUSES: Status[] = ["PRESENT", "ABSENT", "LATE", "EXCUSED"];
type Tab = "take" | "summary" | "staff";

/** Attendance (R9): take a class's daily attendance, see the summary, and staff check-in. */
export function AttendancePage() {
  const { t } = useTranslation();
  const { can } = useAuth();
  const tabs: Tab[] = [
    ...(can("attendance:record:create") ? (["take"] as const) : []),
    ...(can("attendance:record:view") ? (["summary"] as const) : []),
    ...(can("attendance:staff:check") || can("attendance:staff:view") ? (["staff"] as const) : []),
  ];
  const [tab, setTab] = useState<Tab>(tabs[0] ?? "take");
  return (
    <>
      <div className="page-head">
        <h1>{t("attendance.title")}</h1>
      </div>
      {tabs.length > 1 && <div className="tabs" role="tablist">
        {tabs.map((x) => (
          <button key={x} role="tab" aria-selected={tab === x} className={tab === x ? "tab active" : "tab"} onClick={() => setTab(x)}>
            {t(`attendance.tab.${x}`)}
          </button>
        ))}
      </div>}
      {tab === "take" && <TakeAttendance />}
      {tab === "summary" && <Summary />}
      {tab === "staff" && <StaffAttendance />}
    </>
  );
}

function useClassPicker() {
  const { branchId } = useBranch();
  const year = pickYear(useYears(branchId).data);
  const classes = useMyClasses(year?.id);
  const [classId, setClassId] = useState("");
  return { classes, classId: classId || classes.data?.[0]?.id || "", setClassId };
}

function ClassSelect({ picker }: { picker: ReturnType<typeof useClassPicker> }) {
  const { t, i18n } = useTranslation();
  return (
    <label className="field">
      <span>{t("timetable.class")}</span>
      <select value={picker.classId} onChange={(e) => picker.setClassId(e.target.value)}>
        {picker.classes.data?.map((c) => <option key={c.id} value={c.id}>{localized(c.name, i18n.language)}</option>)}
      </select>
    </label>
  );
}

function TakeAttendance() {
  const { t, i18n } = useTranslation();
  const qc = useQueryClient();
  const picker = useClassPicker();
  const [onDate, setOnDate] = useState(today());
  const classId = picker.classId;

  const roster = useQuery({
    queryKey: ["class-students", classId, onDate],
    enabled: !!classId,
    queryFn: async () => unwrap(await api.GET("/api/v1/classes/{id}/students", { params: { path: { id: classId }, query: { asOf: onDate } } })) as Student[],
  });
  const sessions = useQuery({
    queryKey: ["attendance-sessions", classId, onDate],
    enabled: !!classId,
    queryFn: async () => unwrap(await api.GET("/api/v1/attendance/sessions", { params: { query: { classId, from: onDate, to: onDate } } })) as Session[],
  });
  const saved = sessions.data?.find((s) => s.mode === "DAILY");
  const savedStatus = useMemo(() => new Map(saved?.records.map((r) => [r.studentId, r]) ?? []), [saved]);

  const [marks, setMarks] = useState<Record<string, Status>>({});
  useEffect(() => setMarks({}), [classId, onDate, saved?.submittedAt]);
  const statusOf = (id: string): Status => marks[id] ?? savedStatus.get(id)?.status ?? "PRESENT";

  // One key per attempt: a retried request after a lost answer is not applied twice.
  const [attemptKey, setAttemptKey] = useState(() => crypto.randomUUID());
  const submit = useMutation({
    mutationFn: async () =>
      unwrap(
        await api.POST("/api/v1/attendance/sessions", {
          params: { header: { "Idempotency-Key": attemptKey } },
          body: {
            classSectionId: classId, onDate, mode: "DAILY",
            records: (roster.data ?? []).map((s) => ({ studentId: s.id!, status: statusOf(s.id!), takenAt: new Date().toISOString() })),
          },
        }),
      ) as Session,
    onSuccess: () => {
      setAttemptKey(crypto.randomUUID());
      void qc.invalidateQueries({ queryKey: ["attendance-sessions", classId, onDate] });
    },
  });
  const absent = (roster.data ?? []).filter((s) => statusOf(s.id!) === "ABSENT").length;

  return (
    <section className="card">
      <div className="row end">
        <ClassSelect picker={picker} />
        <label className="field">
          <span>{t("attendance.date")}</span>
          <input type="date" max={today()} value={onDate} onChange={(e) => setOnDate(e.target.value)} />
        </label>
        <button className="secondary" onClick={() => setMarks(Object.fromEntries((roster.data ?? []).map((s) => [s.id!, "PRESENT" as Status])))}>
          {t("attendance.allPresent")}
        </button>
      </div>
      {saved && <p className="muted small">{t("attendance.savedAt", { time: formatTime(saved.submittedAt, i18n.language) })}</p>}
      <QueryState query={roster}>
        <table className="table">
          <thead>
            <tr>
              <th>{t("students.name")}</th>
              <th>{t("attendance.status")}</th>
            </tr>
          </thead>
          <tbody>
            {roster.data?.map((s) => (
              <tr key={s.id}>
                <td>
                  {localized(s.fullName!, i18n.language)}
                  {savedStatus.get(s.id!)?.source === "QR" && <span className="badge">{t("attendance.byQr")}</span>}
                </td>
                <td>
                  <div className="segmented" role="radiogroup" aria-label={localized(s.fullName!, i18n.language)}>
                    {STATUSES.map((st) => (
                      <button
                        key={st}
                        type="button"
                        role="radio"
                        aria-checked={statusOf(s.id!) === st}
                        className={statusOf(s.id!) === st ? `on ${st.toLowerCase()}` : "secondary"}
                        onClick={() => setMarks({ ...marks, [s.id!]: st })}
                      >
                        {t(`attendance.statusName.${st}`)}
                      </button>
                    ))}
                  </div>
                </td>
              </tr>
            ))}
          </tbody>
        </table>
        {roster.data?.length === 0 && <p className="muted">{t("attendance.noStudents")}</p>}
      </QueryState>
      <div className="save-bar">
        <span className="muted">{t("attendance.absentCount", { count: absent })}</span>
        <button onClick={() => submit.mutate()} disabled={submit.isPending || !roster.data?.length}>{t("attendance.save")}</button>
      </div>
      {submit.isSuccess && <p className="ok" role="status">{t("attendance.saved")}</p>}
      <ErrorText error={submit.error} />
      <p className="muted small">{t("attendance.notifyHint")}</p>
    </section>
  );
}

function Summary() {
  const { t, i18n } = useTranslation();
  const home = useFamily();
  const picker = useClassPicker();
  const query = home.family ? (home.child ? { studentId: home.child.id } : {}) : { classId: picker.classId };
  const ready = home.self || (home.parent ? !!home.child : !!picker.classId);
  const [range, setRange] = useState(() => ({ from: today().slice(0, 8) + "01", to: today() }));
  const roster = useQuery({
    queryKey: ["class-students", picker.classId, range.to],
    enabled: !!picker.classId && !home.family,
    queryFn: async () => unwrap(await api.GET("/api/v1/classes/{id}/students", { params: { path: { id: picker.classId } } })) as Student[],
  });
  const summary = useQuery({
    queryKey: ["attendance-summary", query, range],
    enabled: ready,
    queryFn: async () =>
      unwrap(await api.GET("/api/v1/attendance/summary", { params: { query: { ...query, from: range.from, to: range.to } } })) as SummaryRow[],
  });
  const names = new Map(roster.data?.map((s) => [s.id, localized(s.fullName!, i18n.language)]) ?? []);
  const pct = new Intl.NumberFormat(i18n.language === "ar" ? "ar-EG" : "en-GB", { style: "percent", maximumFractionDigits: 0 });
  return (
    <section className="card">
      <ChildTabs family={home} />
      <div className="row end">
        {!home.family && <ClassSelect picker={picker} />}
        <label className="field">
          <span>{t("attendance.from")}</span>
          <input type="date" value={range.from} onChange={(e) => setRange({ ...range, from: e.target.value })} />
        </label>
        <label className="field">
          <span>{t("attendance.to")}</span>
          <input type="date" value={range.to} onChange={(e) => setRange({ ...range, to: e.target.value })} />
        </label>
      </div>
      <QueryState query={summary}>
        <table className="table">
          <thead>
            <tr>
              {!home.family && <th>{t("students.name")}</th>}
              {STATUSES.map((s) => <th key={s}>{t(`attendance.statusName.${s}`)}</th>)}
              <th>{t("attendance.rate")}</th>
            </tr>
          </thead>
          <tbody>
            {summary.data?.map((r) => (
              <tr key={r.studentId}>
                {!home.family && <td>{names.get(r.studentId) ?? "—"}</td>}
                <td>{r.present}</td>
                <td>{r.absent}</td>
                <td>{r.late}</td>
                <td>{r.excused}</td>
                <td>{r.attendanceRate == null ? "—" : pct.format(r.attendanceRate)}</td>
              </tr>
            ))}
          </tbody>
        </table>
      </QueryState>
    </section>
  );
}

function StaffAttendance() {
  const { t, i18n } = useTranslation();
  const { can } = useAuth();
  const qc = useQueryClient();
  const { branchId } = useBranch();
  const [onDate, setOnDate] = useState(today());
  const list = useQuery({
    queryKey: ["staff-attendance", onDate, branchId],
    enabled: can("attendance:staff:view"),
    queryFn: async () => unwrap(await api.GET("/api/v1/staff-attendance", { params: { query: { from: onDate, to: onDate, branchId: branchId ?? undefined } } })) as StaffDay[],
  });
  const staff = useQuery({
    queryKey: ["staff-all", branchId],
    enabled: !!branchId && can("people:staff:view") && can("attendance:staff:view"),
    queryFn: async () =>
      (unwrap(await api.GET("/api/v1/staff", { params: { query: { branchId: branchId!, limit: 200 } } })) as { items?: Schemas["Staff"][] }).items ?? [],
  });
  const check = useMutation({
    mutationFn: async (direction: "IN" | "OUT") => unwrap(await api.POST("/api/v1/staff-attendance", { body: { direction } })) as StaffDay,
    onSuccess: () => void qc.invalidateQueries({ queryKey: ["staff-attendance"] }),
  });
  const names = new Map(staff.data?.map((s) => [s.id, localized(s.fullName, i18n.language)]) ?? []);
  const time = (iso?: string) => formatTime(iso, i18n.language);
  return (
    <section className="card">
      {can("attendance:staff:check") && (
        <div className="row">
          <button onClick={() => check.mutate("IN")} disabled={check.isPending}>{t("attendance.checkIn")}</button>
          <button className="secondary" onClick={() => check.mutate("OUT")} disabled={check.isPending}>{t("attendance.checkOut")}</button>
          {check.data && <span className="ok" role="status">{t(check.variables === "IN" ? "attendance.checkedIn" : "attendance.checkedOut", { time: time(check.variables === "IN" ? check.data.checkIn : check.data.checkOut) })}</span>}
        </div>
      )}
      <ErrorText error={check.error} />
      {can("attendance:staff:view") && (
        <>
          <label className="field inline">
            <span>{t("attendance.date")}</span>
            <input type="date" value={onDate} onChange={(e) => setOnDate(e.target.value)} />
          </label>
          <QueryState query={list}>
            <table className="table">
              <thead>
                <tr>
                  <th>{t("staff.name")}</th>
                  <th>{t("attendance.checkIn")}</th>
                  <th>{t("attendance.checkOut")}</th>
                  <th>{t("attendance.status")}</th>
                </tr>
              </thead>
              <tbody>
                {list.data?.map((r) => (
                  <tr key={r.id}>
                    <td>{names.get(r.staffId) ?? "—"}</td>
                    <td>{time(r.checkIn)}</td>
                    <td>{time(r.checkOut)}</td>
                    <td>{t(`attendance.staffStatus.${r.status}`)}</td>
                  </tr>
                ))}
              </tbody>
            </table>
          </QueryState>
        </>
      )}
    </section>
  );
}
