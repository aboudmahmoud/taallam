import { useEffect, useMemo, useRef, useState, type KeyboardEvent } from "react";
import { useTranslation } from "react-i18next";
import { useSearchParams } from "react-router";
import { useMutation, useQuery, useQueryClient } from "@tanstack/react-query";
import { api, fetchBlob, saveBlob, unwrap, type Schemas } from "../../api/client";
import { useAuth } from "../../auth/AuthProvider";
import { localized } from "../../i18n";
import { ErrorText, QueryState, today, useBranch, useDateFormat } from "../../components/ui";
import { ChildTabs, useFamily } from "../../components/family";
import { EGP_DENOMINATIONS, formatMoney, parseMoney, toDecimal } from "../../lib/money";

type Student = Schemas["StudentSummary"];
type Ledger = Schemas["StudentLedger"];
type Invoice = Schemas["Invoice"];
type Payment = Schemas["Payment"];
type Shift = Schemas["CashierShift"];
type Method = Schemas["PaymentMethod"];

const COUNTER_METHODS: Method[] = ["CASH", "CARD", "TRANSFER", "WALLET", "CHEQUE"];

/** The cashier's counter: shift, student lookup, keyboard ledger, collection and receipts (R20). */
export function CollectTab() {
  const { can } = useAuth();
  const [picked, setStudent] = useState<Student | null>(null);
  // A search result opens the account of its student.
  const asked = useSearchParams()[0].get("studentId");
  const linked = useQuery({
    queryKey: ["student", asked],
    enabled: !!asked && can("people:student:view"),
    queryFn: async () => unwrap(await api.GET("/api/v1/students/{id}", { params: { path: { id: asked! } } })) as Student,
  });
  const home = useFamily();
  const student = picked ?? linked.data ?? home.child ?? null;
  return (
    <>
      {can("finance:shift:operate") && <ShiftBar />}
      {home.family ? <ChildTabs family={home} /> : <StudentLookup onPick={setStudent} />}
      {student && <StudentAccount key={student.id} student={student} />}
    </>
  );
}

function useMyShift() {
  const { me } = useAuth();
  const { branchId } = useBranch();
  const shifts = useQuery({
    queryKey: ["cashier-shifts", branchId, today()],
    enabled: !!branchId,
    queryFn: async () => unwrap(await api.GET("/api/v1/cashier-shifts", { params: { query: { branchId: branchId!, from: today(), to: today() } } })) as Shift[],
  });
  const open = shifts.data?.find((s) => s.status === "OPEN" && s.cashierId === me?.user.id);
  return { shifts, open, branchId };
}

