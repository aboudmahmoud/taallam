import { useEffect, useState } from "react";
import { useTranslation } from "react-i18next";
import { useMutation, useQuery, useQueryClient } from "@tanstack/react-query";
import { api, unwrap } from "../../api/client";
import { useAuth } from "../../auth/AuthProvider";
import { ErrorText, QueryState, today, useDateFormat } from "../../components/ui";
import { egp, type LibraryItem, type LibraryLoan } from "../../lib/addons";
import { parseMoney, toDecimal } from "../../lib/money";
import { addDays } from "../../lib/schedule";
import { PersonPicker, Tabs, useL, useMoney, type Person } from "./common";

/** M34 library: the catalogue, loans and late-return fines. Families see the catalogue and their own loans. */
export function SchoolLibraryPage() {
  const { t } = useTranslation();
  const { can } = useAuth();
  const manage = can("addons:library:manage");
  const tabs: ("catalog" | "loans" | "settings")[] = ["catalog", "loans", ...(manage ? (["settings"] as const) : [])];
  const [tab, setTab] = useState(tabs[0]!);
  return (
    <>
      <div className="page-head"><h1>{t("addons.library.title")}</h1></div>
      <Tabs tabs={tabs} value={tab} onChange={setTab} label={(x) => t(`addons.library.tab.${x}`)} />
      {tab === "catalog" && <Catalog manage={manage} />}
      {tab === "loans" && <Loans manage={manage} />}
      {tab === "settings" && <Settings />}
    </>
  );
}

function Catalog({ manage }: { manage: boolean }) {
  const { t } = useTranslation();
  const qc = useQueryClient();
  const [q, setQ] = useState("");
  const [editing, setEditing] = useState<LibraryItem | "new" | null>(null);
  const items = useQuery({ queryKey: ["library-items", q], queryFn: async () => (unwrap(await api.GET("/api/v1/addons/library/items", { params: { query: { q: q.trim() || undefined, limit: 50 } } })).items ?? []) as LibraryItem[] });
  const refresh = () => qc.invalidateQueries({ queryKey: ["library-items"] });
  const mark = useMutation({
    mutationFn: async (v: { barcode: string; status: "AVAILABLE" | "LOST" | "DAMAGED" }) =>
      unwrap(await api.POST("/api/v1/addons/library/copies/{barcode}/status", { params: { path: { barcode: v.barcode } }, body: { status: v.status } })),
    onSuccess: refresh,
  });
  return (
    <section className="card">
      <div className="row end">
        <label className="field grow"><span>{t("addons.library.search")}</span><input type="search" value={q} onChange={(e) => setQ(e.target.value)} /></label>
        {manage && <button onClick={() => setEditing("new")}>{t("addons.library.newItem")}</button>}
      </div>
      {editing && <ItemForm key={editing === "new" ? "new" : editing.id} item={editing === "new" ? null : editing} onDone={() => { setEditing(null); void refresh(); }} onCancel={() => setEditing(null)} />}
      <ErrorText error={mark.error} />
      <QueryState query={items}>
        {items.data?.length === 0 && <p className="muted">{t("addons.library.empty")}</p>}
        <ul className="item-list">
          {items.data?.map((i) => {
            const free = i.copies?.filter((c) => c.status === "AVAILABLE").length ?? 0;
            return (
              <li key={i.id}>
                <strong>{i.title}</strong> <span className="muted">{i.authors?.join("، ")}{i.isbn && ` · ${i.isbn}`}</span>{" "}
                <span className={free ? "badge ok" : "badge"}>{t("addons.library.available", { free, total: i.copies?.length ?? 0 })}</span>
                {manage && <button className="link" onClick={() => setEditing(i)}>{t("common.edit")}</button>}
                {manage && (
                  <div className="chips small">
                    {i.copies?.map((c) => (
                      <label key={c.barcode} className="check"><bdi className="mono">{c.barcode}</bdi>
                        {c.status === "ON_LOAN" ? <span className="badge">{t("addons.library.status.ON_LOAN")}</span> : (
                          <select aria-label={t("addons.library.copyStatus", { barcode: c.barcode })} value={c.status} disabled={mark.isPending} onChange={(e) => mark.mutate({ barcode: c.barcode!, status: e.target.value as "AVAILABLE" })}>
                            {(["AVAILABLE", "LOST", "DAMAGED"] as const).map((s) => <option key={s} value={s}>{t(`addons.library.status.${s}`)}</option>)}
                          </select>
                        )}
                      </label>
                    ))}
                  </div>
                )}
              </li>
            );
          })}
        </ul>
      </QueryState>
    </section>
  );
}

