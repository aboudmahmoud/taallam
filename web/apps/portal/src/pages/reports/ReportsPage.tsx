import { useEffect, useState } from "react";
import { useTranslation } from "react-i18next";
import { keepPreviousData, useMutation, useQuery, useQueryClient } from "@tanstack/react-query";
import { api, unwrap } from "../../api/client";
import { isFinished, useJob, type Job } from "../../api/jobs";
import { useAuth } from "../../auth/AuthProvider";
import { localized } from "../../i18n";
import { downloadJobResult, etag } from "../../lib/exams";
import {
  cellText, columnKeys, isComplete, newDraft, opsFor, periodOf, REPORT_ROLES, toDefinition, toDraft,
  type Aggregation, type Definition, type Draft, type Field, type Op, type Source, type Table,
} from "../../lib/reports";
import { ErrorText, NameFields, QueryState } from "../../components/ui";

/** M35: saved reports and the builder, and exporting any list the person may read. */
export function ReportsPage() {
  const { t } = useTranslation();
  const { can } = useAuth();
  const tabs = [...(can("common:report:view") ? (["reports"] as const) : []), ...(can("common:export:run") ? (["export"] as const) : [])];
  const [tab, setTab] = useState<"reports" | "export">(tabs[0] ?? "reports");
  return (
    <>
      <div className="page-head"><h1>{t("reports.title")}</h1></div>
      {tabs.length > 1 && (
        <div className="tabs" role="tablist">
          {tabs.map((k) => <button key={k} role="tab" aria-selected={tab === k} className={tab === k ? "tab active" : "tab"} onClick={() => setTab(k)}>{t(`reports.tabs.${k}`)}</button>)}
        </div>
      )}
      {tab === "reports" ? <Reports /> : <Export />}
    </>
  );
}

function Reports() {
  const { t, i18n } = useTranslation();
  const { can } = useAuth();
  const [open, setOpen] = useState<{ id: string } | { draft: Draft } | null>(null);
  const sources = useQuery({ queryKey: ["report-sources"], queryFn: async () => unwrap(await api.GET("/api/v1/reports/sources")) as Source[] });
  const list = useQuery({ queryKey: ["reports"], queryFn: async () => unwrap(await api.GET("/api/v1/reports")) as Definition[] });
  const bySource = new Map((sources.data ?? []).map((s) => [s.key!, s]));

  if (open && "draft" in open && sources.data) return <Builder start={open.draft} sources={sources.data} onSaved={(id) => setOpen({ id })} onCancel={() => setOpen(open.draft.id ? { id: open.draft.id } : null)} />;
  if (open && "id" in open) return <ReportView id={open.id} sources={bySource} onBack={() => setOpen(null)} onEdit={(draft) => setOpen({ draft })} />;
  return (
    <section className="card">
      <div className="page-head">
        <h2>{t("reports.saved")}</h2>
        {can("common:report:create") && <button disabled={!sources.data?.length} onClick={() => setOpen({ draft: newDraft(sources.data![0]) })}>{t("reports.new")}</button>}
      </div>
      <QueryState query={list}>
        {(list.data ?? []).length === 0 ? <p className="muted">{t("reports.empty")}</p> : (
          <ul className="item-list" aria-label={t("reports.saved")}>
            {(list.data ?? []).map((r) => (
              <li key={r.id}>
                <button className="link" onClick={() => setOpen({ id: r.id! })}>{localized(r.name, i18n.language)}</button>
                <span className="muted small"> · {localized(bySource.get(r.source)?.label, i18n.language)}{r.mine ? "" : ` · ${t("reports.by", { name: r.ownerName ?? "" })}`}</span>
                {r.mine && (r.sharedWithRoles ?? []).length > 0 && <span className="badge">{t("reports.shared")}</span>}
              </li>
            ))}
          </ul>
        )}
      </QueryState>
    </section>
  );
}

