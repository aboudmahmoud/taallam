import { useState, type ReactNode } from "react";
import { useTranslation } from "react-i18next";
import { useMutation, useQuery } from "@tanstack/react-query";
import { api, unwrap, type Schemas } from "../../api/client";
import { ErrorText } from "../../components/ui";
import { localized } from "../../i18n";
import { basketTotal, changeLine, egp, type BasketLine, type Product } from "../../lib/addons";
import { formatMoney } from "../../lib/money";
import { newKey } from "../../lib/teaching";
import { formatInstant } from "../../lib/time";

/** Picks the user's language out of a localized text. */
export function useL() {
  const { i18n } = useTranslation();
  return (x: { ar: string; en?: string | null } | undefined) => localized(x, i18n.language);
}

export function useMoney() {
  const { i18n } = useTranslation();
  return (m: { amountMinor: number; currency: string } | null | undefined) => formatMoney(m, i18n.language);
}

/** Date and time in the institution's zone, in the user's language. */
export function useWhen() {
  const { i18n } = useTranslation();
  return (iso: string | null | undefined) => formatInstant(iso, i18n.language);
}

export function Tabs<T extends string>({ tabs, value, onChange, label }: { tabs: T[]; value: T; onChange: (t: T) => void; label: (t: T) => string }) {
  if (tabs.length < 2) return null;
  return (
    <div className="tabs" role="tablist">
      {tabs.map((x) => <button key={x} role="tab" aria-selected={value === x} className={value === x ? "tab active" : "tab"} onClick={() => onChange(x)}>{label(x)}</button>)}
    </div>
  );
}

export type Person = { id: string; name: string };

/** Finds a student or a staff member by name or code. */
export function PersonPicker({ kind, label, value, onChange }: { kind: "student" | "staff"; label: string; value: Person | null; onChange: (p: Person | null) => void }) {
  const { t } = useTranslation();
  const l = useL();
  const [q, setQ] = useState("");
  const text = q.trim();
  const found = useQuery({
    queryKey: ["person-search", kind, text],
    enabled: text.length >= 2,
    queryFn: async () => {
      const query = { q: text, limit: 10 };
      const page = kind === "student" ? unwrap(await api.GET("/api/v1/students", { params: { query } })) : unwrap(await api.GET("/api/v1/staff", { params: { query } }));
      return ((page as { items?: (Schemas["Student"] | Schemas["Staff"])[] }).items ?? []).map((p) => ({ id: p.id!, name: l(p.fullName) }));
    },
  });
  return (
    <div className="field">
      <label className="field">
        <span>{label}</span>
        <input type="search" value={q} placeholder={value?.name ?? t("addons.searchPerson")} onChange={(e) => setQ(e.target.value)} />
      </label>
      {value && <small>{value.name} <button type="button" className="link" onClick={() => onChange(null)}>{t("common.remove")}</button></small>}
      {text.length >= 2 && (
        <ul className="item-list" aria-label={label}>
          {found.data?.map((p) => <li key={p.id}><button type="button" className="link" onClick={() => { onChange(p); setQ(""); }}>{p.name}</button></li>)}
          {found.data?.length === 0 && <li className="muted">{t("addons.nobodyFound")}</li>}
        </ul>
      )}
    </div>
  );
}

