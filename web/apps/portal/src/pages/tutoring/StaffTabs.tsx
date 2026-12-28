import { useEffect, useState } from "react";
import { useTranslation } from "react-i18next";
import { useMutation, useQuery, useQueryClient } from "@tanstack/react-query";
import { api, ApiError, unwrap, type Schemas } from "../../api/client";
import { isFinished, useJob, type Job } from "../../api/jobs";
import { useAuth } from "../../auth/AuthProvider";
import { BranchPicker, ErrorText, NameFields, QueryState, today, useBranch } from "../../components/ui";
import { localized } from "../../i18n";
import { leaves, useSubjects, useTree } from "../../lib/academic";
import { formatMoney, parseMoney, toDecimal } from "../../lib/money";
import { weekly, type Booking, type Offering, type Settlement } from "../../lib/tutoring";
import { OfferingCard, useOfferings, useSessionTime } from "./parts";

export function OfferingsTab() {
  const { t } = useTranslation();
  const { can } = useAuth();
  const qc = useQueryClient();
  const offerings = useOfferings();
  const [editing, setEditing] = useState<Offering | "new" | null>(null);
  const [scheduling, setScheduling] = useState<string | null>(null);
  const [asking, setAsking] = useState<string | null>(null);
  const cancel = useMutation({
    mutationFn: async (id: string) => unwrap(await api.POST("/api/v1/tutoring/sessions/{id}/cancel", { params: { path: { id } } })),
    onSuccess: () => {
      setAsking(null);
      void qc.invalidateQueries({ queryKey: ["tutoring"] });
    },
  });
  const manage = can("tutoring:offering:update");
  if (editing) return <OfferingForm initial={editing === "new" ? null : editing} onClose={() => setEditing(null)} />;
  return (
    <>
      {can("tutoring:offering:create") && <p><button onClick={() => setEditing("new")}>{t("tutoring.newOffering")}</button></p>}
      <ErrorText error={cancel.error} />
      <QueryState query={offerings}>
        {(offerings.data ?? []).length === 0 && <p className="muted">{t("tutoring.noOfferings")}</p>}
        {(offerings.data ?? []).map((o) => (
          <OfferingCard
            key={o.id}
            offering={o}
            action={!manage ? undefined : (s) =>
              asking === s.id ? (
                <>
                  <span>{t("tutoring.cancelSessionAsk")}</span>
                  <button className="danger" disabled={cancel.isPending} onClick={() => cancel.mutate(s.id!)}>{t("tutoring.cancelYes")}</button>
                  <button className="secondary" onClick={() => setAsking(null)}>{t("tutoring.cancelNo")}</button>
                </>
              ) : (
                <button className="link" onClick={() => setAsking(s.id!)}>{t("tutoring.cancelSession")}</button>
              )
            }
          >
            {o.status === "ARCHIVED" && <span className="badge">{t("tutoring.archived")}</span>}
            {manage && (
              <div className="row">
                <button className="secondary" onClick={() => setEditing(o)}>{t("common.edit")}</button>
                {o.status !== "ARCHIVED" && <button className="secondary" onClick={() => setScheduling(scheduling === o.id ? null : o.id!)}>{t("tutoring.addSessions")}</button>}
              </div>
            )}
            {scheduling === o.id && <ScheduleForm offeringId={o.id!} onDone={() => setScheduling(null)} />}
          </OfferingCard>
        ))}
      </QueryState>
    </>
  );
}