function Period({ from, to, days, onChange }: { from: string; to: string; days?: number | null; onChange: (p: { from: string; to: string }) => void }) {
  const { t } = useTranslation();
  return (
    <>
      <label className="field"><span>{t("common.from")}</span><input type="date" value={from} max={to || undefined} onChange={(e) => onChange({ from: e.target.value, to })} /></label>
      <label className="field">
        <span>{t("common.to")}</span><input type="date" value={to} min={from || undefined} onChange={(e) => onChange({ from, to: e.target.value })} />
        {!from && !to && days != null && <small>{t("reports.defaultDays", { days })}</small>}
      </label>
    </>
  );
}

/** A finished file is saved by itself; until then the progress shows. */
function FileJob({ jobId }: { jobId: string }) {
  const { t } = useTranslation();
  const job = useJob(jobId);
  const done = job.data?.status === "SUCCEEDED" ? job.data.resultFileId : null;
  const save = useMutation({ mutationFn: downloadJobResult });
  const { mutate } = save;
  useEffect(() => { if (done) mutate(done); }, [done, mutate]);
  if (job.data?.status === "FAILED") {
    const code = (job.data as { error?: { code?: string } | null }).error?.code;
    return <p className="error" role="alert">{t(`errors.${code}`, { defaultValue: t("reports.fileFailed") })}</p>;
  }
  return (
    <p role="status" className={done ? "success" : "muted"}>
      {done ? t("reports.fileReady") : t("reports.preparing", { progress: job.data?.progress ?? 0 })} {done && <button className="link" onClick={() => mutate(done)}>{t("reports.downloadAgain")}</button>}
      {!isFinished(job.data) && job.error ? <ErrorText error={job.error} /> : null}
      <ErrorText error={save.error} />
    </p>
  );
}

function ReportTable({ report }: { report: Table }) {
  const { t, i18n } = useTranslation();
  const columns = report.columns ?? [];
  const rows = report.rows ?? [];
  const cell = (row: Record<string, unknown> | undefined, c: (typeof columns)[number]) => <bdi>{cellText(row?.[c.key!], c.type, report.currency, i18n.language)}</bdi>;
  return (
    <>
      <p className="muted small">
        {t("reports.rows", { count: report.totalRows ?? rows.length })}
        {report.from && <> · <bdi>{report.from}</bdi> — <bdi>{report.to}</bdi></>}
        {report.truncated && <> · {t("reports.truncated", { n: rows.length })}</>}
      </p>
      <div className="scroll-x">
        <table className="table">
          <thead><tr>{columns.map((c) => <th key={c.key}>{localized(c.label, i18n.language)}</th>)}</tr></thead>
          <tbody>
            {rows.map((row, i) => <tr key={i}>{columns.map((c) => <td key={c.key}>{cell(row, c)}</td>)}</tr>)}
            {rows.length === 0 && <tr><td colSpan={columns.length} className="muted">{t("reports.noRows")}</td></tr>}
          </tbody>
          {rows.length > 1 && Object.keys(report.totals ?? {}).length > 0 && (
            <tfoot><tr>{columns.map((c, i) => <th key={c.key}>{report.totals?.[c.key!] !== undefined ? cell(report.totals, c) : i === 0 ? t("reports.total") : ""}</th>)}</tr></tfoot>
          )}
        </table>
      </div>
    </>
  );
}

