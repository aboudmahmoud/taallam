import { useState } from "react";
import { useTranslation } from "react-i18next";
import { useMutation, useQuery, useQueryClient } from "@tanstack/react-query";
import { api, unwrap, type Schemas } from "../../api/client";
import { useJob } from "../../api/jobs";
import { useAuth } from "../../auth/AuthProvider";
import { localized } from "../../i18n";
import { leaves, pickYear, useClasses, useTree, useYears } from "../../lib/academic";
import { ErrorText, NameFields, QueryState, useBranch, useDateFormat } from "../../components/ui";
import { formatMoney, parseMoney } from "../../lib/money";

type FeeItem = Schemas["FeeItem"];
type FeeKind = FeeItem["kind"];
type Structure = Schemas["FeeStructure"];

const KINDS: FeeKind[] = ["TUITION", "REGISTRATION", "BOOKS", "UNIFORM", "BUS", "ACTIVITY", "EVENT", "OTHER"];

/** Fee items, fee structures with installment plans, and assignment to classes (R19.1–R19.2). */
export function FeesTab() {
  const { can } = useAuth();
  const items = useQuery({ queryKey: ["fee-items"], queryFn: async () => unwrap(await api.GET("/api/v1/fee-items")) as FeeItem[] });
  return (
    <>
      <FeeItems items={items} canCreate={can("finance:fee:create")} />
      <Structures items={items.data ?? []} />
    </>
  );
}

function FeeItems({ items, canCreate }: { items: ReturnType<typeof useQuery<FeeItem[]>>; canCreate: boolean }) {
  const { t, i18n } = useTranslation();
  const qc = useQueryClient();
  const [code, setCode] = useState("");
  const [name, setName] = useState<{ ar: string; en?: string }>({ ar: "" });
  const [kind, setKind] = useState<FeeKind>("TUITION");
  const [optional, setOptional] = useState(false);
  const create = useMutation({
    mutationFn: async () => unwrap(await api.POST("/api/v1/fee-items", { body: { code: code.trim(), name, kind, optional } })),
    onSuccess: () => { setCode(""); setName({ ar: "" }); void qc.invalidateQueries({ queryKey: ["fee-items"] }); },
  });
  return (
    <section className="card">
      <h2>{t("finance.fees.items")}</h2>
      <QueryState query={items}>
        <table className="table">
          <thead><tr><th>{t("finance.fees.code")}</th><th>{t("common.name")}</th><th>{t("finance.fees.kind")}</th><th>{t("finance.fees.optional")}</th></tr></thead>
          <tbody>
            {items.data?.map((i) => (
              <tr key={i.id}><td>{i.code}</td><td>{localized(i.name, i18n.language)}</td><td>{t(`finance.feeKind.${i.kind}`)}</td><td>{i.optional ? "✓" : ""}</td></tr>
            ))}
          </tbody>
        </table>
      </QueryState>
      {canCreate && (
        <form onSubmit={(e) => { e.preventDefault(); create.mutate(); }}>
          <div className="row end">
            <label className="field"><span>{t("finance.fees.code")}</span><input required maxLength={32} value={code} onChange={(e) => setCode(e.target.value)} /></label>
            <label className="field">
              <span>{t("finance.fees.kind")}</span>
              <select value={kind} onChange={(e) => setKind(e.target.value as FeeKind)}>{KINDS.map((k) => <option key={k} value={k}>{t(`finance.feeKind.${k}`)}</option>)}</select>
            </label>
            <label className="field inline"><input type="checkbox" checked={optional} onChange={(e) => setOptional(e.target.checked)} /><span>{t("finance.fees.optional")}</span></label>
          </div>
          <NameFields value={name} onChange={setName} />
          <button type="submit" disabled={create.isPending}>{t("common.add")}</button>
          <ErrorText error={create.error} />
        </form>
      )}
    </section>
  );
}