export function ShiftBar() {
  const { t, i18n } = useTranslation();
  const qc = useQueryClient();
  const { shifts, open, branchId } = useMyShift();
  const [float, setFloat] = useState("0");
  const [counts, setCounts] = useState<Record<number, string>>({});
  const [closing, setClosing] = useState(false);
  const [closed, setClosed] = useState<Shift | null>(null);
  const refresh = () => void qc.invalidateQueries({ queryKey: ["cashier-shifts"] });

  const openShift = useMutation({
    mutationFn: async () =>
      unwrap(await api.POST("/api/v1/cashier-shifts", { body: { branchId: branchId!, openingFloat: { amountMinor: parseMoney(float) ?? 0, currency: "EGP" } } })) as Shift,
    onSuccess: () => { setClosed(null); refresh(); },
  });
  const counted = EGP_DENOMINATIONS.reduce((sum, v) => sum + v * (Number(counts[v]) || 0), 0);
  const closeShift = useMutation({
    mutationFn: async () =>
      unwrap(
        await api.POST("/api/v1/cashier-shifts/{id}/close", {
          params: { path: { id: open!.id! } },
          body: { denominations: EGP_DENOMINATIONS.map((v) => ({ valueMinor: v, count: Number(counts[v]) || 0 })).filter((d) => d.count > 0) },
        }),
      ) as Shift,
    onSuccess: (s) => { setClosed(s); setClosing(false); setCounts({}); refresh(); },
  });

  return (
    <section className="card" aria-label={t("finance.shift.title")}>
      <QueryState query={shifts}>
        {open ? (
          <div className="row end">
            <p>
              <strong>{t("finance.shift.open")}</strong> · {t("finance.shift.float")}: {formatMoney(open.openingFloat, i18n.language)} ·{" "}
              {t("finance.shift.expected")}: {formatMoney(open.expectedCash, i18n.language)}
            </p>
            <button className="secondary" onClick={() => setClosing((x) => !x)}>{t("finance.shift.close")}</button>
          </div>
        ) : (
          <form className="row end" onSubmit={(e) => { e.preventDefault(); openShift.mutate(); }}>
            <label className="field">
              <span>{t("finance.shift.float")}</span>
              <input inputMode="decimal" value={float} onChange={(e) => setFloat(e.target.value)} />
            </label>
            <button type="submit" disabled={parseMoney(float) == null || openShift.isPending}>{t("finance.shift.openAction")}</button>
            <ErrorText error={openShift.error} />
          </form>
        )}
        {closing && open && (
          <form onSubmit={(e) => { e.preventDefault(); closeShift.mutate(); }}>
            <h3>{t("finance.shift.count")}</h3>
            <div className="denominations">
              {EGP_DENOMINATIONS.map((v) => (
                <label key={v} className="field">
                  <span>{formatMoney({ amountMinor: v, currency: "EGP" }, i18n.language)}</span>
                  <input type="number" min={0} value={counts[v] ?? ""} onChange={(e) => setCounts({ ...counts, [v]: e.target.value })} />
                </label>
              ))}
            </div>
            <p>
              {t("finance.shift.counted")}: <strong>{formatMoney({ amountMinor: counted, currency: "EGP" }, i18n.language)}</strong> ·{" "}
              {t("finance.shift.variance")}: <strong>{formatMoney({ amountMinor: counted - (open.expectedCash?.amountMinor ?? 0), currency: "EGP" }, i18n.language)}</strong>
            </p>
            <button type="submit" disabled={closeShift.isPending}>{t("finance.shift.confirmClose")}</button>
            <ErrorText error={closeShift.error} />
          </form>
        )}
        {closed && (
          <p role="status">
            {t("finance.shift.closedSummary", {
              expected: formatMoney(closed.expectedCash, i18n.language),
              counted: formatMoney(closed.countedCash, i18n.language),
              variance: formatMoney(closed.variance, i18n.language),
            })}
          </p>
        )}
      </QueryState>
    </section>
  );
}

function StudentLookup({ onPick }: { onPick: (s: Student) => void }) {
  const { t, i18n } = useTranslation();
  const [q, setQ] = useState("");
  const input = useRef<HTMLInputElement>(null);
  // "/" jumps to the search box from anywhere on the counter.
  useEffect(() => {
    const onKey = (e: globalThis.KeyboardEvent) => {
      const target = e.target as HTMLElement | null;
      if (e.key === "/" && target?.tagName !== "INPUT" && target?.tagName !== "TEXTAREA" && target?.tagName !== "SELECT") {
        e.preventDefault();
        input.current?.focus();
      }
    };
    window.addEventListener("keydown", onKey);
    return () => window.removeEventListener("keydown", onKey);
  }, []);
  const results = useQuery({
    queryKey: ["finance-student-search", q],
    enabled: q.trim().length >= 2,
    queryFn: async () => unwrap(await api.GET("/api/v1/students", { params: { query: { q: q.trim(), limit: 10 } } })),
  });
  const items = (results.data as { items?: Student[] } | undefined)?.items ?? [];
  return (
    <section className="card">
      <label className="field">
        <span>{t("finance.searchStudent")}</span>
        <input ref={input} type="search" value={q} placeholder={t("finance.searchHint")} onChange={(e) => setQ(e.target.value)}
          onKeyDown={(e) => { if (e.key === "Enter" && items[0]) { onPick(items[0]); setQ(""); } }} />
      </label>
      {items.length > 0 && (
        <ul className="list" role="listbox" aria-label={t("finance.searchStudent")}>
          {items.map((s) => (
            <li key={s.id}>
              <button className="link" onClick={() => { onPick(s); setQ(""); }}>
                {s.studentCode} — {localized(s.fullName, i18n.language)}
                {s.className ? ` · ${localized(s.className, i18n.language)}` : ""}
              </button>
            </li>
          ))}
        </ul>
      )}
    </section>
  );
}

