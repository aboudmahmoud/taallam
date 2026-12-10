import { useState } from "react";
import { useTranslation } from "react-i18next";
import { useMutation, useQuery, useQueryClient } from "@tanstack/react-query";
import { api, unwrap, uploadFile, type Schemas } from "../../api/client";
import { BranchPicker, ErrorText, QueryState, today, useBranch, useDateFormat } from "../../components/ui";
import { localized } from "../../i18n";
import { normalizePhone } from "../../lib/phone";
import { useChildren, useNurseryClasses, type PickupAuthorization } from "../../lib/nursery";
import { Photo } from "./NurseryPage";
import { formatTime } from "../../lib/time";

/** The gate (R31.2): choose the child, choose who came, check a code or the photo, and release. */
export function PickupPage() {
  const { t, i18n } = useTranslation();
  const qc = useQueryClient();
  const { branches, branchId, setBranchId } = useBranch();
  const classes = useNurseryClasses(branchId);
  const [classId, setClassId] = useState("");
  const cls = classId || classes.data?.[0]?.id || "";
  const children = useChildren(cls || null);
  const [studentId, setStudentId] = useState("");
  const child = children.data?.find((c) => c.id === studentId);
  const pickups = useQuery({ queryKey: ["nursery", "pickups"], queryFn: async () => unwrap(await api.GET("/api/v1/nursery/pickups", { params: { query: { day: today() } } })) as Schemas["Pickup"][] });
  const gone = new Map(pickups.data?.map((p) => [p.studentId, p]));
  return (
    <>
      <div className="page-head">
        <h1>{t("nursery.pickupTitle")}</h1>
        <div className="filters">
          <BranchPicker branches={branches} value={branchId} onChange={setBranchId} />
          <label className="field inline"><span>{t("nursery.class")}</span>
            <select value={cls} onChange={(e) => { setClassId(e.target.value); setStudentId(""); }}>{classes.data?.map((c) => <option key={c.id} value={c.id}>{localized(c.name, i18n.language)}</option>)}</select>
          </label>
        </div>
      </div>
      <section className="card">
        <QueryState query={children}>
          <ul className="list">
            {children.data?.map((c) => {
              const p = gone.get(c.id!);
              return (
                <li key={c.id}>
                  <span>{localized(c.fullName, i18n.language)}</span>
                  {p ? <span className="badge ok">{t("nursery.releasedTo", { name: p.personName, time: formatTime(p.at, i18n.language) })}</span>
                    : <button className="secondary" aria-pressed={studentId === c.id} onClick={() => setStudentId(c.id!)}>{t("nursery.release")}</button>}
                </li>
              );
            })}
          </ul>
        </QueryState>
      </section>
      {child && !gone.has(child.id!) && <Release key={child.id} studentId={child.id!} name={localized(child.fullName, i18n.language)} onDone={() => { setStudentId(""); void qc.invalidateQueries({ queryKey: ["nursery", "pickups"] }); }} />}
    </>
  );
}

function useAuthorizations(studentId: string) {
  return useQuery({
    queryKey: ["nursery", "authorizations", studentId],
    queryFn: async () => unwrap(await api.GET("/api/v1/nursery/pickup-authorizations", { params: { query: { studentId } } })) as PickupAuthorization[],
  });
}

function Release({ studentId, name, onDone }: { studentId: string; name: string; onDone: () => void }) {
  const { t } = useTranslation();
  const people = useAuthorizations(studentId);
  const [who, setWho] = useState<PickupAuthorization | null>(null);
  const [code, setCode] = useState("");
  const send = useMutation({
    mutationFn: async () => unwrap(await api.POST("/api/v1/nursery/pickup-authorizations/{id}/code", { params: { path: { id: who!.id! } }, body: { studentId } })),
  });
  const verify = useMutation({
    mutationFn: async (method: "OTP" | "PHOTO") => unwrap(await api.POST("/api/v1/nursery/pickups", { body: { studentId, authorizationId: who!.id!, method, ...(method === "OTP" ? { code } : {}) } })),
    onSuccess: onDone,
  });
  return (
    <section className="card" aria-label={t("nursery.whoCame", { name })}>
      <h2>{t("nursery.whoCame", { name })}</h2>
      <QueryState query={people}>
        {people.data?.length === 0 && <p className="error">{t("nursery.nobodyAuthorized")}</p>}
        <div className="chips">
          {people.data?.map((p) => <label key={p.id} className="check"><input type="radio" name="who" checked={who?.id === p.id} onChange={() => { setWho(p); setCode(""); send.reset(); verify.reset(); }} />{p.fullName}{p.relation && <small className="muted"> ({t(`relation.${p.relation}`, { defaultValue: p.relation })})</small>}</label>)}
        </div>
        {who && (
          <>
            {who.photoFileId && <div><Photo fileId={who.photoFileId} /><button disabled={verify.isPending} onClick={() => verify.mutate("PHOTO")}>{t("nursery.photoMatches")}</button></div>}
            <form className="row end" onSubmit={(e) => { e.preventDefault(); verify.mutate("OTP"); }}>
              <button type="button" className="secondary" disabled={send.isPending} onClick={() => send.mutate()}>{send.isSuccess ? t("nursery.resendCode") : t("nursery.sendCode")}</button>
              <label className="field"><span>{t("nursery.code")}</span><input required dir="ltr" inputMode="numeric" maxLength={6} value={code} onChange={(e) => setCode(e.target.value.replace(/\D/g, ""))} /></label>
              <button type="submit" disabled={code.length !== 6 || verify.isPending}>{t("nursery.verify")}</button>
            </form>
            {send.isSuccess && <p className="hint" role="status">{t("nursery.codeSent")}</p>}
          </>
        )}
        <ErrorText error={verify.error ?? send.error} />
      </QueryState>
    </section>
  );
}