function Structures({ items }: { items: FeeItem[] }) {
  const { t, i18n } = useTranslation();
  const { can } = useAuth();
  const { branchId } = useBranch();
  const year = pickYear(useYears(branchId).data);
  const structures = useQuery({
    queryKey: ["fee-structures", year?.id],
    enabled: !!year?.id,
    queryFn: async () => unwrap(await api.GET("/api/v1/fee-structures", { params: { query: { academicYearId: year!.id! } } })) as Structure[],
  });
  const [assigning, setAssigning] = useState<Structure | null>(null);
  return (
    <section className="card">
      <h2>{t("finance.fees.structures")}</h2>
      <QueryState query={structures}>
        <table className="table">
          <thead><tr><th>{t("common.name")}</th><th>{t("finance.fees.total")}</th><th>{t("finance.fees.plans")}</th><th /></tr></thead>
          <tbody>
            {structures.data?.map((s) => (
              <tr key={s.id}>
                <td>{localized(s.name, i18n.language)}</td>
                <td>{formatMoney(s.total, i18n.language)}</td>
                <td>{s.installmentPlans.map((p) => `${localized(p.name, i18n.language)} (${p.installments.length})`).join("، ")}</td>
                <td>{can("finance:fee:assign") && s.status === "ACTIVE" && <button className="secondary" onClick={() => setAssigning(s)}>{t("finance.fees.assign")}</button>}</td>
              </tr>
            ))}
          </tbody>
        </table>
      </QueryState>
      {assigning && year && <AssignForm structure={assigning} yearId={year.id!} onClose={() => setAssigning(null)} />}
      {can("finance:fee:create") && year && <NewStructure items={items} yearId={year.id!} branchId={branchId} />}
    </section>
  );
}

type Line = { feeItemId: string; amount: string };
type Part = { dueOn: string; sharePct: string };

function NewStructure({ items, yearId, branchId }: { items: FeeItem[]; yearId: string; branchId: string | null }) {
  const { t, i18n } = useTranslation();
  const qc = useQueryClient();
  const grades = leaves(useTree(branchId).data);
  const [gradeNodeId, setGrade] = useState("");
  const [name, setName] = useState<{ ar: string; en?: string }>({ ar: "" });
  const [lines, setLines] = useState<Line[]>([{ feeItemId: "", amount: "" }]);
  const [parts, setParts] = useState<Part[]>([{ dueOn: "", sharePct: "100" }]);
  const shareTotal = parts.reduce((s, p) => s + Math.round((Number(p.sharePct) || 0) * 10000), 0) / 10000;
  const total = lines.reduce((s, l) => s + (parseMoney(l.amount) ?? 0), 0);
  const valid = !!gradeNodeId && name.ar.trim() && lines.every((l) => l.feeItemId && parseMoney(l.amount) != null) && parts.every((p) => p.dueOn) && shareTotal === 100;
  const create = useMutation({
    mutationFn: async () =>
      unwrap(
        await api.POST("/api/v1/fee-structures", {
          body: {
            academicYearId: yearId, gradeNodeId, name, currency: "EGP",
            lines: lines.map((l) => ({ feeItemId: l.feeItemId, amount: { amountMinor: parseMoney(l.amount)!, currency: "EGP" } })),
            installmentPlans: [{ name: { ar: t("finance.fees.defaultPlan") }, isDefault: true, installments: parts.map((p) => ({ dueOn: p.dueOn, sharePct: Number(p.sharePct) })) }],
          },
        }),
      ),
    onSuccess: () => { setName({ ar: "" }); setLines([{ feeItemId: "", amount: "" }]); void qc.invalidateQueries({ queryKey: ["fee-structures"] }); },
  });
  return (
    <form className="card inset" onSubmit={(e) => { e.preventDefault(); create.mutate(); }}>
      <h3>{t("finance.fees.newStructure")}</h3>
      <label className="field">
        <span>{t("finance.fees.grade")}</span>
        <select required value={gradeNodeId} onChange={(e) => setGrade(e.target.value)}>
          <option value="" />
          {grades.map((g) => <option key={g.id} value={g.id}>{localized(g.name, i18n.language)}</option>)}
        </select>
      </label>
      <NameFields value={name} onChange={setName} />
      <h4>{t("finance.fees.lines")}</h4>
      {lines.map((l, i) => (
        <div className="row end" key={i}>
          <select aria-label={t("finance.fees.item")} value={l.feeItemId} onChange={(e) => setLines(lines.map((x, j) => (j === i ? { ...x, feeItemId: e.target.value } : x)))}>
            <option value="" />
            {items.map((it) => <option key={it.id} value={it.id}>{localized(it.name, i18n.language)}</option>)}
          </select>
          <input aria-label={t("finance.amount")} inputMode="decimal" value={l.amount} onChange={(e) => setLines(lines.map((x, j) => (j === i ? { ...x, amount: e.target.value } : x)))} />
          {lines.length > 1 && <button type="button" className="secondary" onClick={() => setLines(lines.filter((_, j) => j !== i))}>{t("common.remove")}</button>}
        </div>
      ))}
      <button type="button" className="secondary" onClick={() => setLines([...lines, { feeItemId: "", amount: "" }])}>{t("finance.fees.addLine")}</button>
      <p>{t("finance.fees.total")}: <strong>{formatMoney({ amountMinor: total, currency: "EGP" }, i18n.language)}</strong></p>
      <h4>{t("finance.fees.installments")}</h4>
      {parts.map((p, i) => (
        <div className="row end" key={i}>
          <input type="date" aria-label={t("finance.invoice.dueOn")} value={p.dueOn} onChange={(e) => setParts(parts.map((x, j) => (j === i ? { ...x, dueOn: e.target.value } : x)))} />
          <input aria-label={t("finance.fees.share")} inputMode="decimal" value={p.sharePct} onChange={(e) => setParts(parts.map((x, j) => (j === i ? { ...x, sharePct: e.target.value } : x)))} />
          <span>%</span>
          {parts.length > 1 && <button type="button" className="secondary" onClick={() => setParts(parts.filter((_, j) => j !== i))}>{t("common.remove")}</button>}
        </div>
      ))}
      <button type="button" className="secondary" onClick={() => setParts([...parts, { dueOn: "", sharePct: "" }])}>{t("finance.fees.addInstallment")}</button>
      <p className={shareTotal === 100 ? "muted" : "error"}>{t("finance.fees.shareTotal", { total: shareTotal })}</p>
      <button type="submit" disabled={!valid || create.isPending}>{t("common.save")}</button>
      <ErrorText error={create.error} />
    </form>
  );
}

