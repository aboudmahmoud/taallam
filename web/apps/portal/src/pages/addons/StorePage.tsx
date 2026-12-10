import { useState } from "react";
import { useTranslation } from "react-i18next";
import { useMutation, useQuery, useQueryClient } from "@tanstack/react-query";
import { api, unwrap } from "../../api/client";
import { useAuth } from "../../auth/AuthProvider";
import { ErrorText, NameFields, QueryState, today, useBranch } from "../../components/ui";
import { egp, PRODUCT_CATEGORIES, type BasketLine, type PosSale, type Product } from "../../lib/addons";
import { parseMoney, toDecimal } from "../../lib/money";
import { newKey } from "../../lib/teaching";
import { ShiftBar } from "../finance/CollectTab";
import { Basket, PersonPicker, Tabs, useL, useMoney, useWhen, WithReason, type Person } from "./common";

/** M34 inventory and point of sale: sell, keep stock, and see the day's sales. */
export function StorePage() {
  const { t } = useTranslation();
  const { can } = useAuth();
  const sell = can("addons:pos:sell");
  const tabs: ("sell" | "products" | "sales")[] = [...(sell ? (["sell"] as const) : []), "products", ...(sell ? (["sales"] as const) : [])];
  const [tab, setTab] = useState(tabs[0]!);
  return (
    <>
      <div className="page-head"><h1>{t("addons.store.title")}</h1></div>
      <Tabs tabs={tabs} value={tab} onChange={setTab} label={(x) => t(`addons.store.tab.${x}`)} />
      {tab === "sell" && <Sell />}
      {tab === "products" && <Products />}
      {tab === "sales" && <Sales />}
    </>
  );
}

function useProducts() {
  return useQuery({ queryKey: ["products"], queryFn: async () => unwrap(await api.GET("/api/v1/addons/inventory/products")) as Product[] });
}

function Sell() {
  const { t } = useTranslation();
  const { branchId } = useBranch();
  const money = useMoney();
  const qc = useQueryClient();
  const products = useProducts();
  const [lines, setLines] = useState<BasketLine[]>([]);
  const [student, setStudent] = useState<Person | null>(null);
  const [method, setMethod] = useState<"CASH" | "CARD" | "WALLET" | "TRANSFER">("CASH");
  const [reference, setReference] = useState("");
  const [onAccount, setOnAccount] = useState(false);
  // One key per basket: pressing the button again after a lost answer cannot sell twice.
  const [key, setKey] = useState(newKey);
  const change = (next: BasketLine[]) => { setLines(next); setKey(newKey()); sale.reset(); };
  const sale = useMutation({
    mutationFn: async () =>
      unwrap(await api.POST("/api/v1/addons/pos/sales", {
        params: { header: { "Idempotency-Key": key } },
        body: {
          branchId: branchId ?? undefined, studentId: student?.id, method, chargeToLedger: onAccount, reference: reference || undefined,
          lines: lines.map((l) => ({ productId: l.product.id!, quantity: l.quantity, unitPrice: l.product.price })),
        },
      })) as PosSale,
    onSuccess: () => { setLines([]); setReference(""); setKey(newKey()); void qc.invalidateQueries({ queryKey: ["products"] }); void qc.invalidateQueries({ queryKey: ["cashier-shifts"] }); },
  });
  return (
    <>
      <ShiftBar />
      <QueryState query={products}>
        <Basket products={products.data ?? []} lines={lines} onChange={change}>
          <form onSubmit={(e) => { e.preventDefault(); sale.mutate(); }}>
            <PersonPicker kind="student" label={t("addons.store.forStudent")} value={student} onChange={(p) => { setStudent(p); if (!p) setOnAccount(false); }} />
            <label className="check"><input type="checkbox" disabled={!student} checked={onAccount} onChange={(e) => setOnAccount(e.target.checked)} />{t("addons.store.onAccount")}</label>
            {!onAccount && (
              <div className="row">
                <label className="field"><span>{t("finance.method")}</span>
                  <select value={method} onChange={(e) => setMethod(e.target.value as "CASH")}>{(["CASH", "CARD", "WALLET", "TRANSFER"] as const).map((m) => <option key={m} value={m}>{t(`finance.methods.${m}`)}</option>)}</select>
                </label>
                {method !== "CASH" && <label className="field"><span>{t("addons.store.reference")}</span><input required maxLength={80} value={reference} onChange={(e) => setReference(e.target.value)} /></label>}
              </div>
            )}
            <button type="submit" disabled={lines.length === 0 || sale.isPending}>{t("addons.store.sell")}</button>
            <ErrorText error={sale.error} />
            {sale.data && <p className="success" role="status">{sale.data.receiptNumber ? t("addons.store.soldReceipt", { number: sale.data.receiptNumber, amount: money(sale.data.total) }) : t("addons.store.soldOnAccount", { amount: money(sale.data.total) })}</p>}
          </form>
        </Basket>
      </QueryState>
    </>
  );
}

