import { useState } from "react";
import { useTranslation } from "react-i18next";
import { useMutation, useQuery, useQueryClient } from "@tanstack/react-query";
import { api, fetchBlob, saveBlob, unwrap, uploadFile, type Schemas } from "../../api/client";
import { useAuth } from "../../auth/AuthProvider";
import { ErrorText, NameFields, QueryState } from "../../components/ui";
import { FIELD_TYPES, type FormDefinition, type FormField } from "../../lib/addons";
import { useL, useWhen } from "./common";
import { instantOf } from "../../lib/time";

type View = { kind: "list" } | { kind: "new" } | { kind: "fill"; form: FormDefinition } | { kind: "responses"; form: FormDefinition };

/** M34 forms and surveys: answer what is open to you; managers build forms and read the answers. */
export function FormsPage() {
  const { t } = useTranslation();
  const { can } = useAuth();
  const l = useL();
  const when = useWhen();
  const qc = useQueryClient();
  const [view, setView] = useState<View>({ kind: "list" });
  const forms = useQuery({ queryKey: ["forms"], queryFn: async () => unwrap(await api.GET("/api/v1/addons/forms")) as FormDefinition[] });
  const refresh = () => qc.invalidateQueries({ queryKey: ["forms"] });
  const close = useMutation({ mutationFn: async (id: string) => unwrap(await api.POST("/api/v1/addons/forms/{id}/close", { params: { path: { id } } })), onSuccess: refresh });
  const back = () => { setView({ kind: "list" }); void refresh(); };
  if (view.kind === "new") return <Builder onDone={back} />;
  if (view.kind === "fill") return <Fill form={view.form} onDone={back} />;
  if (view.kind === "responses") return <Responses form={view.form} onBack={back} />;
  return (
    <>
      <div className="page-head"><h1>{t("addons.forms.title")}</h1>{can("addons:forms:manage") && <button onClick={() => setView({ kind: "new" })}>{t("addons.forms.new")}</button>}</div>
      <section className="card">
        <ErrorText error={close.error} />
        <QueryState query={forms}>
          {forms.data?.length === 0 && <p className="muted">{t("addons.forms.empty")}</p>}
          <ul className="list">
            {forms.data?.map((f) => (
              <li key={f.id}>
                <span>
                  <strong>{l(f.title)}</strong> {f.anonymous && <span className="badge">{t("addons.forms.anonymous")}</span>}{!f.open && <span className="badge">{t("addons.forms.closed")}</span>}
                  {f.closesAt && f.open && <small className="muted"> · {t("addons.forms.until", { time: when(f.closesAt) })}</small>}
                  {f.responses != null && <small className="muted"> · {t("addons.forms.count", { count: f.responses })}</small>}
                </span>
                <span className="actions">
                  {f.answered ? <span className="badge ok">{t("addons.forms.answered")}</span> : f.open && can("addons:forms:respond") && <button onClick={() => setView({ kind: "fill", form: f })}>{t("addons.forms.answer")}</button>}
                  {f.canSeeResponses && <button className="secondary" onClick={() => setView({ kind: "responses", form: f })}>{t("addons.forms.responses")}</button>}
                  {f.open && can("addons:forms:manage") && <button className="link" disabled={close.isPending} onClick={() => close.mutate(f.id!)}>{t("common.close")}</button>}
                </span>
              </li>
            ))}
          </ul>
        </QueryState>
      </section>
    </>
  );
}

function Fill({ form, onDone }: { form: FormDefinition; onDone: () => void }) {
  const { t } = useTranslation();
  const l = useL();
  const [answers, setAnswers] = useState<Record<string, unknown>>({});
  const [files, setFiles] = useState<Record<string, File>>({});
  const set = (key: string, value: unknown) => setAnswers({ ...answers, [key]: value });
  const send = useMutation({
    mutationFn: async () => {
      const uploaded: Record<string, string> = {};
      for (const [key, file] of Object.entries(files)) uploaded[key] = await uploadFile(file, "DOCUMENT");
      const given = Object.fromEntries(Object.entries({ ...answers, ...uploaded }).filter(([, v]) => v !== "" && v !== undefined && !(Array.isArray(v) && v.length === 0)));
      return unwrap(await api.POST("/api/v1/addons/forms/{id}/responses", { params: { path: { id: form.id! } }, body: { answers: given } }));
    },
    onSuccess: onDone,
  });
  // A required choice of several has no browser check of its own.
  const missing = form.fields.some((f) => f.required && f.type === "MULTI" && !((answers[f.key] as number[] | undefined) ?? []).length);
  return (
    <form className="card" onSubmit={(e) => { e.preventDefault(); send.mutate(); }}>
      <h1>{l(form.title)}</h1>
      {form.anonymous && <p className="hint">{t("addons.forms.anonymousHint")}</p>}
      {form.fields.map((f) => <Field key={f.key} field={f} value={answers[f.key]} onChange={(v) => set(f.key, v)} onFile={(file) => setFiles((x) => { const { [f.key]: _, ...rest } = x; return file ? { ...rest, [f.key]: file } : rest; })} />)}
      <ErrorText error={send.error} />
      <div className="actions"><button type="submit" disabled={missing || send.isPending}>{t("addons.forms.send")}</button><button type="button" className="secondary" onClick={onDone}>{t("common.cancel")}</button></div>
    </form>
  );
}

