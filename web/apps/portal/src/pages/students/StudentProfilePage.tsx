import { useState } from "react";
import { useTranslation } from "react-i18next";
import { Link, useLocation, useParams } from "react-router";
import { useMutation, useQuery, useQueryClient } from "@tanstack/react-query";
import { api, fetchBlob, saveBlob, unwrap, type Schemas } from "../../api/client";
import { useAuth } from "../../auth/AuthProvider";
import { localized } from "../../i18n";
import { pickYear, useClasses, useYears } from "../../lib/academic";
import { ErrorText, QueryState, today, useDateFormat } from "../../components/ui";

type Student = Schemas["Student"];
type Enrollment = Schemas["Enrollment"];
type Medical = Schemas["MedicalProfile"];
type Lifecycle = Schemas["StudentLifecycleChange"]["action"];

export function StudentProfilePage() {
  const { id = "" } = useParams();
  const { t, i18n } = useTranslation();
  const lng = i18n.language;
  const { can } = useAuth();
  const location = useLocation();
  const followUp = (location.state as { followUp?: unknown } | null)?.followUp;
  const fmt = useDateFormat();

  const student = useQuery({
    queryKey: ["student", id],
    queryFn: async () => unwrap(await api.GET("/api/v1/students/{id}", { params: { path: { id } } })) as Student,
  });
  const enrollments = useQuery({
    queryKey: ["student", id, "enrollments"],
    queryFn: async () => unwrap(await api.GET("/api/v1/students/{id}/enrollments", { params: { path: { id } } })) as Enrollment[],
  });
  const year = pickYear(useYears(student.data?.branchId ?? null).data);
  const classes = useClasses(year?.id);
  const className = (classId: string | undefined) => {
    const c = classes.data?.find((x) => x.id === classId);
    return c ? localized(c.name, lng) : "—";
  };

  const [printError, setPrintError] = useState<unknown>(null);
  const printCard = async () => {
    setPrintError(null);
    try {
      const { blob, fileName } = await fetchBlob(`/api/v1/students/${id}/id-card?format=PDF&locale=${lng}`);
      saveBlob(blob, fileName ?? `id-card-${student.data?.studentCode ?? id}.pdf`);
    } catch (e) {
      setPrintError(e);
    }
  };

  return (
    <QueryState query={student}>
      {student.data && (
        <>
          <div className="page-head">
            <div>
              <p className="muted"><Link to="/students">{t("students.title")}</Link></p>
              <h1>{localized(student.data.fullName, lng)}</h1>
              <p className="muted">
                <span dir="ltr" className="mono">{student.data.studentCode}</span> · <span className={`badge status-${student.data.status}`}>{t(`studentStatus.${student.data.status}`)}</span>
              </p>
            </div>
            <div className="actions">
              <button className="secondary" onClick={() => void printCard()}>{t("students.printCard")}</button>
            </div>
          </div>
          <ErrorText error={followUp} />
          <ErrorText error={printError} />

          <section className="card grid-2">
            <dl className="facts">
              <dt>{t("students.birthDate")}</dt><dd>{fmt(student.data.birthDate)}</dd>
              <dt>{t("students.gender")}</dt><dd>{t(`gender.${student.data.gender}`)}</dd>
              <dt>{t("students.nationalId")}</dt><dd dir="ltr" className="mono">{student.data.nationalIdMasked ?? "—"}</dd>
              <dt>{t("students.class")}</dt><dd>{student.data.currentEnrollment ? className(student.data.currentEnrollment.classSectionId) : t("students.noClass")}</dd>
            </dl>
            <div>
              <h2>{t("students.siblings")}</h2>
              {student.data.siblings?.length ? (
                <ul className="list">
                  {student.data.siblings.map((s) => <li key={s.id}><Link to={`/students/${s.id}`}>{localized(s.fullName, lng)}</Link></li>)}
                </ul>
              ) : <p className="muted">—</p>}
            </div>
          </section>

          <Guardians student={student.data} />
          {can("people:enrollment:update") && student.data.currentEnrollment && (
            <LifecycleForm studentId={id} classes={(classes.data ?? []).filter((c) => c.id !== student.data.currentEnrollment?.classSectionId)} />
          )}

          <section className="card">
            <h2>{t("students.enrollments")}</h2>
            <QueryState query={enrollments}>
              <table className="table">
                <thead><tr><th>{t("students.class")}</th><th>{t("students.from")}</th><th>{t("students.to")}</th><th>{t("students.status")}</th></tr></thead>
                <tbody>
                  {enrollments.data?.map((e) => (
                    <tr key={e.id}>
                      <td>{className(e.classSectionId)}</td>
                      <td>{fmt(e.enrolledOn)}</td>
                      <td>{fmt(e.leftOn)}</td>
                      <td>{t(`enrollmentStatus.${e.status}`)}{e.reason ? <span className="muted"> · {e.reason}</span> : null}</td>
                    </tr>
                  ))}
                </tbody>
              </table>
            </QueryState>
          </section>

          {can("people:medical:view") && <MedicalCard studentId={id} canEdit={can("people:medical:update")} />}
        </>
      )}
    </QueryState>
  );
}

