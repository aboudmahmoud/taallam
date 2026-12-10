import { useState } from "react";
import { useTranslation } from "react-i18next";
import { Link, useNavigate, useSearchParams } from "react-router";
import { useInfiniteQuery, useMutation } from "@tanstack/react-query";
import { api, unwrap, type Schemas } from "../../api/client";
import { useAuth } from "../../auth/AuthProvider";
import { localized } from "../../i18n";
import { pickYear, useClasses, useYears } from "../../lib/academic";
import { BranchPicker, ErrorText, NameFields, QueryState, today, useBranch } from "../../components/ui";

type StudentPage = Schemas["StudentPage"];
type StudentStatus = Schemas["StudentStatus"];
const STATUSES: StudentStatus[] = ["ACTIVE", "APPLICANT", "WITHDRAWN", "TRANSFERRED", "GRADUATED", "ALUMNI"];

export function StudentsPage() {
  const { t, i18n } = useTranslation();
  const { can } = useAuth();
  const lng = i18n.language;
  const { branches, branchId, setBranchId } = useBranch();
  const year = pickYear(useYears(branchId).data);
  const classes = useClasses(year?.id);
  const [q, setQ] = useState("");
  const [search, setSearch] = useState("");
  const [classId, setClassId] = useState(useSearchParams()[0].get("classId") ?? "");
  const [status, setStatus] = useState<StudentStatus | "">("");
  const [adding, setAdding] = useState(false);

  const list = useInfiniteQuery({
    queryKey: ["students", search, classId, status],
    initialPageParam: undefined as string | undefined,
    queryFn: async ({ pageParam }) =>
      unwrap(
        await api.GET("/api/v1/students", {
          params: { query: { q: search || undefined, classId: classId || undefined, status: status || undefined, cursor: pageParam, limit: 50 } },
        }),
      ) as StudentPage,
    getNextPageParam: (last) => last.nextCursor ?? undefined,
  });
  const rows = list.data?.pages.flatMap((p) => p.items ?? []) ?? [];

  return (
    <>
      <div className="page-head">
        <h1>{t("students.title")}</h1>
        <div className="actions">
          <BranchPicker branches={branches} value={branchId} onChange={setBranchId} />
          {can("people:student:create") && (
            <button className="primary narrow" onClick={() => setAdding((v) => !v)}>{adding ? t("common.cancel") : t("students.add")}</button>
          )}
        </div>
      </div>

      {adding && branchId && <NewStudent branchId={branchId} yearId={year?.id} classes={classes.data ?? []} />}

      <form
        className="card filters"
        role="search"
        onSubmit={(e) => {
          e.preventDefault();
          setSearch(q.trim());
        }}
      >
        <label className="field grow">
          <span>{t("students.search")}</span>
          <input type="search" value={q} placeholder={t("students.searchHint")} onChange={(e) => setQ(e.target.value)} />
        </label>
        <label className="field">
          <span>{t("students.class")}</span>
          <select value={classId} onChange={(e) => setClassId(e.target.value)}>
            <option value="">{t("common.all")}</option>
            {classes.data?.map((c) => <option key={c.id} value={c.id}>{localized(c.name, lng)}</option>)}
          </select>
        </label>
        <label className="field">
          <span>{t("students.status")}</span>
          <select value={status} onChange={(e) => setStatus(e.target.value as StudentStatus | "")}>
            <option value="">{t("common.all")}</option>
            {STATUSES.map((s) => <option key={s} value={s}>{t(`studentStatus.${s}`)}</option>)}
          </select>
        </label>
        <button className="secondary" type="submit">{t("common.search")}</button>
      </form>

      <section className="card">
        <QueryState query={list}>
          {rows.length === 0 ? (
            <p className="muted">{t("students.empty")}</p>
          ) : (
            <table className="table">
              <thead>
                <tr>
                  <th>{t("students.code")}</th>
                  <th>{t("students.name")}</th>
                  <th>{t("students.class")}</th>
                  <th>{t("students.status")}</th>
                </tr>
              </thead>
              <tbody>
                {rows.map((s) => (
                  <tr key={s.id}>
                    <td dir="ltr" className="mono">{s.studentCode}</td>
                    <td>
                      <Link to={`/students/${s.id}`}>{localized(s.fullName, lng)}</Link>
                      {s.hasMedicalAlert && <span className="badge danger" title={t("students.medicalAlert")}>⚕</span>}
                    </td>
                    <td>{s.className ? localized(s.className, lng) : <span className="muted">—</span>}</td>
                    <td><span className={`badge status-${s.status}`}>{t(`studentStatus.${s.status}`)}</span></td>
                  </tr>
                ))}
              </tbody>
            </table>
          )}
          {list.hasNextPage && (
            <button className="secondary" disabled={list.isFetchingNextPage} onClick={() => void list.fetchNextPage()}>{t("common.more")}</button>
          )}
        </QueryState>
      </section>
    </>
  );
}

