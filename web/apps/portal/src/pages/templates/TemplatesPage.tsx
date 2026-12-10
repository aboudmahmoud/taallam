import { useEffect, useRef, useState } from "react";
import { useTranslation } from "react-i18next";
import { useMutation, useQuery, useQueryClient } from "@tanstack/react-query";
import { api, postForBlob, unwrap, type Schemas } from "../../api/client";
import { useAuth } from "../../auth/AuthProvider";
import { localized } from "../../i18n";
import { etag } from "../../lib/exams";
import { ErrorText, QueryState } from "../../components/ui";

type Template = Schemas["DocumentTemplate"];
type Kind = Schemas["DocumentTemplateKind"];
type Field = Schemas["DocumentTemplateField"];

/** M35 document templates: how the institution's own papers look when they are printed. */
export function TemplatesPage() {
  const { t, i18n } = useTranslation();
  const { can } = useAuth();
  const [open, setOpen] = useState<Template | null>(null);
  const kinds = useQuery({ queryKey: ["template-kinds"], queryFn: async () => unwrap(await api.GET("/api/v1/document-templates/kinds")) as Kind[], staleTime: Infinity });
  const list = useQuery({ queryKey: ["templates"], queryFn: async () => unwrap(await api.GET("/api/v1/document-templates")) as Template[] });
  const kindOf = (k: string) => kinds.data?.find((x) => x.kind === k);
  const start = (k: Kind, locale: "ar" | "en"): Template => ({ kind: k.kind, locale, name: localized(k.label, locale), html: k.starters[locale]?.html ?? "", css: k.starters[locale]?.css ?? "", isDefault: true });

  if (open) return <Editor start={open} kind={kindOf(open.kind)!} onDone={() => setOpen(null)} />;
  return (
    <>
      <div className="page-head"><h1>{t("templates.title")}</h1></div>
      <p className="muted">{t("templates.intro")}</p>
      <QueryState query={kinds}>
        <QueryState query={list}>
          <ul className="device-grid">
            {(kinds.data ?? []).map((k) => {
              const mine = (list.data ?? []).filter((x) => x.kind === k.kind);
              return (
                <li key={k.kind} className="card">
                  <h2>{localized(k.label, i18n.language)}</h2>
                  {!k.supported ? <p className="muted small">{localized(k.reason ?? undefined, i18n.language)}</p> : (
                    <>
                      {mine.length === 0 && <p className="muted small">{t("templates.builtIn")}</p>}
                      {mine.map((x) => (
                        <div key={x.id}>
                          <button className="link" onClick={() => setOpen(x)}>{x.name}</button> <span className="muted small">{t(`templates.lang.${x.locale}`)}</span>{" "}
                          {x.isDefault && <span className="badge ok">{t("templates.inUse")}</span>}
                        </div>
                      ))}
                      {can("common:template:update") && (
                        <div className="actions">
                          {(["ar", "en"] as const).map((l) => <button key={l} className="secondary small" aria-label={`${t(`templates.new.${l}`)}: ${localized(k.label, i18n.language)}`} onClick={() => setOpen(start(k, l))}>{t(`templates.new.${l}`)}</button>)}
                        </div>
                      )}
                    </>
                  )}
                </li>
              );
            })}
          </ul>
        </QueryState>
      </QueryState>
    </>
  );
}