function OfferingForm({ initial, onClose }: { initial: Offering | null; onClose: () => void }) {
  const { t, i18n } = useTranslation();
  const { me } = useAuth();
  const qc = useQueryClient();
  const branch = useBranch();
  const branchId = initial?.branchId ?? branch.branchId;
  const subjects = useSubjects();
  const tree = useTree(branchId);
  const staff = useQuery({
    queryKey: ["staff", branchId, "tutoring"],
    enabled: !!branchId,
    queryFn: async () => (unwrap(await api.GET("/api/v1/staff", { params: { query: { branchId: branchId!, limit: 200 } } })) as { items?: Schemas["Staff"][] }).items ?? [],
  });
  const currency = initial?.price.currency ?? me?.tenant.currency ?? "EGP";
  const policy = initial?.cancellationPolicy;
  const [f, setF] = useState({
    title: { ar: initial?.title.ar ?? "", en: initial?.title.en ?? undefined } as { ar: string; en?: string },
    subjectId: initial?.subjectId ?? "",
    gradeNodeId: initial?.gradeNodeId ?? "",
    teacherId: initial?.teacherId ?? "",
    pricing: initial?.pricing ?? ("PER_SESSION" as Offering["pricing"]),
    price: initial ? toDecimal(initial.price.amountMinor, currency) : "",
    capacity: initial?.capacity ?? 10,
    share: initial?.teacherSharePct ?? 50,
    external: initial?.openToExternal ?? false,
    status: initial?.status ?? ("ACTIVE" as Offering["status"]),
    full: policy?.fullRefundHoursBefore ?? 24,
    partial: policy?.partialRefundHoursBefore ?? 6,
    pct: policy?.partialRefundPct ?? 50,
  });
  const price = parseMoney(f.price, currency);
  const save = useMutation({
    mutationFn: async () => {
      const body: Offering = {
        branchId: branchId!, subjectId: f.subjectId, gradeNodeId: f.gradeNodeId || undefined, teacherId: f.teacherId, title: f.title, description: initial?.description,
        pricing: f.pricing, price: { amountMinor: price!, currency }, capacity: f.capacity, teacherSharePct: f.share, openToExternal: f.external, status: f.status,
        cancellationPolicy: { fullRefundHoursBefore: f.full, partialRefundHoursBefore: f.partial, partialRefundPct: f.pct },
      };
      return initial
        ? unwrap(await api.PUT("/api/v1/tutoring/offerings/{id}", { params: { path: { id: initial.id! } }, body }))
        : unwrap(await api.POST("/api/v1/tutoring/offerings", { body }));
    },
    onSuccess: () => {
      void qc.invalidateQueries({ queryKey: ["tutoring"] });
      onClose();
    },
  });
  const num = (k: "capacity" | "share" | "full" | "partial" | "pct") => (e: { target: { value: string } }) => setF({ ...f, [k]: Number(e.target.value) });
  return (
    <section className="card">
      <h2>{t(initial ? "tutoring.editOffering" : "tutoring.newOffering")}</h2>
      <form onSubmit={(e) => { e.preventDefault(); save.mutate(); }}>
        {!initial && <BranchPicker branches={branch.branches} value={branch.branchId} onChange={branch.setBranchId} />}
        <NameFields value={f.title} onChange={(title) => setF({ ...f, title })} />
        <div className="row">
          <label className="field">
            <span>{t("tutoring.subject")}</span>
            <select required value={f.subjectId} onChange={(e) => setF({ ...f, subjectId: e.target.value })}>
              <option value="" />
              {(subjects.data ?? []).map((s) => <option key={s.id} value={s.id}>{localized(s.name, i18n.language)}</option>)}
            </select>
          </label>
          <label className="field">
            <span>{t("tutoring.grade")}</span>
            <select value={f.gradeNodeId} onChange={(e) => setF({ ...f, gradeNodeId: e.target.value })}>
              <option value="">{t("common.all")}</option>
              {leaves(tree.data).map((g) => <option key={g.id} value={g.id}>{localized(g.name, i18n.language)}</option>)}
            </select>
          </label>
          <label className="field">
            <span>{t("tutoring.teacher")}</span>
            <select required value={f.teacherId} onChange={(e) => setF({ ...f, teacherId: e.target.value })}>
              <option value="" />
              {(staff.data ?? []).map((s) => <option key={s.id} value={s.id}>{localized(s.fullName, i18n.language)}</option>)}
            </select>
          </label>
        </div>
        <div className="row">
          <label className="field">
            <span>{t("tutoring.pricing")}</span>
            <select value={f.pricing} onChange={(e) => setF({ ...f, pricing: e.target.value as Offering["pricing"] })}>
              {(["PER_SESSION", "MONTHLY"] as const).map((p) => <option key={p} value={p}>{t(`tutoring.pricings.${p}`)}</option>)}
            </select>
          </label>
          <label className="field"><span>{t("tutoring.price")} ({currency})</span><input required inputMode="decimal" dir="ltr" value={f.price} onChange={(e) => setF({ ...f, price: e.target.value })} /></label>
          <label className="field"><span>{t("tutoring.capacity")}</span><input required type="number" min={1} max={500} value={f.capacity} onChange={num("capacity")} /></label>
          <label className="field"><span>{t("tutoring.teacherShare")}</span><input required type="number" min={0} max={100} step="0.01" value={f.share} onChange={num("share")} /></label>
        </div>
        <div className="row">
          <label className="field"><span>{t("tutoring.fullHours")}</span><input required type="number" min={f.partial} value={f.full} onChange={num("full")} /></label>
          <label className="field"><span>{t("tutoring.partialHours")}</span><input required type="number" min={0} value={f.partial} onChange={num("partial")} /></label>
          <label className="field"><span>{t("tutoring.partialPct")}</span><input required type="number" min={0} max={100} value={f.pct} onChange={num("pct")} /></label>
        </div>
        <label><input type="checkbox" checked={f.external} onChange={(e) => setF({ ...f, external: e.target.checked })} /> {t("tutoring.external")}</label>
        {initial && <label><input type="checkbox" checked={f.status === "ARCHIVED"} onChange={(e) => setF({ ...f, status: e.target.checked ? "ARCHIVED" : "ACTIVE" })} /> {t("tutoring.archive")}</label>}
        <ErrorText error={save.error} />
        <div className="row">
          <button type="submit" disabled={save.isPending || price === null}>{t("common.save")}</button>
          <button type="button" className="secondary" onClick={onClose}>{t("common.cancel")}</button>
        </div>
      </form>
    </section>
  );
}