function StudentAccount({ student }: { student: Student }) {
  const { t, i18n } = useTranslation();
  const { can } = useAuth();
  const date = useDateFormat();
  const ledger = useQuery({
    queryKey: ["ledger", student.id],
    queryFn: async () => unwrap(await api.GET("/api/v1/students/{id}/ledger", { params: { path: { id: student.id! } } })) as Ledger,
  });
  const invoices = useQuery({
    queryKey: ["invoices", student.id],
    queryFn: async () => unwrap(await api.GET("/api/v1/invoices", { params: { query: { studentId: student.id!, limit: 200 } } })),
  });
  const open = useMemo(
    () => ((invoices.data as { items?: Invoice[] } | undefined)?.items ?? [])
      .filter((i) => i.status !== "PAID" && i.status !== "VOID")
      .sort((a, b) => a.dueOn.localeCompare(b.dueOn)),
    [invoices.data],
  );
  const [selected, setSelected] = useState<Record<string, boolean>>({});
  const [cursor, setCursor] = useState(0);
  // Choosing invoices is for who takes the money; a parent only reads them.
  const collects = can("finance:payment:collect");
  const rows = useRef<(HTMLTableRowElement | null)[]>([]);

  // Keyboard ledger: ↑/↓ move, Space selects an invoice, Enter selects it and jumps to the amount.
  const onKey = (e: KeyboardEvent<HTMLTableSectionElement>) => {
    if (e.key === "ArrowDown" || e.key === "ArrowUp") {
      e.preventDefault();
      const next = Math.min(Math.max(cursor + (e.key === "ArrowDown" ? 1 : -1), 0), open.length - 1);
      setCursor(next);
      rows.current[next]?.focus();
    } else if (e.key === " " || e.key === "Enter") {
      e.preventDefault();
      const id = open[cursor]?.id;
      if (!id) return;
      setSelected((s) => ({ ...s, [id]: e.key === "Enter" ? true : !s[id] }));
      if (e.key === "Enter") document.getElementById("pay-amount")?.focus();
    }
  };
  const chosen = open.filter((i) => selected[i.id!]);
  const suggested = (chosen.length ? chosen : open).reduce((sum, i) => sum + (i.balance?.amountMinor ?? 0), 0);

  return (
    <section className="card">
      <h2>{student.studentCode} — {localized(student.fullName, i18n.language)}</h2>
      <QueryState query={ledger}>
        {ledger.data && (
          <p className="row">
            <span>{t("finance.balance")}: <strong>{formatMoney(ledger.data.balance, i18n.language)}</strong></span>
            <span>{t("finance.overdue")}: <strong className={ledger.data.overdue?.amountMinor ? "error" : ""}>{formatMoney(ledger.data.overdue, i18n.language)}</strong></span>
            {ledger.data.nextDue && <span>{t("finance.nextDue")}: {date(ledger.data.nextDue.dueOn)} · {formatMoney(ledger.data.nextDue.amount, i18n.language)}</span>}
          </p>
        )}
      </QueryState>
      <QueryState query={invoices}>
        <table className="table" aria-label={t("finance.openInvoices")}>
          {collects && <caption className="muted">{t("finance.keyboardHint")}</caption>}
          <thead>
            <tr>{collects && <th />}{["number", "dueOn", "total", "paid", "balance", "status"].map((c) => <th key={c}>{t(`finance.invoice.${c}`)}</th>)}</tr>
          </thead>
          <tbody onKeyDown={onKey}>
            {open.map((inv, i) => (
              <tr key={inv.id} ref={(el) => { rows.current[i] = el; }} tabIndex={collects ? (i === cursor ? 0 : -1) : undefined} aria-selected={collects ? !!selected[inv.id!] : undefined}
                className={collects && i === cursor ? "current" : undefined} onFocus={() => setCursor(i)}>
                {collects && <td><input type="checkbox" tabIndex={-1} aria-label={inv.number} checked={!!selected[inv.id!]} onChange={(e) => setSelected({ ...selected, [inv.id!]: e.target.checked })} /></td>}
                <td>{inv.number}</td>
                <td>{date(inv.dueOn)}</td>
                <td>{formatMoney(inv.total, i18n.language)}</td>
                <td>{formatMoney(inv.paid, i18n.language)}</td>
                <td><strong>{formatMoney(inv.balance, i18n.language)}</strong></td>
                <td><span className={`badge ${inv.status === "OVERDUE" ? "danger" : ""}`}>{t(`finance.invoiceStatus.${inv.status}`)}</span></td>
              </tr>
            ))}
            {open.length === 0 && <tr><td colSpan={7} className="muted">{t("finance.noOpenInvoices")}</td></tr>}
          </tbody>
        </table>
      </QueryState>
      {collects && open.length > 0 && <PaymentForm student={student} invoices={chosen} suggested={suggested} onDone={() => setSelected({})} />}
      <LedgerEntries ledger={ledger.data} />
      {can("finance:payment:view") && <StudentPayments studentId={student.id!} />}
    </section>
  );
}

