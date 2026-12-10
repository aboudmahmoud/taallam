import { useState } from "react";
import { useTranslation } from "react-i18next";
import { useSearchParams } from "react-router";
import { useInfiniteQuery, useMutation, useQueryClient } from "@tanstack/react-query";
import { api, unwrap, type Schemas } from "../../api/client";
import { useAuth } from "../../auth/AuthProvider";
import { localized } from "../../i18n";
import { useSubjects } from "../../lib/academic";
import { BranchPicker, ErrorText, NameFields, QueryState, useBranch } from "../../components/ui";

type Staff = Schemas["Staff"];
type StaffPage = { items?: Staff[]; nextCursor?: string | null };

export function StaffPage() {
  const { t, i18n } = useTranslation();
  const lng = i18n.language;
  const { can } = useAuth();
  const { branches, branchId, setBranchId } = useBranch();
  const subjects = useSubjects();
  const asked = useSearchParams()[0].get("q") ?? "";
  const [q, setQ] = useState(asked);
  const [search, setSearch] = useState(asked);
  const [adding, setAdding] = useState(false);

  const list = useInfiniteQuery({
    queryKey: ["staff", branchId, search],
    enabled: !!branchId,
    initialPageParam: undefined as string | undefined,
    queryFn: async ({ pageParam }) =>
      unwrap(await api.GET("/api/v1/staff", { params: { query: { branchId: branchId!, q: search || undefined, cursor: pageParam, limit: 50 } } })) as StaffPage,
    getNextPageParam: (last) => last.nextCursor ?? undefined,
  });
  const rows = list.data?.pages.flatMap((p) => p.items ?? []) ?? [];
  const subjectName = (id: string | undefined) => localized(subjects.data?.find((s) => s.id === id)?.name, lng);

  return (
    <>
      <div className="page-head">
        <h1>{t("staff.title")}</h1>
        <div className="actions">
          <BranchPicker branches={branches} value={branchId} onChange={setBranchId} />
          {can("people:staff:create") && (
            <button className="primary narrow" onClick={() => setAdding((v) => !v)}>{adding ? t("common.cancel") : t("staff.add")}</button>
          )}
        </div>
      </div>
      {adding && branchId && <NewStaff branchId={branchId} subjects={subjects.data ?? []} onDone={() => setAdding(false)} />}

      <form
        className="card filters"
        role="search"
        onSubmit={(e) => {
          e.preventDefault();
          setSearch(q.trim());
        }}
      >
        <label className="field grow">
          <span>{t("staff.search")}</span>
          <input type="search" value={q} onChange={(e) => setQ(e.target.value)} />
        </label>
        <button className="secondary" type="submit">{t("common.search")}</button>
      </form>

      <section className="card">
        <QueryState query={list}>
          {rows.length === 0 ? (
            <p className="muted">{t("staff.empty")}</p>
          ) : (
            <table className="table">
              <thead>
                <tr><th>{t("staff.code")}</th><th>{t("staff.name")}</th><th>{t("staff.jobTitle")}</th><th>{t("staff.subjects")}</th><th>{t("staff.load")}</th></tr>
              </thead>
              <tbody>
                {rows.map((s) => {
                  const over = s.maxWeeklyPeriods != null && (s.currentWeeklyPeriods ?? 0) > s.maxWeeklyPeriods;
                  return (
                    <tr key={s.id}>
                      <td dir="ltr" className="mono">{s.staffCode}</td>
                      <td>{localized(s.fullName, lng)}<div className="muted" dir="ltr">{s.phone}</div></td>
                      <td>{s.jobTitle}</td>
                      <td>{s.teachables?.map((x) => subjectName(x.subjectId)).filter(Boolean).join("، ") || "—"}</td>
                      <td className={over ? "error" : undefined}>
                        {s.currentWeeklyPeriods ?? 0}{s.maxWeeklyPeriods != null ? ` / ${s.maxWeeklyPeriods}` : ""}
                      </td>
                    </tr>
                  );
                })}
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

function NewStaff({ branchId, subjects, onDone }: { branchId: string; subjects: Schemas["Subject"][]; onDone: () => void }) {
  const { t, i18n } = useTranslation();
  const qc = useQueryClient();
  const [name, setName] = useState<{ ar: string; en?: string }>({ ar: "" });
  const [phone, setPhone] = useState("");
  const [jobTitle, setJobTitle] = useState("");
  const [maxPeriods, setMaxPeriods] = useState("");
  const [teach, setTeach] = useState<string[]>([]);
  const create = useMutation({
    mutationFn: async () =>
      unwrap(
        await api.POST("/api/v1/staff", {
          body: {
            branchId, fullName: name, phone: phone.trim() || undefined, jobTitle: jobTitle.trim(),
            maxWeeklyPeriods: maxPeriods ? Number(maxPeriods) : undefined, teachables: teach.map((subjectId) => ({ subjectId })),
          },
        }),
      ),
    onSuccess: () => {
      void qc.invalidateQueries({ queryKey: ["staff"] });
      onDone();
    },
  });
  return (
    <form
      className="card"
      onSubmit={(e) => {
        e.preventDefault();
        create.mutate();
      }}
    >
      <h2>{t("staff.add")}</h2>
      <NameFields value={name} onChange={setName} />
      <div className="row">
        <label className="field"><span>{t("staff.phone")}</span><input dir="ltr" type="tel" value={phone} onChange={(e) => setPhone(e.target.value)} /><small>{t("staff.phoneHint")}</small></label>
        <label className="field"><span>{t("staff.jobTitle")}</span><input required value={jobTitle} onChange={(e) => setJobTitle(e.target.value)} /></label>
        <label className="field"><span>{t("staff.maxPeriods")}</span><input type="number" min={0} max={60} value={maxPeriods} onChange={(e) => setMaxPeriods(e.target.value)} /></label>
      </div>
      <fieldset>
        <legend>{t("staff.subjects")}</legend>
        <div className="chips">
          {subjects.map((s) => (
            <label key={s.id} className="check">
              <input
                type="checkbox"
                checked={teach.includes(s.id!)}
                onChange={(e) => setTeach((v) => (e.target.checked ? [...v, s.id!] : v.filter((x) => x !== s.id)))}
              />
              {localized(s.name, i18n.language)}
            </label>
          ))}
        </div>
      </fieldset>
      <ErrorText error={create.error} />
      <button className="primary narrow" disabled={create.isPending}>{t("common.save")}</button>
    </form>
  );
}