function NewStudent({ branchId, yearId, classes }: { branchId: string; yearId: string | undefined; classes: Schemas["ClassSection"][] }) {
  const { t, i18n } = useTranslation();
  const navigate = useNavigate();
  const [name, setName] = useState<{ ar: string; en?: string }>({ ar: "" });
  const [birthDate, setBirthDate] = useState("");
  const [gender, setGender] = useState<"MALE" | "FEMALE">("MALE");
  const [nationalId, setNationalId] = useState("");
  const [classId, setClassId] = useState("");
  const [guardianName, setGuardianName] = useState("");
  const [guardianPhone, setGuardianPhone] = useState("");
  const [relation, setRelation] = useState<"FATHER" | "MOTHER" | "LEGAL_GUARDIAN">("FATHER");

  const create = useMutation({
    mutationFn: async () => {
      const student = unwrap(
        await api.POST("/api/v1/students", {
          body: { branchId, fullName: name, birthDate, gender, nationalId: nationalId.trim() || undefined },
        }),
      );
      const id = student.id!;
      // The student now exists: a failure in the follow-up steps is reported on the profile, where it can be completed.
      try {
      if (guardianPhone.trim()) {
        unwrap(
          await api.POST("/api/v1/students/{id}/guardians", {
            params: { path: { id } },
            body: { guardian: { fullName: { ar: guardianName.trim() || guardianPhone }, phone: guardianPhone.trim() }, relation, isPrimary: true, canView: true },
          }),
        );
      }
      if (classId && yearId) {
        unwrap(
          await api.POST("/api/v1/students/{id}/enrollments", {
            params: { path: { id } },
            body: { academicYearId: yearId, classSectionId: classId, enrolledOn: today() },
          }),
        );
      }
      } catch (followUp) {
        return { id, followUp };
      }
      return { id, followUp: undefined };
    },
    onSuccess: ({ id, followUp }) => void navigate(`/students/${id}`, { state: { followUp } }),
  });

  return (
    <form
      className="card"
      onSubmit={(e) => {
        e.preventDefault();
        create.mutate();
      }}
    >
      <h2>{t("students.add")}</h2>
      <NameFields value={name} onChange={setName} />
      <div className="row">
        <label className="field">
          <span>{t("students.birthDate")}</span>
          <input type="date" required value={birthDate} onChange={(e) => setBirthDate(e.target.value)} />
        </label>
        <label className="field">
          <span>{t("students.gender")}</span>
          <select value={gender} onChange={(e) => setGender(e.target.value as "MALE" | "FEMALE")}>
            <option value="MALE">{t("gender.MALE")}</option>
            <option value="FEMALE">{t("gender.FEMALE")}</option>
          </select>
        </label>
        <label className="field">
          <span>{t("students.nationalId")}</span>
          <input dir="ltr" inputMode="numeric" pattern="[0-9٠-٩]{14}" value={nationalId} onChange={(e) => setNationalId(e.target.value)} />
          <small>{t("students.nationalIdHint")}</small>
        </label>
      </div>
      <div className="row">
        <label className="field">
          <span>{t("students.class")}</span>
          <select value={classId} onChange={(e) => setClassId(e.target.value)}>
            <option value="">{t("students.noClass")}</option>
            {classes.map((c) => <option key={c.id} value={c.id}>{localized(c.name, i18n.language)} ({c.enrolledCount ?? 0}/{c.capacity ?? "∞"})</option>)}
          </select>
        </label>
      </div>
      <fieldset className="row">
        <legend>{t("students.primaryGuardian")}</legend>
        <label className="field">
          <span>{t("guardians.name")}</span>
          <input value={guardianName} onChange={(e) => setGuardianName(e.target.value)} />
        </label>
        <label className="field">
          <span>{t("guardians.phone")}</span>
          <input dir="ltr" type="tel" placeholder="01xxxxxxxxx" value={guardianPhone} onChange={(e) => setGuardianPhone(e.target.value)} />
        </label>
        <label className="field">
          <span>{t("guardians.relation")}</span>
          <select value={relation} onChange={(e) => setRelation(e.target.value as typeof relation)}>
            {(["FATHER", "MOTHER", "LEGAL_GUARDIAN"] as const).map((r) => <option key={r} value={r}>{t(`relation.${r}`)}</option>)}
          </select>
        </label>
      </fieldset>
      <ErrorText error={create.error} />
      <button className="primary narrow" disabled={create.isPending}>{t("common.save")}</button>
    </form>
  );
}