function Editor({ start, kind, onDone }: { start: Template; kind: Kind; onDone: () => void }) {
  const { t, i18n } = useTranslation();
  const { can } = useAuth();
  const qc = useQueryClient();
  const [d, setD] = useState(start);
  const [confirming, setConfirming] = useState(false);
  const html = useRef<HTMLTextAreaElement>(null);
  const editable = can("common:template:update");
  const body = { kind: d.kind, locale: d.locale, name: d.name, html: d.html, css: d.css, isDefault: d.isDefault };
  const done = () => { void qc.invalidateQueries({ queryKey: ["templates"] }); onDone(); };
  const save = useMutation({
    mutationFn: async () =>
      unwrap(d.id
        ? await api.PUT("/api/v1/document-templates/{id}", { params: { path: { id: d.id }, header: etag(d.templateVersion) }, body })
        : await api.POST("/api/v1/document-templates", { body })),
    onSuccess: done,
  });
  const remove = useMutation({
    mutationFn: async () => { const r = await api.DELETE("/api/v1/document-templates/{id}", { params: { path: { id: d.id! } } }); if (!r.response.ok) unwrap(r); },
    onSuccess: done,
  });
  const [url, setUrl] = useState<string | null>(null);
  const preview = useMutation({ mutationFn: () => postForBlob("/api/v1/document-templates/preview", body), onSuccess: (blob) => setUrl(URL.createObjectURL(blob)) });
  useEffect(() => () => { if (url) URL.revokeObjectURL(url); }, [url]);

  /** Puts a field where the cursor is; a repeated part comes with its columns inside. */
  const insert = (f: Field) => {
    const text = f.key === "content" || f.key === "header" || f.key === "text" ? `{{{${f.key}}}}` : f.fields ? `{{#${f.key}}}${f.fields.map((c) => (c.fields ? `{{#${c.key}}}{{/${c.key}}}` : `{{${c.key}}}`)).join(" ")}{{/${f.key}}}` : `{{${f.key}}}`;
    const el = html.current;
    const at = el?.selectionStart ?? d.html.length;
    setD({ ...d, html: d.html.slice(0, at) + text + d.html.slice(el?.selectionEnd ?? at) });
    setTimeout(() => { el?.focus(); el?.setSelectionRange(at + text.length, at + text.length); });
  };

  return (
    <form onSubmit={(e) => { e.preventDefault(); save.mutate(); }}>
      <div className="page-head">
        <h1>{localized(kind.label, i18n.language)}</h1>
        <div className="actions">
          {editable && <button type="submit" disabled={save.isPending || !d.html.trim()}>{t("common.save")}</button>}
          <button type="button" className="secondary" disabled={preview.isPending} onClick={() => preview.mutate()}>{preview.isPending ? t("templates.printing") : t("templates.preview")}</button>
          {d.id && editable && (confirming
            ? <><button type="button" className="danger" onClick={() => remove.mutate()}>{t("templates.confirmDelete")}</button><button type="button" className="secondary" onClick={() => setConfirming(false)}>{t("common.cancel")}</button></>
            : <button type="button" className="secondary" onClick={() => setConfirming(true)}>{t("common.delete")}</button>)}
          <button type="button" className="secondary" onClick={onDone}>{t("common.close")}</button>
        </div>
      </div>
      <ErrorText error={save.error ?? remove.error ?? preview.error} />
      <div className="template-editor">
        <section className="card">
          <div className="row">
            <label className="field"><span>{t("common.name")}</span><input value={d.name ?? ""} maxLength={120} onChange={(e) => setD({ ...d, name: e.target.value })} /></label>
            <label className="check"><input type="checkbox" checked={d.isDefault ?? false} onChange={(e) => setD({ ...d, isDefault: e.target.checked })} />{t("templates.useIt")}</label>
          </div>
          <fieldset>
            <legend>{t("templates.fields")}</legend>
            <div className="chips">
              {kind.fields.map((f) => <button key={f.key} type="button" className="secondary small" title={`{{${f.key}}}`} onClick={() => insert(f)}>{localized(f.label, i18n.language)}</button>)}
            </div>
          </fieldset>
          <label className="field"><span>HTML</span><textarea ref={html} className="code" dir="ltr" spellCheck={false} rows={18} value={d.html} onChange={(e) => setD({ ...d, html: e.target.value })} /></label>
          <label className="field"><span>CSS</span><textarea className="code" dir="ltr" spellCheck={false} rows={10} value={d.css ?? ""} onChange={(e) => setD({ ...d, css: e.target.value })} /></label>
          <p className="muted small">{t("templates.rules")}</p>
        </section>
        <section className="card" aria-label={t("templates.preview")}>
          {url ? <iframe src={url} title={t("templates.preview")} /> : <p className="muted">{t("templates.previewHint")}</p>}
        </section>
      </div>
    </form>
  );
}