function ItemForm({ item, onDone, onCancel }: { item: LibraryItem | null; onDone: () => void; onCancel: () => void }) {
  const { t } = useTranslation();
  const [form, setForm] = useState({ title: item?.title ?? "", authors: item?.authors?.join(", ") ?? "", isbn: item?.isbn ?? "", language: item?.language ?? "ar", barcodes: item?.copies?.map((c) => c.barcode).join("\n") ?? "" });
  const list = (s: string, by: RegExp) => s.split(by).map((x) => x.trim()).filter(Boolean);
  const save = useMutation({
    mutationFn: async () => {
      const body: LibraryItem = { title: form.title, authors: list(form.authors, /[,،]/), isbn: form.isbn || undefined, language: form.language as "ar" | "en", copies: list(form.barcodes, /\s+/).map((barcode) => ({ barcode })) };
      return item ? unwrap(await api.PUT("/api/v1/addons/library/items/{id}", { params: { path: { id: item.id! } }, body })) : unwrap(await api.POST("/api/v1/addons/library/items", { body }));
    },
    onSuccess: onDone,
  });
  return (
    <form className="card inset" onSubmit={(e) => { e.preventDefault(); save.mutate(); }}>
      <div className="row">
        <label className="field grow"><span>{t("addons.library.bookTitle")}</span><input required maxLength={300} value={form.title} onChange={(e) => setForm({ ...form, title: e.target.value })} /></label>
        <label className="field"><span>{t("addons.library.authors")}</span><input value={form.authors} onChange={(e) => setForm({ ...form, authors: e.target.value })} /></label>
        <label className="field"><span>ISBN</span><input dir="ltr" maxLength={20} value={form.isbn} onChange={(e) => setForm({ ...form, isbn: e.target.value })} /></label>
        <label className="field"><span>{t("addons.language")}</span><select value={form.language} onChange={(e) => setForm({ ...form, language: e.target.value as "ar" })}><option value="ar">العربية</option><option value="en">English</option></select></label>
      </div>
      <label className="field"><span>{t("addons.library.barcodes")}</span><textarea rows={3} dir="ltr" value={form.barcodes} onChange={(e) => setForm({ ...form, barcodes: e.target.value })} /></label>
      <ErrorText error={save.error} />
      <div className="actions"><button type="submit" disabled={save.isPending}>{t("common.save")}</button><button type="button" className="secondary" onClick={onCancel}>{t("common.cancel")}</button></div>
    </form>
  );
}