function Products() {
  const { t } = useTranslation();
  const { can } = useAuth();
  const l = useL();
  const money = useMoney();
  const qc = useQueryClient();
  const manage = can("addons:inventory:manage");
  const products = useProducts();
  const [editing, setEditing] = useState<Product | "new" | null>(null);
  const [moving, setMoving] = useState<string | null>(null);
  const refresh = () => qc.invalidateQueries({ queryKey: ["products"] });
  const remove = useMutation({ mutationFn: async (id: string) => unwrap(await api.DELETE("/api/v1/addons/inventory/products/{id}", { params: { path: { id } } })), onSuccess: refresh });
  return (
    <section className="card">
      {manage && <button onClick={() => setEditing("new")}>{t("addons.store.newProduct")}</button>}
      {editing && <ProductForm key={editing === "new" ? "new" : editing.id} product={editing === "new" ? null : editing} onDone={() => { setEditing(null); void refresh(); }} onCancel={() => setEditing(null)} />}
      <ErrorText error={remove.error} />
      <QueryState query={products}>
        {products.data?.length === 0 ? <p className="muted">{t("addons.store.noProducts")}</p> : (
          <table className="table">
            <thead><tr><th>{t("common.name")}</th><th>{t("addons.store.sku")}</th><th>{t("addons.store.category")}</th><th>{t("addons.store.price")}</th><th>{t("addons.store.stock")}</th><th /></tr></thead>
            <tbody>
              {products.data?.map((p) => {
                const low = (p.stock ?? 0) <= (p.reorderLevel ?? 0);
                return (
                  <tr key={p.id}>
                    <td>{l(p.name)}{!!p.allergens?.length && <small className="muted"> · {t("addons.store.contains", { list: p.allergens.join("، ") })}</small>}</td>
                    <td><bdi className="mono">{p.sku}</bdi></td>
                    <td>{t(`addons.store.categories.${p.category ?? "OTHER"}`)}</td>
                    <td>{money(p.price)}</td>
                    <td>{p.stock}{low && <span className="badge warn">{t("addons.store.low")}</span>}</td>
                    <td>
                      {manage && moving !== p.id && (
                        <span className="actions">
                          <button className="link" onClick={() => setMoving(p.id!)}>{t("addons.store.move")}</button>
                          <button className="link" onClick={() => setEditing(p)}>{t("common.edit")}</button>
                          <button className="link" disabled={remove.isPending} onClick={() => remove.mutate(p.id!)}>{t("common.delete")}</button>
                        </span>
                      )}
                      {moving === p.id && <Movement productId={p.id!} onDone={() => { setMoving(null); void refresh(); }} onCancel={() => setMoving(null)} />}
                    </td>
                  </tr>
                );
              })}
            </tbody>
          </table>
        )}
      </QueryState>
    </section>
  );
}

function Movement({ productId, onDone, onCancel }: { productId: string; onDone: () => void; onCancel: () => void }) {
  const { t } = useTranslation();
  const [kind, setKind] = useState<"RECEIPT" | "ADJUSTMENT" | "RETURN">("RECEIPT");
  const [quantity, setQuantity] = useState("");
  const move = useMutation({ mutationFn: async () => unwrap(await api.POST("/api/v1/addons/inventory/stock-movements", { body: { productId, kind, quantity: Number(quantity) } })), onSuccess: onDone });
  return (
    <form className="row end compact" onSubmit={(e) => { e.preventDefault(); move.mutate(); }}>
      <label className="field"><span>{t("addons.store.movement")}</span><select value={kind} onChange={(e) => setKind(e.target.value as "RECEIPT")}>{(["RECEIPT", "ADJUSTMENT", "RETURN"] as const).map((k) => <option key={k} value={k}>{t(`addons.store.movements.${k}`)}</option>)}</select></label>
      <label className="field"><span>{t("addons.store.quantity")}</span><input required type="number" min={kind === "ADJUSTMENT" ? undefined : 1} value={quantity} onChange={(e) => setQuantity(e.target.value)} /></label>
      <button type="submit" disabled={!Number(quantity) || move.isPending}>{t("common.save")}</button>
      <button type="button" className="secondary" onClick={onCancel}>{t("common.cancel")}</button>
      <ErrorText error={move.error} />
    </form>
  );
}