function Field({ field: f, value, onChange, onFile }: { field: FormField; value: unknown; onChange: (v: unknown) => void; onFile: (f: File | null) => void }) {
  const { t } = useTranslation();
  const l = useL();
  const label = <>{l(f.label)}{f.required && <span aria-hidden="true"> *</span>}</>;
  const choices = f.type === "RATING" || f.type === "LIKERT" ? [1, 2, 3, 4, 5].map((n) => ({ value: n, text: f.type === "LIKERT" ? t(`addons.forms.likert.${n}`) : String(n) })) : (f.options ?? []).map((o, i) => ({ value: i, text: l(o) }));
  if (f.type === "SINGLE" || f.type === "RATING" || f.type === "LIKERT") {
    return (
      <fieldset><legend>{label}</legend>
        <div className="chips">{choices.map((c) => <label key={c.value} className="check"><input type="radio" name={f.key} required={f.required} checked={value === c.value} onChange={() => onChange(c.value)} />{c.text}</label>)}</div>
      </fieldset>
    );
  }
  if (f.type === "MULTI") {
    const chosen = (value as number[] | undefined) ?? [];
    return (
      <fieldset><legend>{label}</legend>
        <div className="chips">{choices.map((c) => <label key={c.value} className="check"><input type="checkbox" checked={chosen.includes(c.value)} onChange={() => onChange(chosen.includes(c.value) ? chosen.filter((x) => x !== c.value) : [...chosen, c.value])} />{c.text}</label>)}</div>
      </fieldset>
    );
  }
  const text = (value as string | number | undefined) ?? "";
  return (
    <label className="field"><span>{label}</span>
      {f.type === "TEXTAREA" ? <textarea rows={4} maxLength={4000} required={f.required} value={text} onChange={(e) => onChange(e.target.value)} />
        : f.type === "FILE" ? <input type="file" required={f.required} onChange={(e) => onFile(e.target.files?.[0] ?? null)} />
        : f.type === "NUMBER" ? <input type="number" step="any" required={f.required} value={text} onChange={(e) => onChange(e.target.value === "" ? undefined : Number(e.target.value))} />
        : <input type={f.type === "DATE" ? "date" : "text"} maxLength={500} required={f.required} value={text} onChange={(e) => onChange(e.target.value)} />}
    </label>
  );
}

function Responses({ form, onBack }: { form: FormDefinition; onBack: () => void }) {
  const { t } = useTranslation();
  const l = useL();
  const report = useQuery({
    queryKey: ["forms", form.id, "responses"],
    retry: false,
    queryFn: async () => unwrap(await api.GET("/api/v1/addons/forms/{id}/responses", { params: { path: { id: form.id! } } })) as Schemas["TabularReport"],
  });
  const download = useMutation({
    mutationFn: async (format: "XLSX" | "PDF") => { const f = await fetchBlob(`/api/v1/addons/forms/${form.id}/responses?format=${format}`); saveBlob(f.blob, f.fileName ?? `responses.${format.toLowerCase()}`); },
  });
  const cell = (v: unknown) => (v === null || v === undefined ? "—" : Array.isArray(v) ? v.join("، ") : String(v));
  const columns = report.data?.columns ?? [];
  const totals = report.data?.totals ?? {};
  return (
    <>
      <div className="page-head">
        <h1>{l(form.title)}</h1>
        <div className="actions">
          {report.data && <><button className="secondary" disabled={download.isPending} onClick={() => download.mutate("XLSX")}>Excel</button><button className="secondary" disabled={download.isPending} onClick={() => download.mutate("PDF")}>PDF</button></>}
          <button className="secondary" onClick={onBack}>{t("addons.back")}</button>
        </div>
      </div>
      <section className="card" style={{ overflowX: "auto" }}>
        <ErrorText error={download.error} />
        <QueryState query={report}>
          <table className="table">
            <thead><tr>{columns.map((c) => <th key={c.key}>{l(c.label)}</th>)}</tr></thead>
            <tbody>{report.data?.rows?.map((r, i) => <tr key={i}>{columns.map((c) => <td key={c.key}>{cell(r[c.key!])}</td>)}</tr>)}</tbody>
            {Object.keys(totals).length > 0 && <tfoot><tr>{columns.map((c, i) => <th key={c.key}>{totals[c.key!] !== undefined ? cell(totals[c.key!]) : i === 0 ? t("addons.forms.average") : ""}</th>)}</tr></tfoot>}
          </table>
          {report.data?.rows?.length === 0 && <p className="muted">{t("addons.forms.noResponses")}</p>}
        </QueryState>
      </section>
    </>
  );
}

