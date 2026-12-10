import { useState } from "react";
import { useTranslation } from "react-i18next";
import { useMutation, useQuery, useQueryClient } from "@tanstack/react-query";
import { api, fetchBlob, saveBlob, unwrap, uploadFile, type Schemas } from "../../api/client";
import { isFinished, useJob } from "../../api/jobs";
import { pickYear, useYears } from "../../lib/academic";
import { BranchPicker, ErrorText, useBranch } from "../../components/ui";

type Report = Schemas["ImportReport"];
type Entity = Schemas["ImportEntity"];

/** Entities with an import handler on the server today. */
export const IMPORTABLE: Entity[] = ["STUDENTS", "GUARDIANS", "STAFF", "CLASSES", "SUBJECTS"];
/** Entities whose rows are tied to an academic year (classes, and students' class enrolment). */
const NEEDS_YEAR = new Set<Entity>(["STUDENTS", "CLASSES"]);

function useReport(jobId: string | null, finished: boolean) {
  return useQuery({
    queryKey: ["import-report", jobId],
    enabled: !!jobId && finished,
    queryFn: async () => unwrap(await api.GET("/api/v1/imports/{id}/report", { params: { path: { id: jobId! } } })) as Report,
  });
}

/**
 * Import wizard: template → upload → dry run with a row-level report → commit.
 * Nothing is written until the user commits, and invalid rows can be skipped or fixed and re-uploaded.
 */