function ScheduleForm({ offeringId, onDone }: { offeringId: string; onDone: () => void }) {
  const { t } = useTranslation();
  const qc = useQueryClient();
  const [f, setF] = useState({ start: "", minutes: 90, weeks: 1, url: "" });
  const save = useMutation({
    mutationFn: async () =>
      unwrap(await api.POST("/api/v1/tutoring/offerings/{id}/sessions", { params: { path: { id: offeringId } }, body: weekly(f.start, f.minutes, f.weeks, f.url || undefined) })),
    onSuccess: () => {
      void qc.invalidateQueries({ queryKey: ["tutoring"] });
      onDone();
    },
  });
  return (
    <form className="row" onSubmit={(e) => { e.preventDefault(); save.mutate(); }}>
      <label className="field"><span>{t("tutoring.firstSession")}</span><input required type="datetime-local" min={`${today()}T00:00`} value={f.start} onChange={(e) => setF({ ...f, start: e.target.value })} /></label>
      <label className="field"><span>{t("tutoring.minutes")}</span><input required type="number" min={15} max={360} value={f.minutes} onChange={(e) => setF({ ...f, minutes: Number(e.target.value) })} /></label>
      <label className="field"><span>{t("tutoring.weeks")}</span><input required type="number" min={1} max={52} value={f.weeks} onChange={(e) => setF({ ...f, weeks: Number(e.target.value) })} /></label>
      <label className="field"><span>{t("tutoring.onlineUrl")}</span><input type="url" dir="ltr" pattern="https://.*" value={f.url} onChange={(e) => setF({ ...f, url: e.target.value })} /></label>
      <button type="submit" disabled={save.isPending}>{t("common.save")}</button>
      <ErrorText error={save.error} />
    </form>
  );
}

/** The door: choose a session, scan (a hand scanner types into the code field) or check a learner in from the list. */
export function DeskTab() {
  const { t, i18n } = useTranslation();
  const qc = useQueryClient();
  const time = useSessionTime();
  const offerings = useOfferings();
  const [sessionId, setSessionId] = useState("");
  const [code, setCode] = useState("");
  const sessions = (offerings.data ?? [])
    .flatMap((o) => (o.upcomingSessions ?? []).map((s) => ({ id: s.id!, at: s.startsAt, title: localized(o.title, i18n.language) })))
    .sort((a, b) => a.at.localeCompare(b.at));
  const roster = useQuery({
    queryKey: ["tutoring", "roster", sessionId],
    enabled: !!sessionId,
    queryFn: async () => unwrap(await api.GET("/api/v1/tutoring/bookings", { params: { query: { sessionId } } })) as Booking[],
  });
  const checkIn = useMutation({
    mutationFn: async (b: { bookingId?: string; qrPayload?: string }) => unwrap(await api.POST("/api/v1/tutoring/check-ins", { body: b })) as Booking,
    onSuccess: (b) => {
      setCode("");
      if (b.sessionId) setSessionId(b.sessionId);
      void qc.invalidateQueries({ queryKey: ["tutoring", "roster"] });
    },
  });
  const due = checkIn.error instanceof ApiError && checkIn.error.code === "payment-due";
  return (
    <section className="card">
      <form className="row" onSubmit={(e) => { e.preventDefault(); checkIn.mutate({ qrPayload: code.trim() }); }}>
        <label className="field"><span>{t("tutoring.scan")}</span><input autoFocus required dir="ltr" autoComplete="off" value={code} onChange={(e) => setCode(e.target.value)} /></label>
        <button type="submit" disabled={checkIn.isPending || !code.trim()}>{t("tutoring.checkIn")}</button>
      </form>
      <ErrorText error={checkIn.error} />
      {due && <p className="muted">{t("tutoring.sendToCashier")}</p>}
      {checkIn.data && !checkIn.error && <p role="status">{t("tutoring.checkedIn", { name: checkIn.data.learnerName })}</p>}
      <label className="field">
        <span>{t("tutoring.session")}</span>
        <select value={sessionId} onChange={(e) => setSessionId(e.target.value)}>
          <option value="">{t("tutoring.chooseSession")}</option>
          {sessions.map((s) => <option key={s.id} value={s.id}>{s.title} — {time(s.at)}</option>)}
        </select>
      </label>
      {sessionId && (
        <QueryState query={roster}>
          <table className="table" aria-label={t("tutoring.roster")}>
            <thead><tr><th>{t("common.name")}</th><th>{t("tutoring.status")}</th><th>{t("tutoring.payment")}</th><th /></tr></thead>
            <tbody>
              {(roster.data ?? []).filter((b) => b.status !== "CANCELLED").map((b) => (
                <tr key={b.id}>
                  <td>{b.learnerName}</td>
                  <td>{t(`tutoring.statuses.${b.status}`)}</td>
                  <td>{t(b.paid ? "tutoring.paid" : "tutoring.unpaid")}</td>
                  <td>{b.status === "CONFIRMED" && <button className="secondary" disabled={checkIn.isPending} onClick={() => checkIn.mutate({ bookingId: b.id })}>{t("tutoring.checkIn")}</button>}</td>
                </tr>
              ))}
            </tbody>
          </table>
        </QueryState>
      )}
    </section>
  );
}