/** Product buttons and the basket they fill; Enter in the search box adds the product with that barcode. */
export function Basket({ products, lines, onChange, blocked, children }: {
  products: Product[]; lines: BasketLine[]; onChange: (l: BasketLine[]) => void; blocked?: (p: Product) => string | null; children: ReactNode;
}) {
  const { t } = useTranslation();
  const l = useL();
  const money = useMoney();
  const [q, setQ] = useState("");
  const needle = q.trim().toLowerCase();
  const shown = products.filter((p) => !needle || [p.name.ar, p.name.en, p.sku, p.barcode].some((x) => x?.toLowerCase().includes(needle)));
  return (
    <div className="split">
      <section className="card" aria-label={t("addons.store.products")}>
        <label className="field">
          <span>{t("addons.store.searchOrScan")}</span>
          <input
            type="search" value={q} onChange={(e) => setQ(e.target.value)}
            onKeyDown={(e) => {
              if (e.key !== "Enter") return;
              e.preventDefault();
              const hit = products.find((p) => p.barcode?.toLowerCase() === needle || p.sku.toLowerCase() === needle);
              if (hit && !blocked?.(hit)) { onChange(changeLine(lines, hit, 1)); setQ(""); }
            }}
          />
        </label>
        <div className="chips">
          {shown.map((p) => {
            const why = blocked?.(p) ?? null;
            return (
              <button key={p.id} type="button" className="secondary" disabled={!!why || (p.stock ?? 0) <= 0} title={why ?? undefined} onClick={() => onChange(changeLine(lines, p, 1))}>
                {l(p.name)} · {money(p.price)}{why && <small> · {why}</small>}{(p.stock ?? 0) <= 0 && <small> · {t("addons.store.soldOut")}</small>}
              </button>
            );
          })}
          {shown.length === 0 && <p className="muted">{t("addons.store.noProducts")}</p>}
        </div>
      </section>
      <section className="card" aria-label={t("addons.store.basket")}>
        <h2>{t("addons.store.basket")}</h2>
        <ul className="list">
          {lines.map((x) => (
            <li key={x.product.id}>
              <span>{l(x.product.name)} × {x.quantity}</span>
              <span className="actions">
                <button type="button" className="secondary" aria-label={t("addons.store.less", { name: l(x.product.name) })} onClick={() => onChange(changeLine(lines, x.product, -1))}>−</button>
                <button type="button" className="secondary" aria-label={t("addons.store.more", { name: l(x.product.name) })} onClick={() => onChange(changeLine(lines, x.product, 1))}>+</button>
              </span>
            </li>
          ))}
        </ul>
        <p><strong>{t("addons.store.total")}: {money(egp(basketTotal(lines)))}</strong></p>
        {children}
      </section>
    </div>
  );
}

/** Asks for a reason before something is cancelled. */
export function WithReason({ label, busy, error, onConfirm }: { label: string; busy: boolean; error?: unknown; onConfirm: (reason: string) => void }) {
  const { t } = useTranslation();
  const [open, setOpen] = useState(false);
  const [reason, setReason] = useState("");
  if (!open) return <button type="button" className="link" onClick={() => setOpen(true)}>{label}</button>;
  return (
    <form className="row end compact" onSubmit={(e) => { e.preventDefault(); onConfirm(reason); }}>
      <label className="field"><span>{t("addons.reason")}</span><input required minLength={3} maxLength={300} value={reason} onChange={(e) => setReason(e.target.value)} /></label>
      <button type="submit" disabled={busy}>{label}</button>
      <button type="button" className="secondary" onClick={() => setOpen(false)}>{t("common.cancel")}</button>
      <ErrorText error={error} />
    </form>
  );
}

/** Pays an invoice on the gateway's own page and comes back to [returnPath]. Shown only if this server has a gateway. */
export function PayOnline({ invoiceId, returnPath }: { invoiceId: string; returnPath: string }) {
  const { t } = useTranslation();
  const [key] = useState(newKey);
  const gateways = useQuery({ queryKey: ["payment-gateways"], queryFn: async () => unwrap(await api.GET("/api/v1/payment-gateways")) as { key: string; methods: ("CARD" | "WALLET" | "KIOSK")[] }[] });
  const pay = useMutation({
    mutationFn: async (g: { key: string }) =>
      unwrap(await api.POST("/api/v1/payments/online", {
        params: { header: { "Idempotency-Key": key } }, body: { invoiceIds: [invoiceId], gateway: g.key, method: "CARD", returnUrl: `${window.location.origin}${returnPath}` },
      })),
    onSuccess: (r) => { if (r.redirectUrl) window.location.assign(r.redirectUrl); },
  });
  const gateway = gateways.data?.find((g) => g.methods.includes("CARD"));
  if (gateways.isPending) return null;
  return (
    <>
      {gateway ? <button type="button" disabled={pay.isPending} onClick={() => pay.mutate(gateway)}>{t("addons.payNow")}</button> : <p className="hint">{t("addons.payAtSchool")}</p>}
      <ErrorText error={pay.error} />
    </>
  );
}