function AssignForm({ structure, yearId, onClose }: { structure: Structure; yearId: string; onClose: () => void }) {
  const { t, i18n } = useTranslation();
  const date = useDateFormat();
  const classes = useClasses(yearId).data?.filter((c) => !structure.gradeNodeId || c.gradeNodeId === structure.gradeNodeId) ?? [];
  const [picked, setPicked] = useState<Record<string, boolean>>({});
  const [planId, setPlanId] = useState(structure.installmentPlans.find((p) => p.isDefault)?.id ?? structure.installmentPlans[0]?.id ?? "");
  const [jobId, setJobId] = useState<string | null>(null);
  const [key] = useState(() => crypto.randomUUID());
  const job = useJob(jobId);
  const start = useMutation({
    mutationFn: async () =>
      unwrap(
        await api.POST("/api/v1/fee-structures/{id}/assign", {
          params: { path: { id: structure.id! }, header: { "Idempotency-Key": key } },
          body: { installmentPlanId: planId, classIds: Object.keys(picked).filter((k) => picked[k]) },
        }),
      ),
    onSuccess: (j) => setJobId((j as { id?: string }).id ?? null),
  });
  const plan = structure.installmentPlans.find((p) => p.id === planId);
  const result = job.data?.result as { assigned?: number; skipped?: number; invoices?: number } | undefined;
  return (
    <div className="card inset">
      <h3>{t("finance.fees.assignTitle", { name: localized(structure.name, i18n.language) })}</h3>
      <label className="field">
        <span>{t("finance.fees.plan")}</span>
        <select value={planId} onChange={(e) => setPlanId(e.target.value)}>
          {structure.installmentPlans.map((p) => <option key={p.id} value={p.id}>{localized(p.name, i18n.language)}</option>)}
        </select>
      </label>
      {plan && <p className="muted">{plan.installments.map((x) => `${date(x.dueOn)} (${x.sharePct}%)`).join(" · ")}</p>}
      <fieldset>
        <legend>{t("finance.fees.classes")}</legend>
        {classes.map((c) => (
          <label key={c.id} className="field inline">
            <input type="checkbox" checked={!!picked[c.id!]} onChange={(e) => setPicked({ ...picked, [c.id!]: e.target.checked })} />
            <span>{localized(c.name, i18n.language)}</span>
          </label>
        ))}
      </fieldset>
      <div className="row">
        <button disabled={!Object.values(picked).some(Boolean) || start.isPending || !!jobId} onClick={() => start.mutate()}>{t("finance.fees.assign")}</button>
        <button className="secondary" onClick={onClose}>{t("common.close")}</button>
      </div>
      <ErrorText error={start.error} />
      {job.data && (
        <p role="status">
          {job.data.status === "SUCCEEDED"
            ? t("finance.fees.assignDone", { assigned: result?.assigned ?? 0, skipped: result?.skipped ?? 0, invoices: result?.invoices ?? 0 })
            : job.data.status === "FAILED" ? t("errors.unknown") : t("finance.fees.assignRunning", { progress: job.data.progress ?? 0 })}
        </p>
      )}
    </div>
  );
}