function ProductForm({ product, onDone, onCancel }: { product: Product | null; onDone: () => void; onCancel: () => void }) {
  const { t } = useTranslation();
  const [name, setName] = useState<{ ar: string; en?: string | null }>(product?.name ?? { ar: "" });
  const [form, setForm] = useState({
    sku: product?.sku ?? "", barcode: product?.barcode ?? "", category: product?.category ?? "OTHER", price: product ? toDecimal(product.price.amountMinor) : "", reorderLevel: String(product?.reorderLevel ?? 0), allergens: product?.allergens?.join(", ") ?? "",
  });
  const set = (patch: Partial<typeof form>) => setForm({ ...form, ...patch });
  const save = useMutation({
    mutationFn: async () => {
      const body: Product = {
        name: { ar: name.ar, en: name.en ?? undefined }, sku: form.sku, barcode: form.barcode || undefined, category: form.category, price: egp(parseMoney(form.price)!), reorderLevel: Number(form.reorderLevel),
        allergens: form.allergens.split(/[,،]/).map((x) => x.trim()).filter(Boolean),
      };
      return product ? unwrap(await api.PUT("/api/v1/addons/inventory/products/{id}", { params: { path: { id: product.id! } }, body })) : unwrap(await api.POST("/api/v1/addons/inventory/products", { body }));
    },
    onSuccess: onDone,
  });
  return (
    <form className="card inset" onSubmit={(e) => { e.preventDefault(); save.mutate(); }}>
      <NameFields value={name} onChange={setName} />
      <div className="row">
        <label className="field"><span>{t("addons.store.sku")}</span><input required dir="ltr" maxLength={60} value={form.sku} onChange={(e) => set({ sku: e.target.value })} /></label>
        <label className="field"><span>{t("addons.store.barcode")}</span><input dir="ltr" maxLength={60} value={form.barcode} onChange={(e) => set({ barcode: e.target.value })} /></label>
        <label className="field"><span>{t("addons.store.category")}</span><select value={form.category} onChange={(e) => set({ category: e.target.value as "BOOK" })}>{PRODUCT_CATEGORIES.map((c) => <option key={c} value={c}>{t(`addons.store.categories.${c}`)}</option>)}</select></label>
        <label className="field"><span>{t("addons.store.price")}</span><input required inputMode="decimal" value={form.price} onChange={(e) => set({ price: e.target.value })} /></label>
        <label className="field"><span>{t("addons.store.reorderLevel")}</span><input type="number" min={0} value={form.reorderLevel} onChange={(e) => set({ reorderLevel: e.target.value })} /></label>
      </div>
      {form.category === "FOOD" && <label className="field"><span>{t("addons.store.allergens")}</span><input value={form.allergens} onChange={(e) => set({ allergens: e.target.value })} /><small>{t("addons.store.allergensHint")}</small></label>}
      <ErrorText error={save.error} />
      <div className="actions"><button type="submit" disabled={parseMoney(form.price) === null || save.isPending}>{t("common.save")}</button><button type="button" className="secondary" onClick={onCancel}>{t("common.cancel")}</button></div>
    </form>
  );
}

function Sales() {
  const { t } = useTranslation();
  const l = useL();
  const money = useMoney();
  const when = useWhen();
  const qc = useQueryClient();
  const [day, setDay] = useState(today());
  const sales = useQuery({ queryKey: ["pos-sales", day], queryFn: async () => unwrap(await api.GET("/api/v1/addons/pos/sales", { params: { query: { day } } })) as PosSale[] });
  const cancel = useMutation({
    mutationFn: async (v: { id: string; reason: string }) => unwrap(await api.POST("/api/v1/addons/pos/sales/{id}/void", { params: { path: { id: v.id } }, body: { reason: v.reason } })),
    onSuccess: () => { void qc.invalidateQueries({ queryKey: ["pos-sales"] }); void qc.invalidateQueries({ queryKey: ["products"] }); },
  });
  return (
    <section className="card">
      <label className="field inline"><span>{t("addons.day")}</span><input type="date" max={today()} value={day} onChange={(e) => setDay(e.target.value || today())} /></label>
      <QueryState query={sales}>
        {sales.data?.length === 0 ? <p className="muted">{t("addons.store.noSales")}</p> : (
          <table className="table">
            <thead><tr><th>{t("addons.time")}</th><th>{t("addons.store.receipt")}</th><th>{t("addons.store.products")}</th><th>{t("addons.store.total")}</th><th /></tr></thead>
            <tbody>
              {sales.data?.map((s) => (
                <tr key={s.id}>
                  <td>{when(s.at)}</td>
                  <td><bdi className="mono">{s.receiptNumber ?? "—"}</bdi>{s.chargeToLedger && <span className="badge">{t("addons.store.onAccountShort")}</span>}</td>
                  <td>{s.lines.map((x) => `${l(x.name)} × ${x.quantity}`).join("، ")}</td>
                  <td>{money(s.total)}</td>
                  <td>{s.voided ? <span className="badge">{t("addons.cancelled")}</span> : <WithReason label={t("addons.store.void")} busy={cancel.isPending} error={cancel.variables?.id === s.id ? cancel.error : null} onConfirm={(reason) => cancel.mutate({ id: s.id!, reason })} />}</td>
                </tr>
              ))}
            </tbody>
          </table>
        )}
      </QueryState>
    </section>
  );
}
