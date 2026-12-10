import { useEffect, useState } from "react";
import { useTranslation } from "react-i18next";
import { useMutation, useQuery, useQueryClient } from "@tanstack/react-query";
import { api, unwrap, type Schemas } from "../../api/client";
import { useAuth } from "../../auth/AuthProvider";
import { ErrorText, QueryState } from "../../components/ui";
import { basketTotal, egp, useOwnChildren, type BasketLine, type CanteenWallet, type Product } from "../../lib/addons";
import { parseMoney, toDecimal } from "../../lib/money";
import { newKey } from "../../lib/teaching";
import { ShiftBar } from "../finance/CollectTab";
import { Basket, PayOnline, PersonPicker, Tabs, useL, useMoney, useWhen, WithReason, type Person } from "./common";

/** M34 canteen: families see and set their child's wallet; the canteen sells against the student's card. */
export function CanteenPage() {
  const { t } = useTranslation();
  const { can } = useAuth();
  const tabs: ("sell" | "wallets")[] = [...(can("addons:canteen:sell") ? (["sell"] as const) : []), "wallets"];
  const [tab, setTab] = useState(tabs[0]!);
  return (
    <>
      <div className="page-head"><h1>{t("addons.canteen.title")}</h1></div>
      <Tabs tabs={tabs} value={tab} onChange={setTab} label={(x) => t(`addons.canteen.tab.${x}`)} />
      {tab === "sell" ? <Till /> : <Wallets />}
    </>
  );
}

function useFood() {
  return useQuery({ queryKey: ["canteen-products"], queryFn: async () => unwrap(await api.GET("/api/v1/addons/canteen/products")) as Product[] });
}