function ReportView({ id, sources, onBack, onEdit }: { id: string; sources: Map<string, Source>; onBack: () => void; onEdit: (d: Draft) => void }) {
  const { t, i18n } = useTranslation();
  const { can } = useAuth();
  const qc = useQueryClient();
  const report = useQuery({ queryKey: ["report", id], queryFn: async () => unwrap(await api.GET("/api/v1/reports/{id}", { params: { path: { id } } })) as Definition });
  const source = report.data && sources.get(report.data.source);
  const [period, setPeriod] = useState<{ from: string; to: string } | null>(null);
  const shown = period ?? (report.data ? periodOf(report.data, source) : { from: "", to: "" });
  const overrides = period && source?.dateField
    ? { [source.dateField]: period.from && period.to ? { op: "BETWEEN", value: [period.from, period.to] } : period.from ? { op: "GTE", value: period.from } : period.to ? { op: "LTE", value: period.to } : null }
    : {};
  const run = useQuery({
    queryKey: ["report-run", id, report.data?.version, overrides, i18n.language],
    enabled: !!report.data,
    placeholderData: keepPreviousData,
    queryFn: async () => unwrap(await api.POST("/api/v1/reports/{id}/run", { params: { path: { id } }, body: overrides })) as Table,
  });
  const file = useMutation({
    mutationFn: async (format: "XLSX" | "PDF") => unwrap(await api.POST("/api/v1/reports/{id}/run", { params: { path: { id }, query: { format } }, body: overrides })) as unknown as Job,
  });
  const remove = useMutation({
    mutationFn: async () => { const r = await api.DELETE("/api/v1/reports/{id}", { params: { path: { id } } }); if (!r.response.ok) unwrap(r); },
    onSuccess: () => { void qc.invalidateQueries({ queryKey: ["reports"] }); onBack(); },
  });
  const [confirming, setConfirming] = useState(false);
  const data = report.data;
  return (
    <section className="card">
      <button className="link" onClick={onBack}>{t("reports.back")}</button>
      <QueryState query={report}>
        {data && (
          <>
            <div className="page-head">
              <h2>{localized(data.name, i18n.language)}</h2>
              <div className="actions">
                <button disabled={file.isPending} onClick={() => file.mutate("XLSX")}>{t("reports.xlsx")}</button>
                <button className="secondary" disabled={file.isPending} onClick={() => file.mutate("PDF")}>{t("reports.pdf")}</button>
                {data.mine && can("common:report:create") && source && <button className="secondary" onClick={() => onEdit(toDraft(data, source))}>{t("common.edit")}</button>}
                {can("common:report:create") && source && (
                  <button className="secondary" onClick={() => onEdit({ ...toDraft(data, source), id: undefined, version: undefined, sharedWithRoles: [], name: { ar: t("reports.copyOf", { name: data.name.ar }) } })}>{t("reports.copy")}</button>
                )}
                {data.mine && can("common:report:create") && (confirming
                  ? <><button className="danger" onClick={() => remove.mutate()}>{t("reports.confirmDelete")}</button><button className="secondary" onClick={() => setConfirming(false)}>{t("common.cancel")}</button></>
                  : <button className="secondary" onClick={() => setConfirming(true)}>{t("common.delete")}</button>)}
              </div>
            </div>
            <ErrorText error={file.error ?? remove.error} />
            {file.data && <FileJob key={file.data.id} jobId={file.data.id!} />}
            {source?.dateField && <div className="row"><Period {...shown} days={source.defaultDays} onChange={setPeriod} /></div>}
            <QueryState query={run}>{run.data && <ReportTable report={run.data} />}</QueryState>
          </>
        )}
      </QueryState>
    </section>
  );
}