const AUDIENCE = ["PARENT", "STUDENT", "TEACHER", "STAFF"] as const;
type Draft = { label: { ar: string; en?: string }; type: FormField["type"]; required: boolean; options: string };

function Builder({ onDone }: { onDone: () => void }) {
  const { t } = useTranslation();
  const [title, setTitle] = useState<{ ar: string; en?: string }>({ ar: "" });
  const [anonymous, setAnonymous] = useState(false);
  const [audience, setAudience] = useState<(typeof AUDIENCE)[number][]>(["PARENT"]);
  const [closesAt, setClosesAt] = useState("");
  const [fields, setFields] = useState<Draft[]>([{ label: { ar: "" }, type: "RATING", required: true, options: "" }]);
  const setField = (i: number, p: Partial<Draft>) => setFields(fields.map((f, n) => (n === i ? { ...f, ...p } : f)));
  const save = useMutation({
    mutationFn: async () =>
      unwrap(await api.POST("/api/v1/addons/forms", {
        body: {
          kind: anonymous ? "SURVEY" : "FORM", title, anonymous, audience, closesAt: closesAt ? instantOf(closesAt) : undefined,
          fields: fields.map((f, i) => ({
            key: `q${i + 1}`, type: f.type, label: f.label, required: f.required,
            ...(f.type === "SINGLE" || f.type === "MULTI" ? { options: f.options.split("\n").map((x) => x.trim()).filter(Boolean).map((ar) => ({ ar })) } : {}),
          })),
        },
      })),
    onSuccess: onDone,
  });
  return (
    <form onSubmit={(e) => { e.preventDefault(); save.mutate(); }}>
      <section className="card">
        <h1>{t("addons.forms.new")}</h1>
        <NameFields value={title} onChange={setTitle} />
        <div className="chips" role="group" aria-label={t("addons.forms.audience")}>
          <span className="muted">{t("addons.forms.audience")}</span>
          {AUDIENCE.map((a) => <label key={a} className="check"><input type="checkbox" checked={audience.includes(a)} onChange={() => setAudience(audience.includes(a) ? audience.filter((x) => x !== a) : [...audience, a])} />{t(`addons.forms.audiences.${a}`)}</label>)}
        </div>
        <label className="check"><input type="checkbox" checked={anonymous} onChange={(e) => setAnonymous(e.target.checked)} />{t("addons.forms.makeAnonymous")}</label>
        <label className="field"><span>{t("addons.forms.closesAt")}</span><input type="datetime-local" value={closesAt} onChange={(e) => setClosesAt(e.target.value)} /></label>
      </section>
      {fields.map((f, i) => (
        <fieldset key={i}><legend>{t("addons.forms.questionN", { n: i + 1 })}</legend>
          <NameFields value={f.label} onChange={(label) => setField(i, { label })} />
          <div className="row end">
            <label className="field"><span>{t("addons.forms.type")}</span><select value={f.type} onChange={(e) => setField(i, { type: e.target.value as "TEXT" })}>{FIELD_TYPES.filter((x) => !(anonymous && x === "FILE")).map((x) => <option key={x} value={x}>{t(`addons.forms.types.${x}`)}</option>)}</select></label>
            <label className="check"><input type="checkbox" checked={f.required} onChange={(e) => setField(i, { required: e.target.checked })} />{t("addons.forms.required")}</label>
            {fields.length > 1 && <button type="button" className="link" onClick={() => setFields(fields.filter((_, n) => n !== i))}>{t("common.remove")}</button>}
          </div>
          {(f.type === "SINGLE" || f.type === "MULTI") && <label className="field"><span>{t("addons.forms.options")}</span><textarea required rows={3} value={f.options} onChange={(e) => setField(i, { options: e.target.value })} /></label>}
        </fieldset>
      ))}
      <button type="button" className="secondary" onClick={() => setFields([...fields, { label: { ar: "" }, type: "TEXT", required: false, options: "" }])}>{t("addons.forms.addQuestion")}</button>
      <ErrorText error={save.error} />
      <div className="actions"><button type="submit" disabled={audience.length === 0 || save.isPending}>{t("addons.forms.publish")}</button><button type="button" className="secondary" onClick={onDone}>{t("common.cancel")}</button></div>
    </form>
  );
}