function Till() {
  const { t } = useTranslation();
  const l = useL();
  const money = useMoney();
  const qc = useQueryClient();
  const food = useFood();
  const [qr, setQr] = useState("");
  const [wallet, setWallet] = useState<CanteenWallet | null>(null);
  const [lines, setLines] = useState<BasketLine[]>([]);
  const [key, setKey] = useState(newKey);
  const [amount, setAmount] = useState("");
  const [depositKey, setDepositKey] = useState(newKey);
  const scan = useMutation({
    mutationFn: async () => unwrap(await api.POST("/api/v1/addons/canteen/card", { body: { studentQr: qr.trim() } })) as CanteenWallet,
    onSuccess: (w) => { setWallet(w); setLines([]); setKey(newKey()); buy.reset(); undo.reset(); deposit.reset(); },
    onError: () => setWallet(null),
  });
  const buy = useMutation({
    mutationFn: async () =>
      unwrap(await api.POST("/api/v1/addons/canteen/purchases", { params: { header: { "Idempotency-Key": key } }, body: { studentQr: qr.trim(), lines: lines.map((x) => ({ productId: x.product.id!, quantity: x.quantity })) } })) as Schemas["CanteenPurchase"],
    onSuccess: (p) => { setWallet((w) => (w ? { ...w, balance: p.balance } : w)); setLines([]); setKey(newKey()); void qc.invalidateQueries({ queryKey: ["canteen-products"] }); },
  });
  const undo = useMutation({
    mutationFn: async (v: { id: string; reason: string }) => unwrap(await api.POST("/api/v1/addons/canteen/purchases/{id}/void", { params: { path: { id: v.id } }, body: { reason: v.reason } })) as Schemas["CanteenPurchase"],
    onSuccess: (p) => { setWallet((w) => (w ? { ...w, balance: p.balance } : w)); buy.reset(); void qc.invalidateQueries({ queryKey: ["canteen-products"] }); },
  });
  const deposit = useMutation({
    mutationFn: async () =>
      unwrap(await api.POST("/api/v1/addons/canteen/wallets/{studentId}/deposits", { params: { path: { studentId: wallet!.studentId! }, header: { "Idempotency-Key": depositKey } }, body: { amount: egp(parseMoney(amount)!), method: "CASH" } })) as { receiptNumber: string; wallet: CanteenWallet },
    onSuccess: (r) => { setWallet(r.wallet); setAmount(""); setDepositKey(newKey()); void qc.invalidateQueries({ queryKey: ["cashier-shifts"] }); },
  });
  const blocked = (p: Product) => (wallet?.blockedProductIds?.includes(p.id!) ? t("addons.canteen.blockedByFamily") : null);
  const left = (wallet?.balance?.amountMinor ?? 0) - basketTotal(lines);
  return (
    <>
      <ShiftBar />
      <form className="card row end" onSubmit={(e) => { e.preventDefault(); scan.mutate(); }}>
        <label className="field grow"><span>{t("addons.canteen.scan")}</span><input required autoFocus dir="ltr" value={qr} onChange={(e) => setQr(e.target.value)} /><small>{t("addons.canteen.scanHint")}</small></label>
        <button type="submit" disabled={scan.isPending}>{t("addons.canteen.openWallet")}</button>
        <ErrorText error={scan.error} />
      </form>
      {wallet && (
        <>
          <section className="card" aria-label={l(wallet.studentName)}>
            <h2>{l(wallet.studentName)}</h2>
            <div className="stats">
              <div className={left >= 0 ? "ok" : "bad"}><span>{t("addons.canteen.balance")}</span><strong>{money(wallet.balance)}</strong></div>
              {wallet.dailyLimit && <div><span>{t("addons.canteen.leftToday")}</span><strong>{money(egp(wallet.dailyLimit.amountMinor - (wallet.spentToday?.amountMinor ?? 0)))}</strong></div>}
            </div>
            {!!wallet.allergies?.length && <p className="error" role="alert">{t("addons.canteen.allergicTo", { list: wallet.allergies.join("، ") })}</p>}
            <form className="row end compact" onSubmit={(e) => { e.preventDefault(); deposit.mutate(); }}>
              <label className="field"><span>{t("addons.canteen.cashIn")}</span><input inputMode="decimal" value={amount} onChange={(e) => { setAmount(e.target.value); setDepositKey(newKey()); }} /></label>
              <button type="submit" className="secondary" disabled={!parseMoney(amount) || deposit.isPending}>{t("addons.canteen.addCash")}</button>
              {deposit.data && <span className="success" role="status">{t("addons.canteen.cashAdded", { number: deposit.data.receiptNumber })}</span>}
            </form>
            <ErrorText error={deposit.error} />
          </section>
          <QueryState query={food}>
            <Basket products={food.data ?? []} lines={lines} onChange={(x) => { setLines(x); setKey(newKey()); buy.reset(); }} blocked={blocked}>
              <button disabled={lines.length === 0 || buy.isPending} onClick={() => buy.mutate()}>{t("addons.canteen.charge")}</button>
              <ErrorText error={buy.error} />
              {buy.data && (
                <div role="status">
                  <p className="success">{t("addons.canteen.charged", { amount: money(buy.data.total), balance: money(buy.data.balance) })}</p>
                  <WithReason label={t("addons.canteen.undo")} busy={undo.isPending} error={undo.error} onConfirm={(reason) => undo.mutate({ id: buy.data!.saleId, reason })} />
                </div>
              )}
            </Basket>
          </QueryState>
        </>
      )}
    </>
  );
}

function Wallets() {
  const { t } = useTranslation();
  const l = useL();
  const { family, query, children } = useOwnChildren();
  const [chosen, setChosen] = useState("");
  const [found, setFound] = useState<Person | null>(null);
  const studentId = family ? chosen || children[0]?.id : found?.id;
  return (
    <>
      <section className="card">
        {family ? (
          <QueryState query={query}>
            {children.length > 1 ? (
              <label className="field inline"><span>{t("addons.child")}</span><select value={studentId} onChange={(e) => setChosen(e.target.value)}>{children.map((c) => <option key={c.id} value={c.id}>{l(c.name)}</option>)}</select></label>
            ) : <strong>{l(children[0]?.name)}</strong>}
          </QueryState>
        ) : <PersonPicker kind="student" label={t("addons.student")} value={found} onChange={setFound} />}
      </section>
      {studentId && <Wallet key={studentId} studentId={studentId} />}
    </>
  );
}