/** Edits a report beside its result, which follows every change. */
function Builder({ start, sources, onSaved, onCancel }: { start: Draft; sources: Source[]; onSaved: (id: string) => void; onCancel: () => void }) {
  const { t, i18n } = useTranslation();
  const lng = i18n.language;
  const qc = useQueryClient();
  const [d, setD] = useState(start);
  const source = sources.find((s) => s.key === d.source) ?? sources[0];
  const fields = source.fields ?? [];
  const field = (key: string) => fields.find((f) => f.key === key);
  const name = (key: string) => localized(field(key)?.label, lng);
  const set = (patch: Partial<Draft>) => setD((old) => ({ ...old, ...patch }));
  const definition = toDefinition(d, source);

  // The sort is dropped when its column leaves the report.
  const columns = columnKeys(d);
  const sort = d.sort && columns.some((c) => c.key === d.sort!.field) ? d.sort : null;
  const body = { ...definition, sort: sort ? [sort] : [] };
  const wanted = JSON.stringify({ ...body, name: undefined, sharedWithRoles: undefined });
  const [settled, setSettled] = useState(wanted);
  useEffect(() => {
    const id = setTimeout(() => setSettled(wanted), 400);
    return () => clearTimeout(id);
  }, [wanted]);
  const preview = useQuery({
    queryKey: ["report-preview", settled, lng],
    enabled: isComplete(d),
    placeholderData: keepPreviousData,
    queryFn: async () => unwrap(await api.POST("/api/v1/reports/preview", { body: { ...(JSON.parse(settled) as Definition), name: { ar: "-" } } })) as Table,
  });
  const save = useMutation({
    mutationFn: async () =>
      unwrap(d.id
        ? await api.PUT("/api/v1/reports/{id}", { params: { path: { id: d.id }, header: etag(d.version) }, body })
        : await api.POST("/api/v1/reports", { body })) as Definition,
    onSuccess: (saved) => {
      void qc.invalidateQueries({ queryKey: ["reports"] });
      void qc.invalidateQueries({ queryKey: ["report", saved.id] });
      onSaved(saved.id!);
    },
  });
  const toggle = (list: string[], key: string) => (list.includes(key) ? list.filter((x) => x !== key) : [...list, key]);
  const measurable = fields.filter((f) => f.aggregations?.length && !f.key!.endsWith(".month"));

  return (
    <form onSubmit={(e) => { e.preventDefault(); save.mutate(); }}>
      <section className="card">
        <div className="page-head">
          <h2>{d.id ? t("reports.edit") : t("reports.new")}</h2>
          <div className="actions">
            <button type="submit" disabled={save.isPending || !isComplete(d) || !d.name.ar.trim()}>{t("common.save")}</button>
            <button type="button" className="secondary" onClick={onCancel}>{t("common.cancel")}</button>
          </div>
        </div>
        <ErrorText error={save.error} />
        <NameFields value={d.name} onChange={(n) => set({ name: n })} />
        <div className="row">
          <label className="field">
            <span>{t("reports.source")}</span>
            <select value={d.source} onChange={(e) => { const s = sources.find((x) => x.key === e.target.value)!; setD({ ...newDraft(s), id: d.id, version: d.version, name: d.name, sharedWithRoles: d.sharedWithRoles, mode: d.mode }); }}>
              {sources.map((s) => <option key={s.key} value={s.key}>{localized(s.label, lng)}</option>)}
            </select>
          </label>
          {source.dateField && <Period from={d.from} to={d.to} days={source.defaultDays} onChange={set} />}
        </div>
        <div className="tabs" role="tablist" aria-label={t("reports.shape")}>
          {(["list", "summary"] as const).map((m) => <button key={m} type="button" role="tab" aria-selected={d.mode === m} className={d.mode === m ? "tab active" : "tab"} onClick={() => set({ mode: m })}>{t(`reports.mode.${m}`)}</button>)}
        </div>
        {d.mode === "list" ? <FieldChoice legend={t("reports.columns")} fields={fields} chosen={d.fields} onToggle={(k) => set({ fields: toggle(d.fields, k) })} /> : (
          <>
            <FieldChoice legend={t("reports.groupBy")} fields={fields.filter((f) => f.groupable)} chosen={d.groups} max={5} onToggle={(k) => set({ groups: toggle(d.groups, k) })} />
            <fieldset>
              <legend>{t("reports.measures")}</legend>
              {d.measures.map((m, i) => {
                const change = (patch: Partial<typeof m>) => set({ measures: d.measures.map((x, j) => (j === i ? { ...x, ...patch } : x)) });
                return (
                  <div className="row compact" key={i}>
                    <label className="field">
                      <span>{t("reports.field")}</span>
                      <select value={m.field} onChange={(e) => change({ field: e.target.value, aggregation: preferred(field(e.target.value)) })}>
                        {measurable.map((f) => <option key={f.key} value={f.key}>{localized(f.label, lng)}</option>)}
                      </select>
                    </label>
                    <label className="field">
                      <span>{t("reports.calculation")}</span>
                      <select value={m.aggregation} onChange={(e) => change({ aggregation: e.target.value as Aggregation })}>
                        {(field(m.field)?.aggregations ?? []).map((a) => <option key={a} value={a}>{t(`reports.aggregation.${a}`)}</option>)}
                      </select>
                    </label>
                    <button type="button" className="link" onClick={() => set({ measures: d.measures.filter((_, j) => j !== i) })}>{t("common.remove")}</button>
                  </div>
                );
              })}
              <button
                type="button" className="secondary small"
                onClick={() => {
                  // The next number not measured yet, else a count of the first field.
                  const f = measurable.find((x) => x.aggregations!.includes("SUM") && !d.measures.some((m) => m.field === x.key)) ?? measurable[0];
                  set({ measures: [...d.measures, { field: f.key!, aggregation: preferred(f) }] });
                }}
              >{t("reports.addMeasure")}</button>
            </fieldset>
          </>
        )}
        <fieldset>
          <legend>{t("reports.filters")}</legend>
          {d.filters.map((f, i) => (
            <FilterRow key={i} value={f} fields={fields.filter((x) => x.filterable && x.key !== source.dateField)} onChange={(v) => set({ filters: d.filters.map((x, j) => (j === i ? v : x)) })} onRemove={() => set({ filters: d.filters.filter((_, j) => j !== i) })} />
          ))}
          <button type="button" className="secondary small" onClick={() => { const f = fields.find((x) => x.filterable && x.key !== source.dateField)!; set({ filters: [...d.filters, { field: f.key!, op: opsFor(f.type)[0], value: "" }] }); }}>{t("reports.addFilter")}</button>
        </fieldset>
        <div className="row">
          <label className="field">
            <span>{t("reports.sortBy")}</span>
            <select value={sort?.field ?? ""} onChange={(e) => set({ sort: e.target.value ? { field: e.target.value, dir: sort?.dir ?? "ASC" } : null })}>
              <option value="">{t("reports.sortDefault")}</option>
              {columns.map((c) => <option key={c.key} value={c.key}>{c.aggregation ? `${t(`reports.aggregation.${c.aggregation}`)}: ${name(c.field)}` : name(c.field)}</option>)}
            </select>
          </label>
          {sort && (
            <label className="field">
              <span>{t("reports.direction")}</span>
              <select value={sort.dir} onChange={(e) => set({ sort: { ...sort, dir: e.target.value as "ASC" | "DESC" } })}>
                <option value="ASC">{t("reports.ascending")}</option><option value="DESC">{t("reports.descending")}</option>
              </select>
            </label>
          )}
        </div>
        <fieldset>
          <legend>{t("reports.shareWith")}</legend>
          <div className="chips">
            {REPORT_ROLES.map((r) => <label key={r} className="check"><input type="checkbox" checked={d.sharedWithRoles.includes(r)} onChange={() => set({ sharedWithRoles: toggle(d.sharedWithRoles, r) })} />{t(`roles.${r}`)}</label>)}
          </div>
          <small className="muted">{t("reports.shareHint")}</small>
        </fieldset>
      </section>
      <section className="card" aria-label={t("reports.preview")}>
        <h2>{t("reports.preview")}</h2>
        {!isComplete(d) ? <p className="muted">{t(d.mode === "list" ? "reports.pickColumns" : "reports.pickMeasure")}</p> : <QueryState query={preview}>{preview.data && <ReportTable report={preview.data} />}</QueryState>}
      </section>
    </form>
  );
}