function PaymentForm({ student, invoices, suggested, onDone }: { student: Student; invoices: Invoice[]; suggested: number; onDone: () => void }) {
  const { t, i18n } = useTranslation();
  const qc = useQueryClient();
  const [method, setMethod] = useState<Method>("CASH");
  const [amount, setAmount] = useState(toDecimal(suggested));
  const [reference, setReference] = useState("");
  const [paid, setPaid] = useState<Payment | null>(null);
  useEffect(() => setAmount(toDecimal(suggested)), [suggested]);
  // A new key per attempt; a retry after a lost response reuses it and is not collected twice.
  const [attemptKey, setAttemptKey] = useState(() => crypto.randomUUID());
  const minor = parseMoney(amount);

  const pay = useMutation({
    mutationFn: async () => {
      // With chosen invoices, fill them oldest first; otherwise the server allocates oldest due first.
      let left = minor ?? 0;
      const allocations = invoices.flatMap((i) => {
        const take = Math.min(left, i.balance?.amountMinor ?? 0);
        left -= take;
        return take > 0 ? [{ invoiceId: i.id!, amount: { amountMinor: take, currency: i.balance!.currency } }] : [];
      });
      return unwrap(
        await api.POST("/api/v1/payments", {
          params: { header: { "Idempotency-Key": attemptKey } },
          body: {
            studentId: student.id!, method, amount: { amountMinor: minor!, currency: "EGP" },
            reference: reference.trim() || undefined,
            allocations: invoices.length && left === 0 ? allocations : undefined,
          },
        }),
      ) as Payment;
    },
    onSuccess: (p) => {
      setPaid(p);
      setAttemptKey(crypto.randomUUID());
      setReference("");
      onDone();
      for (const key of ["ledger", "invoices", "payments", "cashier-shifts"]) void qc.invalidateQueries({ queryKey: [key] });
    },
  });
  const needsReference = method === "CARD" || method === "TRANSFER" || method === "CHEQUE";

  return (
    <form className="card inset" onSubmit={(e) => { e.preventDefault(); pay.mutate(); }} aria-label={t("finance.collect")}>
      <div className="row end">
        <label className="field">
          <span>{t("finance.method")}</span>
          <select value={method} onChange={(e) => setMethod(e.target.value as Method)}>
            {COUNTER_METHODS.map((m) => <option key={m} value={m}>{t(`finance.methods.${m}`)}</option>)}
          </select>
        </label>
        <label className="field">
          <span>{t("finance.amount")}</span>
          <input id="pay-amount" inputMode="decimal" value={amount} onChange={(e) => setAmount(e.target.value)} aria-invalid={minor == null} />
        </label>
        {needsReference && (
          <label className="field">
            <span>{t("finance.reference")}</span>
            <input required value={reference} onChange={(e) => setReference(e.target.value)} />
          </label>
        )}
        <button type="submit" disabled={!minor || pay.isPending || (needsReference && !reference.trim())}>{t("finance.collectAction")}</button>
      </div>
      <ErrorText error={pay.error} />
      {paid && (
        <div role="status" className="row">
          <span>{t("finance.receiptIssued", { number: paid.receiptNumber, amount: formatMoney(paid.amount, i18n.language) })}</span>
          <ReceiptButtons receiptId={paid.receiptId} number={paid.receiptNumber} />
        </div>
      )}
    </form>
  );
}

function ReceiptButtons({ receiptId, number }: { receiptId?: string | null; number?: string | null }) {
  const { t } = useTranslation();
  const [error, setError] = useState<unknown>(null);
  if (!receiptId) return null;
  const download = async (layout: "A4" | "THERMAL_80MM") => {
    try {
      setError(null);
      const { blob, fileName } = await fetchBlob(`/api/v1/receipts/${receiptId}?layout=${layout}`);
      saveBlob(blob, fileName ?? `${number}.${layout === "A4" ? "pdf" : "png"}`);
    } catch (e) {
      setError(e);
    }
  };
  return (
    <>
      <button type="button" className="secondary" onClick={() => void download("A4")}>{t("finance.receiptA4")}</button>
      <button type="button" className="secondary" onClick={() => void download("THERMAL_80MM")}>{t("finance.receiptThermal")}</button>
      <ErrorText error={error} />
    </>
  );
}