function Loans({ manage }: { manage: boolean }) {
  const { t } = useTranslation();
  const l = useL();
  const money = useMoney();
  const date = useDateFormat();
  const qc = useQueryClient();
  const [filter, setFilter] = useState<"open" | "overdue" | "all">("open");
  const [barcode, setBarcode] = useState("");
  const [kind, setKind] = useState<"student" | "staff">("student");
  const [who, setWho] = useState<Person | null>(null);
  const [dueOn, setDueOn] = useState(addDays(today(), 14));
  const loans = useQuery({
    queryKey: ["library-loans", filter],
    queryFn: async () => unwrap(await api.GET("/api/v1/addons/library/loans", { params: { query: { open: filter === "open", overdue: filter === "overdue" } } })) as LibraryLoan[],
  });
  const refresh = () => { void qc.invalidateQueries({ queryKey: ["library-loans"] }); void qc.invalidateQueries({ queryKey: ["library-items"] }); };
  const lend = useMutation({
    mutationFn: async () => unwrap(await api.POST("/api/v1/addons/library/loans", { body: { itemCopyBarcode: barcode.trim(), borrowerId: who!.id, dueOn } })),
    onSuccess: () => { setBarcode(""); refresh(); },
  });
  const giveBack = useMutation({ mutationFn: async (id: string) => unwrap(await api.POST("/api/v1/addons/library/loans/{id}/return", { params: { path: { id } } })) as LibraryLoan, onSuccess: refresh });
  return (
    <>
      {manage && (
        <form className="card" onSubmit={(e) => { e.preventDefault(); lend.mutate(); }}>
          <h2>{t("addons.library.lend")}</h2>
          <div className="row end">
            <label className="field"><span>{t("addons.library.borrowerType")}</span>
              <select value={kind} onChange={(e) => { setKind(e.target.value as "staff"); setWho(null); }}><option value="student">{t("addons.student")}</option><option value="staff">{t("addons.staffMember")}</option></select>
            </label>
            <PersonPicker kind={kind} label={t("addons.library.borrower")} value={who} onChange={setWho} />
            <label className="field"><span>{t("addons.library.barcode")}</span><input required dir="ltr" value={barcode} onChange={(e) => setBarcode(e.target.value)} /></label>
            <label className="field"><span>{t("addons.library.dueOn")}</span><input required type="date" min={today()} value={dueOn} onChange={(e) => setDueOn(e.target.value)} /></label>
            <button type="submit" disabled={!who || lend.isPending}>{t("addons.library.lend")}</button>
          </div>
          <ErrorText error={lend.error} />
        </form>
      )}
      <section className="card">
        <label className="field inline"><span>{t("addons.library.show")}</span>
          <select value={filter} onChange={(e) => setFilter(e.target.value as "open")}>{(["open", "overdue", "all"] as const).map((f) => <option key={f} value={f}>{t(`addons.library.filter.${f}`)}</option>)}</select>
        </label>
        {giveBack.data?.fine && <p className="hint" role="status">{t("addons.library.fined", { amount: money(giveBack.data.fine) })}</p>}
        <ErrorText error={giveBack.error} />
        <QueryState query={loans}>
          {loans.data?.length === 0 ? <p className="muted">{t("addons.library.noLoans")}</p> : (
            <table className="table">
              <thead><tr><th>{t("addons.library.bookTitle")}</th><th>{t("addons.library.borrower")}</th><th>{t("addons.library.dueOn")}</th><th>{t("addons.library.state")}</th><th /></tr></thead>
              <tbody>
                {loans.data?.map((x) => (
                  <tr key={x.id} className={x.overdueDays > 0 && !x.returnedOn ? "overdue" : undefined}>
                    <td>{x.itemTitle} <bdi className="mono muted">{x.barcode}</bdi></td>
                    <td>{l(x.borrowerName)}</td>
                    <td>{date(x.dueOn)}</td>
                    <td>{x.returnedOn ? t("addons.library.returned", { date: date(x.returnedOn) }) : x.overdueDays > 0 ? t("addons.library.late", { count: x.overdueDays }) : t("addons.library.status.ON_LOAN")}{x.fine && ` · ${money(x.fine)}`}</td>
                    <td>{manage && !x.returnedOn && <button className="secondary" disabled={giveBack.isPending} onClick={() => giveBack.mutate(x.id)}>{t("addons.library.giveBack")}</button>}</td>
                  </tr>
                ))}
              </tbody>
            </table>
          )}
        </QueryState>
      </section>
    </>
  );
}

function Settings() {
  const { t } = useTranslation();
  const qc = useQueryClient();
  const settings = useQuery({ queryKey: ["library-settings"], queryFn: async () => unwrap(await api.GET("/api/v1/addons/library/settings")) });
  const [fine, setFine] = useState("");
  const [max, setMax] = useState("");
  useEffect(() => { if (settings.data) { setFine(toDecimal(settings.data.finePerDay.amountMinor)); setMax(String(settings.data.maxLoans)); } }, [settings.data]);
  const save = useMutation({
    mutationFn: async () => unwrap(await api.PUT("/api/v1/addons/library/settings", { body: { finePerDay: egp(parseMoney(fine)!), maxLoans: Number(max) } })),
    onSuccess: (s) => qc.setQueryData(["library-settings"], s),
  });
  return (
    <section className="card">
      <QueryState query={settings}>
        <form className="row end" onSubmit={(e) => { e.preventDefault(); save.mutate(); }}>
          <label className="field"><span>{t("addons.library.finePerDay")}</span><input required inputMode="decimal" value={fine} onChange={(e) => setFine(e.target.value)} /></label>
          <label className="field"><span>{t("addons.library.maxLoans")}</span><input required type="number" min={1} max={100} value={max} onChange={(e) => setMax(e.target.value)} /></label>
          <button type="submit" disabled={parseMoney(fine) === null || save.isPending}>{t("common.save")}</button>
          {save.isSuccess && <span className="success" role="status">{t("addons.saved")}</span>}
        </form>
        <ErrorText error={save.error} />
      </QueryState>
    </section>
  );
}