export function SettlementsTab() {
  const { t, i18n } = useTranslation();
  const { can } = useAuth();
  const qc = useQueryClient();
  const time = useSessionTime();
  const [period, setPeriod] = useState(today().slice(0, 7));
  const list = useQuery({
    queryKey: ["tutoring", "settlements", period],
    enabled: !!period,
    queryFn: async () => unwrap(await api.GET("/api/v1/tutoring/settlements", { params: { query: { period } } })) as Settlement[],
  });
  const refresh = () => void qc.invalidateQueries({ queryKey: ["tutoring", "settlements"] });
  const [jobId, setJobId] = useState<string | null>(null);
  const job = useJob(jobId).data;
  const generate = useMutation({
    mutationFn: async () => unwrap(await api.POST("/api/v1/tutoring/settlements", { body: { period } })) as Job,
    onSuccess: (j) => setJobId(j.id ?? null),
  });
  const running = generate.isPending || (!!jobId && !isFinished(job));
  useEffect(() => {
    if (isFinished(job)) void qc.invalidateQueries({ queryKey: ["tutoring", "settlements"] });
  }, [job, qc]);
  const status = useMutation({
    mutationFn: async (x: { id: string; status: "APPROVED" | "PAID" }) =>
      unwrap(await api.POST("/api/v1/tutoring/settlements/{id}/status", { params: { path: { id: x.id } }, body: { status: x.status } })),
    onSuccess: refresh,
  });
  return (
    <section className="card">
      <div className="row">
        <label className="field inline"><span>{t("tutoring.month")}</span><input type="month" value={period} onChange={(e) => setPeriod(e.target.value)} /></label>
        {can("tutoring:settlement:create") && <button disabled={running || !period} onClick={() => generate.mutate()}>{t(running ? "common.loading" : "tutoring.generate")}</button>}
      </div>
      <ErrorText error={generate.error ?? status.error} />
      {job?.status === "FAILED" && <p className="error" role="alert">{t("errors.unknown")}</p>}
      <QueryState query={list}>
        {(list.data ?? []).length === 0 && <p className="muted">{t("tutoring.noSettlements")}</p>}
        {(list.data ?? []).map((s) => (
          <section key={s.id} className="card inset" aria-label={s.teacherName}>
            <div className="page-head"><h3>{s.teacherName}</h3><span className="badge">{t(`tutoring.settlementStatus.${s.status}`)}</span></div>
            <table className="table">
              <thead><tr><th>{t("tutoring.session")}</th><th>{t("tutoring.attendees")}</th><th>{t("tutoring.revenue")}</th><th>{t("tutoring.share")}</th></tr></thead>
              <tbody>
                {(s.lines ?? []).map((l) => (
                  <tr key={l.sessionId}><td>{time(l.startsAt)}</td><td>{l.attendees}</td><td>{formatMoney(l.revenue, i18n.language)}</td><td>{formatMoney(l.share, i18n.language)}</td></tr>
                ))}
              </tbody>
              <tfoot><tr><th>{t("tutoring.total")}</th><td /><th>{formatMoney(s.gross, i18n.language)}</th><th>{formatMoney(s.share, i18n.language)}</th></tr></tfoot>
            </table>
            {can("tutoring:settlement:approve") && s.status !== "PAID" && (
              <button className="secondary" disabled={status.isPending} onClick={() => status.mutate({ id: s.id!, status: s.status === "DRAFT" ? "APPROVED" : "PAID" })}>
                {t(s.status === "DRAFT" ? "tutoring.approve" : "tutoring.markPaid")}
              </button>
            )}
          </section>
        ))}
      </QueryState>
    </section>
  );
}