function LedgerEntries({ ledger }: { ledger?: Ledger }) {
  const { t, i18n } = useTranslation();
  const date = useDateFormat();
  if (!ledger?.entries?.length) return null;
  return (
    <details>
      <summary>{t("finance.ledger")}</summary>
      <table className="table">
        <thead><tr>{["date", "kind", "description", "debit", "credit", "running"].map((c) => <th key={c}>{t(`finance.entry.${c}`)}</th>)}</tr></thead>
        <tbody>
          {ledger.entries.map((e) => (
            <tr key={e.id}>
              <td>{date(e.entryDate)}</td>
              <td>{t(`finance.entryKind.${e.kind}`)}</td>
              <td>{localized(e.description, i18n.language)}</td>
              <td>{e.debit?.amountMinor ? formatMoney(e.debit, i18n.language) : ""}</td>
              <td>{e.credit?.amountMinor ? formatMoney(e.credit, i18n.language) : ""}</td>
              <td>{formatMoney(e.runningBalance, i18n.language)}</td>
            </tr>
          ))}
        </tbody>
      </table>
    </details>
  );
}

function StudentPayments({ studentId }: { studentId: string }) {
  const { t, i18n } = useTranslation();
  const { can } = useAuth();
  const date = useDateFormat();
  const payments = useQuery({
    queryKey: ["payments", studentId],
    queryFn: async () => unwrap(await api.GET("/api/v1/payments", { params: { query: { studentId, limit: 50 } } })),
  });
  const items = (payments.data as { items?: Payment[] } | undefined)?.items ?? [];
  const [reversing, setReversing] = useState<Payment | null>(null);
  if (!items.length) return null;
  return (
    <details open>
      <summary>{t("finance.payments")}</summary>
      <table className="table">
        <thead><tr>{["receipt", "date", "method", "amount", "status", ""].map((c, i) => <th key={i}>{c && t(`finance.payment.${c}`)}</th>)}</tr></thead>
        <tbody>
          {items.map((p) => (
            <tr key={p.id}>
              <td>{p.receiptNumber ?? "—"}</td>
              <td>{date(p.postedAt ?? p.collectedAt)}</td>
              <td>{t(`finance.methods.${p.method}`)}</td>
              <td>{formatMoney(p.amount, i18n.language)}</td>
              <td><span className="badge">{t(`finance.paymentStatus.${p.status}`)}</span></td>
              <td className="row">
                <ReceiptButtons receiptId={p.receiptId} number={p.receiptNumber} />
                {can("finance:payment:reverse-request") && (p.status === "POSTED" || p.status === "PARTIALLY_REFUNDED") && (
                  <button className="secondary" onClick={() => setReversing(p)}>{t("finance.reverse")}</button>
                )}
              </td>
            </tr>
          ))}
        </tbody>
      </table>
      {reversing && <ReversalForm payment={reversing} onClose={() => setReversing(null)} />}
    </details>
  );
}

function ReversalForm({ payment, onClose }: { payment: Payment; onClose: () => void }) {
  const { t } = useTranslation();
  const [kind, setKind] = useState<"VOID" | "REFUND">("REFUND");
  const [amount, setAmount] = useState(toDecimal(payment.amount.amountMinor));
  const [reason, setReason] = useState("");
  const [key] = useState(() => crypto.randomUUID());
  const request = useMutation({
    mutationFn: async () =>
      unwrap(
        await api.POST("/api/v1/payments/{id}/reversals", {
          params: { path: { id: payment.id! }, header: { "Idempotency-Key": key } },
          body: { kind, reason, amount: kind === "REFUND" ? { amountMinor: parseMoney(amount) ?? 0, currency: payment.amount.currency } : undefined },
        }),
      ),
  });
  return (
    <form className="card inset" onSubmit={(e) => { e.preventDefault(); request.mutate(); }}>
      <div className="row end">
        <label className="field">
          <span>{t("finance.reversalKind")}</span>
          <select value={kind} onChange={(e) => setKind(e.target.value as "VOID" | "REFUND")}>
            <option value="REFUND">{t("finance.refund")}</option>
            <option value="VOID">{t("finance.void")}</option>
          </select>
        </label>
        {kind === "REFUND" && (
          <label className="field">
            <span>{t("finance.amount")}</span>
            <input inputMode="decimal" value={amount} onChange={(e) => setAmount(e.target.value)} />
          </label>
        )}
        <label className="field grow">
          <span>{t("finance.reason")}</span>
          <input required minLength={5} value={reason} onChange={(e) => setReason(e.target.value)} />
        </label>
        <button type="submit" disabled={reason.trim().length < 5 || request.isPending || request.isSuccess}>{t("finance.requestReversal")}</button>
        <button type="button" className="secondary" onClick={onClose}>{t("common.cancel")}</button>
      </div>
      <ErrorText error={request.error} />
      {request.isSuccess && <p role="status">{t("finance.reversalRequested")}</p>}
    </form>
  );
}