const preferred = (f: Field | undefined): Aggregation => (f?.aggregations?.includes("SUM") ? "SUM" : f?.aggregations?.includes("AVG") ? "AVG" : "COUNT");

function FieldChoice({ legend, fields, chosen, max = 40, onToggle }: { legend: string; fields: Field[]; chosen: string[]; max?: number; onToggle: (key: string) => void }) {
  const { i18n } = useTranslation();
  return (
    <fieldset>
      <legend>{legend}</legend>
      <div className="chips">
        {fields.map((f) => {
          const on = chosen.includes(f.key!);
          return <label key={f.key} className="check"><input type="checkbox" checked={on} disabled={!on && chosen.length >= max} onChange={() => onToggle(f.key!)} />{localized(f.label, i18n.language)}</label>;
        })}
      </div>
    </fieldset>
  );
}

function FilterRow({ value, fields, onChange, onRemove }: { value: Draft["filters"][number]; fields: Field[]; onChange: (v: Draft["filters"][number]) => void; onRemove: () => void }) {
  const { t, i18n } = useTranslation();
  const f = fields.find((x) => x.key === value.field);
  const ops = opsFor(f?.type);
  return (
    <div className="row compact">
      <label className="field">
        <span>{t("reports.field")}</span>
        <select value={value.field} onChange={(e) => { const next = fields.find((x) => x.key === e.target.value); onChange({ field: e.target.value, op: opsFor(next?.type)[0], value: "" }); }}>
          {fields.map((x) => <option key={x.key} value={x.key}>{localized(x.label, i18n.language)}</option>)}
        </select>
      </label>
      <label className="field">
        <span>{t("reports.condition")}</span>
        <select value={value.op} onChange={(e) => onChange({ ...value, op: e.target.value as Op })}>
          {(ops.includes(value.op) ? ops : [value.op, ...ops]).map((o) => <option key={o} value={o}>{t(`reports.op.${o}`)}</option>)}
        </select>
      </label>
      <label className="field">
        <span>{t("reports.value")}</span>
        {f?.options?.length ? (
          <select value={value.value} onChange={(e) => onChange({ ...value, value: e.target.value })}>
            <option value="">—</option>
            {f.options.map((o) => <option key={o.value} value={o.value}>{localized(o.label, i18n.language)}</option>)}
          </select>
        ) : <input type={f?.type === "DATE" ? "date" : f?.type === "STRING" ? "text" : "number"} step="any" value={value.value} onChange={(e) => onChange({ ...value, value: e.target.value })} />}
      </label>
      <button type="button" className="link" onClick={onRemove}>{t("common.remove")}</button>
    </div>
  );
}

