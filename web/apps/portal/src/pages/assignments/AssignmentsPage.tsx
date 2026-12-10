import { useState } from "react";
import { useTranslation } from "react-i18next";
import { useMutation, useQuery, useQueryClient } from "@tanstack/react-query";
import { api, unwrap, type Schemas } from "../../api/client";
import { useAuth } from "../../auth/AuthProvider";
import { localized } from "../../i18n";
import { pickYear, useClasses, useSubjects, useYears } from "../../lib/academic";
import { BranchPicker, ErrorText, QueryState, today, useBranch, useDateFormat } from "../../components/ui";

type Assignment = Schemas["TeachingAssignment"];
type Staff = Schemas["Staff"];

/**
 * Who teaches what to which class. Changing a teacher mid-year closes the old assignment and opens a new one,
 * so history (and "as of" views) stays correct.
 */
export function AssignmentsPage() {
  const { t, i18n } = useTranslation();
  const lng = i18n.language;
  const { can } = useAuth();
  const qc = useQueryClient();
  const fmt = useDateFormat();
  const { branches, branchId, setBranchId } = useBranch();
  const year = pickYear(useYears(branchId).data);
  const classes = useClasses(year?.id);
  const subjects = useSubjects();
  const [classId, setClassId] = useState("");
  const [asOf, setAsOf] = useState("");
  const [reassigning, setReassigning] = useState<string | null>(null);

  const staff = useQuery({
    queryKey: ["staff-all", branchId],
    enabled: !!branchId && can("people:staff:view"),
    queryFn: async () =>
      (unwrap(await api.GET("/api/v1/staff", { params: { query: { branchId: branchId!, limit: 200 } } })) as { items?: Staff[] }).items ?? [],
  });
  const list = useQuery({
    queryKey: ["assignments", year?.id, classId, asOf],
    enabled: !!year,
    queryFn: async () =>
      unwrap(
        await api.GET("/api/v1/teaching-assignments", {
          params: { query: { academicYearId: year!.id, classId: classId || undefined, asOf: asOf || undefined } },
        }),
      ) as Assignment[],
  });

  const [form, setForm] = useState({ teacherId: "", subjectId: "", classSectionId: "", validFrom: today() });
  const create = useMutation({
    mutationFn: async () =>
      unwrap(await api.POST("/api/v1/teaching-assignments", { body: { academicYearId: year!.id!, ...form, role: "PRIMARY" } })),
    onSuccess: () => void qc.invalidateQueries({ queryKey: ["assignments"] }),
  });

  return (
    <>
      <div className="page-head">
        <h1>{t("assignments.title")}</h1>
        <BranchPicker branches={branches} value={branchId} onChange={setBranchId} />
      </div>
      {!year && <p className="muted">{t("assignments.noYear")}</p>}

      {year && can("curriculum:assignment:create") && (
        <form
          className="card row end"
          onSubmit={(e) => {
            e.preventDefault();
            create.mutate();
          }}
        >
          <label className="field">
            <span>{t("assignments.teacher")}</span>
            <select required value={form.teacherId} onChange={(e) => setForm({ ...form, teacherId: e.target.value })}>
              <option value="" disabled>—</option>
              {staff.data?.map((s) => <option key={s.id} value={s.id}>{localized(s.fullName, lng)}</option>)}
            </select>
          </label>
          <label className="field">
            <span>{t("assignments.subject")}</span>
            <select required value={form.subjectId} onChange={(e) => setForm({ ...form, subjectId: e.target.value })}>
              <option value="" disabled>—</option>
              {subjects.data?.map((s) => <option key={s.id} value={s.id}>{localized(s.name, lng)}</option>)}
            </select>
          </label>
          <label className="field">
            <span>{t("assignments.class")}</span>
            <select required value={form.classSectionId} onChange={(e) => setForm({ ...form, classSectionId: e.target.value })}>
              <option value="" disabled>—</option>
              {classes.data?.map((c) => <option key={c.id} value={c.id}>{localized(c.name, lng)}</option>)}
            </select>
          </label>
          <label className="field">
            <span>{t("assignments.from")}</span>
            <input type="date" required value={form.validFrom} onChange={(e) => setForm({ ...form, validFrom: e.target.value })} />
          </label>
          <button className="primary narrow" disabled={create.isPending}>{t("assignments.assign")}</button>
          <ErrorText error={create.error} />
        </form>
      )}

      <section className="card">
        <div className="filters">
          <label className="field">
            <span>{t("assignments.class")}</span>
            <select value={classId} onChange={(e) => setClassId(e.target.value)}>
              <option value="">{t("common.all")}</option>
              {classes.data?.map((c) => <option key={c.id} value={c.id}>{localized(c.name, lng)}</option>)}
            </select>
          </label>
          <label className="field">
            <span>{t("assignments.asOf")}</span>
            <input type="date" value={asOf} onChange={(e) => setAsOf(e.target.value)} />
          </label>
        </div>
        <QueryState query={list}>
          {list.data?.length === 0 ? (
            <p className="muted">{t("assignments.empty")}</p>
          ) : (
            <table className="table">
              <thead>
                <tr><th>{t("assignments.class")}</th><th>{t("assignments.subject")}</th><th>{t("assignments.teacher")}</th><th>{t("assignments.period")}</th><th /></tr>
              </thead>
              <tbody>
                {list.data?.map((a) => (
                  <tr key={a.id}>
                    <td>{localized(a.className, lng)}</td>
                    <td>{localized(a.subjectName, lng)}</td>
                    <td>{localized(a.teacherName, lng)}</td>
                    <td>{fmt(a.validFrom)} – {a.validTo ? fmt(a.validTo) : t("assignments.current")}</td>
                    <td>
                      {!a.validTo && can("curriculum:assignment:update") && (
                        reassigning === a.id ? (
                          <Reassign assignment={a} staff={staff.data ?? []} onDone={() => setReassigning(null)} />
                        ) : (
                          <button className="link" onClick={() => setReassigning(a.id!)}>{t("assignments.change")}</button>
                        )
                      )}
                    </td>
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

function Reassign({ assignment, staff, onDone }: { assignment: Assignment; staff: Staff[]; onDone: () => void }) {
  const { t, i18n } = useTranslation();
  const qc = useQueryClient();
  const [teacher, setTeacher] = useState("");
  const [from, setFrom] = useState(today());
  const change = useMutation({
    mutationFn: async () =>
      unwrap(
        await api.POST("/api/v1/teaching-assignments/{id}/reassign", {
          params: { path: { id: assignment.id! } },
          body: { newTeacherId: teacher, effectiveFrom: from },
        }),
      ),
    onSuccess: () => {
      void qc.invalidateQueries({ queryKey: ["assignments"] });
      onDone();
    },
  });
  return (
    <form
      className="row end compact"
      onSubmit={(e) => {
        e.preventDefault();
        change.mutate();
      }}
    >
      <select aria-label={t("assignments.newTeacher")} required value={teacher} onChange={(e) => setTeacher(e.target.value)}>
        <option value="" disabled>{t("assignments.newTeacher")}</option>
        {staff.filter((s) => s.id !== assignment.teacherId).map((s) => <option key={s.id} value={s.id}>{localized(s.fullName, i18n.language)}</option>)}
      </select>
      <input aria-label={t("assignments.from")} type="date" required value={from} onChange={(e) => setFrom(e.target.value)} />
      <button className="secondary" disabled={change.isPending}>{t("common.apply")}</button>
      <button type="button" className="link" onClick={onDone}>{t("common.cancel")}</button>
      <ErrorText error={change.error} />
    </form>
  );
}