export function ImportsPage() {
  const { t, i18n } = useTranslation();
  const qc = useQueryClient();
  const { branches, branchId, setBranchId } = useBranch();
  const year = pickYear(useYears(branchId).data);
  const [entity, setEntity] = useState<Entity>("STUDENTS");
  const [file, setFile] = useState<File | null>(null);
  const [dryRunId, setDryRunId] = useState<string | null>(null);
  const [commitId, setCommitId] = useState<string | null>(null);
  const [skipInvalid, setSkipInvalid] = useState(true);
  const [templateError, setTemplateError] = useState<unknown>(null);

  const dryJob = useJob(dryRunId);
  const dryReport = useReport(dryRunId, dryJob.data?.status === "SUCCEEDED");
  const commitJob = useJob(commitId);
  const commitReport = useReport(commitId, commitJob.data?.status === "SUCCEEDED");

  const reset = () => {
    setDryRunId(null);
    setCommitId(null);
  };

  const start = useMutation({
    mutationFn: async () => {
      const fileId = await uploadFile(file!, "IMPORT");
      const options: Record<string, unknown> = { branchId };
      if (NEEDS_YEAR.has(entity) && year) options.academicYearId = year.id;
      return unwrap(await api.POST("/api/v1/imports", { body: { entity, fileId, dryRun: true, options } })) as Schemas["Job"];
    },
    onMutate: reset,
    onSuccess: (job) => setDryRunId(job.id!),
  });

  const commit = useMutation({
    mutationFn: async () =>
      unwrap(await api.POST("/api/v1/imports/{id}/commit", { params: { path: { id: dryRunId! } }, body: { skipInvalidRows: skipInvalid } })) as Schemas["Job"],
    onSuccess: (job) => {
      setCommitId(job.id!);
      void qc.invalidateQueries({ queryKey: ["students"] });
    },
  });

  const downloadTemplate = async () => {
    setTemplateError(null);
    try {
      const { blob, fileName } = await fetchBlob(`/api/v1/imports/templates/${entity}?locale=${i18n.language}`);
      saveBlob(blob, fileName ?? `${entity.toLowerCase()}-template.xlsx`);
    } catch (e) {
      setTemplateError(e);
    }
  };

  const report = dryReport.data;
  const invalidRows = report?.rows?.filter((r) => r.status === "INVALID") ?? [];
  const yearMissing = NEEDS_YEAR.has(entity) && !year;

  return (
    <>
      <div className="page-head">
        <h1>{t("imports.title")}</h1>
        <BranchPicker branches={branches} value={branchId} onChange={setBranchId} />
      </div>

      <section className="card">
        <h2>{t("imports.step1")}</h2>
        <div className="row end">
          <label className="field">
            <span>{t("imports.entity")}</span>
            <select
              value={entity}
              onChange={(e) => {
                setEntity(e.target.value as Entity);
                reset();
              }}
            >
              {IMPORTABLE.map((en) => <option key={en} value={en}>{t(`imports.entities.${en}`)}</option>)}
            </select>
          </label>
          <button className="secondary" type="button" onClick={() => void downloadTemplate()}>{t("imports.template")}</button>
        </div>
        <p className="hint">{t("imports.templateHint")}</p>
        <ErrorText error={templateError} />
      </section>

      <section className="card">
        <h2>{t("imports.step2")}</h2>
        {yearMissing && <p className="error" role="alert">{t("imports.noYear")}</p>}
        <form
          className="row end"
          onSubmit={(e) => {
            e.preventDefault();
            if (file) start.mutate();
          }}
        >
          <label className="field grow">
            <span>{t("imports.file")}</span>
            <input
              type="file"
              accept=".xlsx,.csv,application/vnd.openxmlformats-officedocument.spreadsheetml.sheet,text/csv"
              onChange={(e) => {
                setFile(e.target.files?.[0] ?? null);
                reset();
              }}
            />
          </label>
          <button className="primary narrow" disabled={!file || yearMissing || start.isPending || (!!dryRunId && !isFinished(dryJob.data))}>
            {t("imports.validate")}
          </button>
        </form>
        <ErrorText error={start.error} />
        {dryRunId && !isFinished(dryJob.data) && <Progress value={dryJob.data?.progress ?? 0} label={t("imports.validating")} />}
        {dryJob.data?.status === "FAILED" && <p className="error" role="alert">{t("imports.failed")}</p>}
      </section>

      {report && (
        <section className="card">
          <h2>{t("imports.step3")}</h2>
          <div className="stats">
            <div><strong>{report.total}</strong><span>{t("imports.total")}</span></div>
            <div className="ok"><strong>{report.valid}</strong><span>{t("imports.valid")}</span></div>
            <div className={invalidRows.length ? "bad" : undefined}><strong>{report.invalid}</strong><span>{t("imports.invalid")}</span></div>
          </div>
          {invalidRows.length > 0 && (
            <table className="table" aria-label={t("imports.errors")}>
              <thead><tr><th>{t("imports.row")}</th><th>{t("imports.column")}</th><th>{t("imports.problem")}</th></tr></thead>
              <tbody>
                {invalidRows.flatMap((r) =>
                  (r.errors ?? []).map((e, i) => (
                    <tr key={`${r.row}-${i}`}>
                      <td>{r.row}</td>
                      <td dir="ltr" className="mono">{e.column}</td>
                      <td>{t(`importErrors.${e.code}`, { defaultValue: e.message })}</td>
                    </tr>
                  )),
                )}
              </tbody>
            </table>
          )}
          {!commitId && (report.valid ?? 0) > 0 && (
            <div className="row end">
              {invalidRows.length > 0 && (
                <label className="check">
                  <input type="checkbox" checked={skipInvalid} onChange={(e) => setSkipInvalid(e.target.checked)} />
                  {t("imports.skipInvalid")}
                </label>
              )}
              <button className="primary narrow" disabled={commit.isPending || (invalidRows.length > 0 && !skipInvalid)} onClick={() => commit.mutate()}>
                {t("imports.commit", { count: report.valid })}
              </button>
            </div>
          )}
          <ErrorText error={commit.error} />
          {commitId && !isFinished(commitJob.data) && <Progress value={commitJob.data?.progress ?? 0} label={t("imports.committing")} />}
          {commitJob.data?.status === "FAILED" && <p className="error" role="alert">{t("imports.failed")}</p>}
          {commitReport.data && <p className="success" role="status">{t("imports.done", { count: commitReport.data.committed ?? 0 })}</p>}
        </section>
      )}
    </>
  );
}

function Progress({ value, label }: { value: number; label: string }) {
  return (
    <div className="progress" role="progressbar" aria-label={label} aria-valuenow={value} aria-valuemin={0} aria-valuemax={100}>
      <div style={{ inlineSize: `${Math.max(4, value)}%` }} />
      <span>{label} {value}%</span>
    </div>
  );
}