function Guardians({ student }: { student: Student }) {
  const { t, i18n } = useTranslation();
  const { can } = useAuth();
  const qc = useQueryClient();
  const [name, setName] = useState("");
  const [phone, setPhone] = useState("");
  const [relation, setRelation] = useState<Schemas["GuardianLinkWrite"]["relation"]>("MOTHER");
  const link = useMutation({
    mutationFn: async () =>
      unwrap(
        await api.POST("/api/v1/students/{id}/guardians", {
          params: { path: { id: student.id! } },
          body: { guardian: { fullName: { ar: name.trim() || phone }, phone: phone.trim() }, relation, canView: true },
        }),
      ),
    onSuccess: () => {
      setName("");
      setPhone("");
      void qc.invalidateQueries({ queryKey: ["student", student.id] });
    },
  });
  return (
    <section className="card">
      <h2>{t("students.guardians")}</h2>
      <ul className="list">
        {student.guardians?.map((g) => (
          <li key={g.guardian?.id}>
            <div>
              <strong>{localized(g.guardian?.fullName, i18n.language)}</strong>{" "}
              <span className="muted">· {t(`relation.${g.relation}`)}{g.isPrimary ? ` · ${t("guardians.primary")}` : ""}</span>
            </div>
            <span dir="ltr" className="mono">{g.guardian?.phone}</span>
          </li>
        ))}
      </ul>
      {can("people:student:update") && (
        <form
          className="row end"
          onSubmit={(e) => {
            e.preventDefault();
            link.mutate();
          }}
        >
          <label className="field"><span>{t("guardians.name")}</span><input value={name} onChange={(e) => setName(e.target.value)} /></label>
          <label className="field"><span>{t("guardians.phone")}</span><input dir="ltr" type="tel" required value={phone} onChange={(e) => setPhone(e.target.value)} /></label>
          <label className="field">
            <span>{t("guardians.relation")}</span>
            <select value={relation} onChange={(e) => setRelation(e.target.value as typeof relation)}>
              {(["FATHER", "MOTHER", "GRANDPARENT", "SIBLING", "UNCLE", "AUNT", "LEGAL_GUARDIAN", "OTHER"] as const).map((r) => <option key={r} value={r}>{t(`relation.${r}`)}</option>)}
            </select>
          </label>
          <button className="secondary" disabled={link.isPending}>{t("guardians.link")}</button>
        </form>
      )}
      <ErrorText error={link.error} />
    </section>
  );
}

