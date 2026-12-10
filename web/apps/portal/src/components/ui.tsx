import { useTranslation } from "react-i18next";
import { useQuery } from "@tanstack/react-query";
import { useEffect, useState, type ReactNode } from "react";
import { api, ApiError, unwrap, type Schemas } from "../api/client";
import { localized } from "../i18n";
import { formatInstant, schoolToday } from "../lib/time";

/** A localized message for an error: the problem code's translation, else the server's detail. */
export function ErrorText({ error }: { error: unknown }) {
  const { t } = useTranslation();
  if (!error) return null;
  const message =
    error instanceof ApiError
      ? t(`errors.${error.code}`, { defaultValue: error.problem?.detail ?? t("errors.unknown") })
      : error instanceof TypeError
        ? t("errors.network")
        : t("errors.unknown");
  return <p className="error" role="alert">{message}</p>;
}

/** Shows the right state for a query: loading, error with retry, or the children. */
export function QueryState({ query, children }: { query: { isPending: boolean; error: unknown; refetch: () => unknown }; children: ReactNode }) {
  const { t } = useTranslation();
  if (query.isPending) return <p className="muted">{t("common.loading")}</p>;
  if (query.error) {
    return (
      <div>
        <ErrorText error={query.error} />
        <button className="secondary" onClick={() => void query.refetch()}>{t("common.retry")}</button>
      </div>
    );
  }
  return <>{children}</>;
}

/** Arabic + English name inputs for a LocalizedText. */
export function NameFields({ value, onChange, required = true }: { value: { ar: string; en?: string | null }; onChange: (v: { ar: string; en?: string }) => void; required?: boolean }) {
  const { t } = useTranslation();
  return (
    <div className="row">
      <label className="field">
        <span>{t("common.nameAr")}</span>
        <input dir="rtl" required={required} value={value.ar} onChange={(e) => onChange({ ar: e.target.value, en: value.en ?? undefined })} />
      </label>
      <label className="field">
        <span>{t("common.nameEn")}</span>
        <input dir="ltr" value={value.en ?? ""} onChange={(e) => onChange({ ar: value.ar, en: e.target.value || undefined })} />
      </label>
    </div>
  );
}

export type Branch = Schemas["Branch"];

/** The branches the user can see; the selected one is remembered for the session. */
export function useBranch() {
  const query = useQuery({ queryKey: ["branches"], queryFn: async () => unwrap(await api.GET("/api/v1/branches")) as Branch[] });
  const [selected, setSelected] = useState<string | null>(() => sessionStorage.getItem("taallam.branch"));
  const branches = query.data ?? [];
  const branchId = branches.some((b) => b.id === selected) ? selected : (branches[0]?.id ?? null);
  useEffect(() => {
    if (branchId) sessionStorage.setItem("taallam.branch", branchId);
  }, [branchId]);
  return { query, branches, branchId, setBranchId: setSelected };
}

export function BranchPicker({ branches, value, onChange }: { branches: Branch[]; value: string | null; onChange: (id: string) => void }) {
  const { t, i18n } = useTranslation();
  if (branches.length < 2) return null;
  return (
    <label className="field inline">
      <span>{t("common.branch")}</span>
      <select value={value ?? ""} onChange={(e) => onChange(e.target.value)}>
        {branches.map((b) => <option key={b.id} value={b.id}>{localized(b.name, i18n.language)}</option>)}
      </select>
    </label>
  );
}

/** Formats dates in the user's language (Arabic-Egypt or English-GB); an instant gives its date at the institution. */
export function useDateFormat() {
  const { i18n } = useTranslation();
  const f = new Intl.DateTimeFormat(i18n.language === "ar" ? "ar-EG" : "en-GB", { dateStyle: "medium", timeZone: "UTC" });
  return (iso: string | null | undefined) =>
    !iso ? "—" : iso.length === 10 ? f.format(new Date(`${iso}T00:00:00Z`)) : formatInstant(iso, i18n.language, { dateStyle: "medium" });
}

/** Today's date at the institution, whatever the device's clock zone is. */
export const today = schoolToday;