/** Takes a whole list out as a file: the person's own scope, in the columns they choose. */
function Export() {
  const { t, i18n } = useTranslation();
  const sources = useQuery({ queryKey: ["export-sources"], queryFn: async () => unwrap(await api.GET("/api/v1/exports/sources")) as Source[] });
  const [key, setKey] = useState("");
  const source = sources.data?.find((s) => s.key === key) ?? sources.data?.[0];
  const [dropped, setDropped] = useState<string[]>([]);
  const [period, setPeriod] = useState({ from: "", to: "" });
  const [format, setFormat] = useState<"XLSX" | "CSV" | "PDF">("XLSX");
  const fields = (source?.fields ?? []).filter((f) => !f.key!.endsWith(".month"));
  const columns = fields.map((f) => f.key!).filter((k) => !dropped.includes(k));
  const start = useMutation({
    mutationFn: async () => {
      const { from, to } = period;
      const filter = source!.dateField && (from || to) ? { [source!.dateField]: from && to ? { op: "BETWEEN", value: [from, to] } : from ? { op: "GTE", value: from } : { op: "LTE", value: to } } : {};
      return unwrap(await api.POST("/api/v1/exports", { body: { entity: source!.key!, format, columns, filter } })) as Job;
    },
  });
  return (
    <section className="card">
      <QueryState query={sources}>
        {!source ? <p className="muted">{t("reports.noSources")}</p> : (
          <form onSubmit={(e) => { e.preventDefault(); start.mutate(); }}>
            <div className="row">
              <label className="field">
                <span>{t("reports.exportWhat")}</span>
                <select value={source.key} onChange={(e) => { setKey(e.target.value); setDropped([]); }}>
                  {sources.data!.map((s) => <option key={s.key} value={s.key}>{localized(s.label, i18n.language)}</option>)}
                </select>
              </label>
              <label className="field">
                <span>{t("reports.format")}</span>
                <select value={format} onChange={(e) => setFormat(e.target.value as typeof format)}>
                  <option value="XLSX">Excel (XLSX)</option><option value="CSV">CSV</option><option value="PDF">PDF</option>
                </select>
              </label>
              {source.dateField && <Period {...period} days={source.defaultDays} onChange={setPeriod} />}
            </div>
            <FieldChoice legend={t("reports.columns")} fields={fields} chosen={columns} onToggle={(k) => setDropped(dropped.includes(k) ? dropped.filter((x) => x !== k) : [...dropped, k])} />
            <button disabled={start.isPending || columns.length === 0}>{t("reports.export")}</button>
            <p className="muted small">{t("reports.exportNote")}</p>
            <ErrorText error={start.error} />
            {start.data && <FileJob key={start.data.id} jobId={start.data.id!} />}
          </form>
        )}
      </QueryState>
    </section>
  );
}