function LifecycleForm({ studentId, classes }: { studentId: string; classes: Schemas["ClassSection"][] }) {
  const { t, i18n } = useTranslation();
  const qc = useQueryClient();
  const [action, setAction] = useState<Lifecycle>("TRANSFER_CLASS");
  const [on, setOn] = useState(today());
  const [target, setTarget] = useState("");
  const [reason, setReason] = useState("");
  const change = useMutation({
    mutationFn: async () =>
      unwrap(
        await api.POST("/api/v1/students/{id}/lifecycle", {
          params: { path: { id: studentId } },
          body: { action, effectiveOn: on, targetClassId: action === "TRANSFER_CLASS" ? target : undefined, reason: reason.trim() || undefined },
        }),
      ),
    onSuccess: () => void qc.invalidateQueries({ queryKey: ["student", studentId] }),
  });
  return (
    <section className="card">
      <h2>{t("students.lifecycle")}</h2>
      <form
        className="row end"
        onSubmit={(e) => {
          e.preventDefault();
          if (action !== "TRANSFER_CLASS" && !window.confirm(t("students.confirmLifecycle"))) return;
          change.mutate();
        }}
      >
        <label className="field">
          <span>{t("students.action")}</span>
          <select value={action} onChange={(e) => setAction(e.target.value as Lifecycle)}>
            {(["TRANSFER_CLASS", "TRANSFER_OUT", "WITHDRAW", "GRADUATE"] as const).map((a) => <option key={a} value={a}>{t(`lifecycle.${a}`)}</option>)}
          </select>
        </label>
        <label className="field"><span>{t("students.effectiveOn")}</span><input type="date" required value={on} onChange={(e) => setOn(e.target.value)} /></label>
        {action === "TRANSFER_CLASS" ? (
          <label className="field">
            <span>{t("students.targetClass")}</span>
            <select required value={target} onChange={(e) => setTarget(e.target.value)}>
              <option value="" disabled>—</option>
              {classes.map((c) => <option key={c.id} value={c.id}>{localized(c.name, i18n.language)}</option>)}
            </select>
          </label>
        ) : (
          <label className="field grow"><span>{t("students.reason")}</span><input value={reason} onChange={(e) => setReason(e.target.value)} /></label>
        )}
        <button className="secondary" disabled={change.isPending}>{t("common.apply")}</button>
      </form>
      <ErrorText error={change.error} />
    </section>
  );
}

function MedicalCard({ studentId, canEdit }: { studentId: string; canEdit: boolean }) {
  const { t } = useTranslation();
  const qc = useQueryClient();
  const medical = useQuery({
    queryKey: ["student", studentId, "medical"],
    queryFn: async () => unwrap(await api.GET("/api/v1/students/{id}/medical", { params: { path: { id: studentId } } })) as Medical,
  });
  const [draft, setDraft] = useState<Medical | null>(null);
  const save = useMutation({
    mutationFn: async (body: Medical) => unwrap(await api.PUT("/api/v1/students/{id}/medical", { params: { path: { id: studentId } }, body })),
    onSuccess: () => {
      setDraft(null);
      void qc.invalidateQueries({ queryKey: ["student", studentId] });
    },
  });
  const fields = ["bloodType", "alertSummary", "allergies", "conditions", "medications"] as const;
  return (
    <section className="card">
      <div className="page-head">
        <h2>{t("medical.title")}</h2>
        {canEdit && !draft && medical.data && <button className="secondary" onClick={() => setDraft(medical.data)}>{t("common.edit")}</button>}
      </div>
      <p className="hint">{t("medical.privacy")}</p>
      <QueryState query={medical}>
        {draft ? (
          <form
            onSubmit={(e) => {
              e.preventDefault();
              save.mutate(draft);
            }}
          >
            {fields.map((f) => (
              <label key={f} className="field">
                <span>{t(`medical.${f}`)}</span>
                <input value={draft[f] ?? ""} onChange={(e) => setDraft({ ...draft, [f]: e.target.value || undefined })} />
              </label>
            ))}
            <ErrorText error={save.error} />
            <div className="row">
              <button className="primary narrow" disabled={save.isPending}>{t("common.save")}</button>
              <button type="button" className="secondary" onClick={() => setDraft(null)}>{t("common.cancel")}</button>
            </div>
          </form>
        ) : (
          <dl className="facts">
            {fields.map((f) => [<dt key={`${f}-t`}>{t(`medical.${f}`)}</dt>, <dd key={`${f}-d`}>{medical.data?.[f] || "—"}</dd>])}
            <dt>{t("medical.emergencyContacts")}</dt>
            <dd>{medical.data?.emergencyContacts?.map((c) => `${c.name} (${c.phone})`).join("، ") || "—"}</dd>
          </dl>
        )}
      </QueryState>
    </section>
  );
}