/** The guardian's list of who may collect the child. Guardians themselves come from the child's file. */
export function Authorizations({ studentId, canManage }: { studentId: string; canManage: boolean }) {
  const { t } = useTranslation();
  const date = useDateFormat();
  const qc = useQueryClient();
  const list = useAuthorizations(studentId);
  const refresh = () => qc.invalidateQueries({ queryKey: ["nursery", "authorizations", studentId] });
  const empty = { fullName: "", relation: "", phone: "", validTo: "" };
  const [form, setForm] = useState(empty);
  const [photo, setPhoto] = useState<File | null>(null);
  const [code, setCode] = useState<{ id: string; code: string } | null>(null);
  const add = useMutation({
    mutationFn: async () =>
      unwrap(await api.POST("/api/v1/nursery/pickup-authorizations", {
        body: {
          studentId, fullName: form.fullName, phone: normalizePhone(form.phone) ?? form.phone, ...(form.relation ? { relation: form.relation } : {}), ...(form.validTo ? { validTo: form.validTo } : {}),
          ...(photo ? { photoFileId: await uploadFile(photo, "NURSERY_PHOTO") } : {}),
        },
      })),
    onSuccess: () => { setForm(empty); setPhoto(null); void refresh(); },
  });
  const remove = useMutation({ mutationFn: async (id: string) => unwrap(await api.DELETE("/api/v1/nursery/pickup-authorizations/{id}", { params: { path: { id } } })), onSuccess: refresh });
  const send = useMutation({
    mutationFn: async (id: string) => ({ id, ...(unwrap(await api.POST("/api/v1/nursery/pickup-authorizations/{id}/code", { params: { path: { id } }, body: { studentId } })) as { code?: string | null }) }),
    onSuccess: (r) => setCode(r.code ? { id: r.id, code: r.code } : null),
  });
  return (
    <section className="card" aria-label={t("nursery.authorized")}>
      <h2>{t("nursery.authorized")}</h2>
      <p className="muted">{t("nursery.authorizedHint")}</p>
      <QueryState query={list}>
        <ul className="list">
          {list.data?.map((p) => (
            <li key={p.id}>
              <span>{p.fullName} <bdi dir="ltr" className="muted">{p.phone}</bdi>{p.validTo && <small className="muted"> · {t("nursery.until", { date: date(p.validTo) })}</small>}{code && code.id === p.id && <strong className="mono" role="status"> {code.code}</strong>}</span>
              <span className="actions">
                <button className="link" disabled={send.isPending} onClick={() => send.mutate(p.id!)}>{t("nursery.sendCode")}</button>
                {canManage && p.source === "ADDED" && <button className="link" disabled={remove.isPending} onClick={() => remove.mutate(p.id!)}>{t("common.remove")}</button>}
              </span>
            </li>
          ))}
        </ul>
      </QueryState>
      {canManage && (
        <form className="row end" onSubmit={(e) => { e.preventDefault(); add.mutate(); }}>
          <label className="field"><span>{t("common.name")}</span><input required maxLength={120} value={form.fullName} onChange={(e) => setForm({ ...form, fullName: e.target.value })} /></label>
          <label className="field"><span>{t("nursery.relation")}</span><input maxLength={60} value={form.relation} onChange={(e) => setForm({ ...form, relation: e.target.value })} /></label>
          <label className="field"><span>{t("nursery.phone")}</span><input required type="tel" dir="ltr" value={form.phone} onChange={(e) => setForm({ ...form, phone: e.target.value })} /></label>
          <label className="field"><span>{t("nursery.validTo")}</span><input type="date" min={today()} value={form.validTo} onChange={(e) => setForm({ ...form, validTo: e.target.value })} /></label>
          <label className="field"><span>{t("nursery.photo")}</span><input type="file" accept="image/jpeg,image/png" onChange={(e) => setPhoto(e.target.files?.[0] ?? null)} /></label>
          <button type="submit" disabled={add.isPending}>{t("common.add")}</button>
        </form>
      )}
      <ErrorText error={add.error ?? remove.error ?? send.error} />
    </section>
  );
}