function Wallet({ studentId }: { studentId: string }) {
  const { t } = useTranslation();
  const { can } = useAuth();
  const l = useL();
  const money = useMoney();
  const when = useWhen();
  const qc = useQueryClient();
  const configure = can("addons:canteen:configure");
  const food = useFood();
  const wallet = useQuery({ queryKey: ["canteen-wallet", studentId], queryFn: async () => unwrap(await api.GET("/api/v1/addons/canteen/wallets/{studentId}", { params: { path: { studentId } } })) as CanteenWallet });
  const [limit, setLimit] = useState("");
  const [amount, setAmount] = useState("");
  const w = wallet.data;
  useEffect(() => { if (w) setLimit(w.dailyLimit ? toDecimal(w.dailyLimit.amountMinor) : ""); }, [w]);
  const change = useMutation({
    mutationFn: async (patch: Record<string, unknown>) =>
      unwrap(await api.PATCH("/api/v1/addons/canteen/wallets/{studentId}", {
        params: { path: { studentId } }, body: patch as CanteenWallet, headers: { "Content-Type": "application/merge-patch+json" },
      })) as CanteenWallet,
    onSuccess: (saved) => qc.setQueryData(["canteen-wallet", studentId], saved),
  });
  const topUp = useMutation({
    mutationFn: async () => unwrap(await api.POST("/api/v1/addons/canteen/wallets/{studentId}/top-ups", { params: { path: { studentId } }, body: { amount: egp(parseMoney(amount)!) } })),
    onSuccess: () => { setAmount(""); void qc.invalidateQueries({ queryKey: ["canteen-wallet", studentId] }); },
  });
  const toggle = (id: string) => { const now = w?.blockedProductIds ?? []; change.mutate({ blockedProductIds: now.includes(id) ? now.filter((x) => x !== id) : [...now, id] }); };
  return (
    <QueryState query={wallet}>
      {w && (
        <>
          <section className="card">
            <div className="stats">
              <div className={(w.balance?.amountMinor ?? 0) > 0 ? "ok" : "bad"}><span>{t("addons.canteen.balance")}</span><strong>{money(w.balance)}</strong></div>
              <div><span>{t("addons.canteen.spentToday")}</span><strong>{money(w.spentToday)}</strong></div>
            </div>
            {!!w.allergies?.length && <p>{t("addons.canteen.allergicTo", { list: w.allergies.join("، ") })} <small className="muted">{t("addons.canteen.allergyHint")}</small></p>}
            {configure && (
              <>
                <form className="row end" onSubmit={(e) => { e.preventDefault(); topUp.mutate(); }}>
                  <label className="field"><span>{t("addons.canteen.topUp")}</span><input required inputMode="decimal" value={amount} onChange={(e) => setAmount(e.target.value)} /></label>
                  <button type="submit" disabled={!parseMoney(amount) || topUp.isPending}>{t("addons.canteen.requestTopUp")}</button>
                </form>
                <ErrorText error={topUp.error} />
                {w.pendingInvoiceId && <div role="status"><p className="hint">{t("addons.canteen.pending")}</p>{can("finance:payment:pay-online") && <PayOnline invoiceId={w.pendingInvoiceId} returnPath="/canteen" />}</div>}
                <form className="row end" onSubmit={(e) => { e.preventDefault(); change.mutate({ dailyLimit: limit.trim() ? egp(parseMoney(limit)!) : null }); }}>
                  <label className="field"><span>{t("addons.canteen.dailyLimit")}</span><input inputMode="decimal" placeholder={t("addons.canteen.noLimit")} value={limit} onChange={(e) => setLimit(e.target.value)} /></label>
                  <button type="submit" className="secondary" disabled={(limit.trim() !== "" && parseMoney(limit) === null) || change.isPending}>{t("common.save")}</button>
                </form>
                <ErrorText error={change.error} />
              </>
            )}
          </section>
          {configure && !!food.data?.length && (
            <section className="card">
              <h2>{t("addons.canteen.allowed")}</h2>
              <div className="chips">{food.data.map((p) => <label key={p.id} className="check"><input type="checkbox" disabled={change.isPending} checked={!w.blockedProductIds?.includes(p.id!)} onChange={() => toggle(p.id!)} />{l(p.name)} <small className="muted">{money(p.price)}</small></label>)}</div>
            </section>
          )}
          <section className="card">
            <h2>{t("addons.canteen.recent")}</h2>
            {w.recent?.length === 0 ? <p className="muted">{t("addons.canteen.noEntries")}</p> : (
              <ul className="list">
                {w.recent?.map((e, i) => <li key={i}><span>{when(e.at)} · {e.items?.length ? e.items.join("، ") : t(`addons.canteen.entry.${e.kind}`)}</span><strong>{money(e.total)}</strong></li>)}
              </ul>
            )}
          </section>
        </>
      )}
    </QueryState>
  );
}
