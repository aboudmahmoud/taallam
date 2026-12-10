import { useState } from "react";
import { useTranslation } from "react-i18next";
import { useMutation, useQuery } from "@tanstack/react-query";
import { api, fetchBlob, saveBlob, unwrap, type Schemas } from "../../api/client";
import { useAuth } from "../../auth/AuthProvider";
import { localized } from "../../i18n";
import { pickYear, useClasses, useYears } from "../../lib/academic";
import { addDays, dateIn, weekStart, type Occurrence } from "../../lib/schedule";
import { ErrorText, QueryState, today, useBranch } from "../../components/ui";

type OwnerType = "ME" | "CLASS" | "TEACHER" | "ROOM";

/**
 * The week calendar (R8.3): lessons with substitutions applied, events and holidays, for the signed-in person (ME) or,
 * for staff who may see them, a class, a teacher or a room. Also exports the same week as an iCal file (R8.4).
 */
export function CalendarPage() {
  const { t, i18n } = useTranslation();
  const lng = i18n.language;
  const { me, can } = useAuth();
  const zone = me?.tenant.timeZone ?? "Africa/Cairo";
  const staffView = can("people:staff:view");
  const { branchId } = useBranch();
  const year = pickYear(useYears(staffView ? branchId : null).data);
  const classes = useClasses(staffView ? year?.id : undefined);
  const [ownerType, setOwnerType] = useState<OwnerType>("ME");
  const [ownerId, setOwnerId] = useState("");
  const [from, setFrom] = useState(() => weekStart(today()));
  const to = addDays(from, 6);

  const staff = useQuery({
    queryKey: ["staff-all", branchId],
    enabled: staffView && !!branchId && ownerType === "TEACHER",
    queryFn: async () =>
      (unwrap(await api.GET("/api/v1/staff", { params: { query: { branchId: branchId!, limit: 200 } } })) as { items?: Schemas["Staff"][] }).items ?? [],
  });
  const rooms = useQuery({
    queryKey: ["rooms", branchId],
    enabled: staffView && !!branchId && ownerType === "ROOM" && can("academic:room:view"),
    queryFn: async () => unwrap(await api.GET("/api/v1/rooms", { params: { query: { branchId: branchId! } } })) as Schemas["Room"][],
  });
  const owners: { id: string; label: string }[] =
    ownerType === "CLASS"
      ? (classes.data ?? []).map((c) => ({ id: c.id!, label: localized(c.name, lng) }))
      : ownerType === "TEACHER"
        ? (staff.data ?? []).map((s) => ({ id: s.id!, label: localized(s.fullName, lng) }))
        : ownerType === "ROOM"
          ? (rooms.data ?? []).map((r) => ({ id: r.id!, label: `${r.code} · ${localized(r.name, lng)}` }))
          : [];
  const owner = ownerType === "ME" ? undefined : ownerId || owners[0]?.id;

  const view = useQuery({
    queryKey: ["calendar", ownerType, owner, from],
    enabled: ownerType === "ME" || !!owner,
    queryFn: async () =>
      unwrap(await api.GET("/api/v1/calendar/view", { params: { query: { ownerType, ownerId: owner, from, to } } })) as Occurrence[],
  });
  const ical = useMutation({
    mutationFn: async () => {
      const q = new URLSearchParams({ ownerType, from, to, ...(owner ? { ownerId: owner } : {}) });
      const { blob, fileName } = await fetchBlob(`/api/v1/calendar/ical?${q}`);
      saveBlob(blob, fileName ?? "taallam.ics");
    },
  });

  const locale = lng === "ar" ? "ar-EG" : "en-GB";
  const time = new Intl.DateTimeFormat(locale, { timeZone: zone, hour: "2-digit", minute: "2-digit" });
  const dayName = new Intl.DateTimeFormat(locale, { timeZone: "UTC", weekday: "long", day: "numeric", month: "short" });
  const days = Array.from({ length: 7 }, (_, i) => addDays(from, i));
  const onDay = (day: string) =>
    (view.data ?? [])
      .filter((o) => (o.allDay ? dateIn(o.startsAt!, zone) <= day && day < dateIn(o.endsAt!, zone) || dateIn(o.startsAt!, zone) === day : dateIn(o.startsAt!, zone) === day))
      .sort((a, b) => Number(!a.allDay) - Number(!b.allDay) || a.startsAt!.localeCompare(b.startsAt!));

  return (
    <>
      <div className="page-head">
        <h1>{t("calendar.title")}</h1>
      </div>
      <section className="card row end">
        {staffView && (
          <>
            <label className="field">
              <span>{t("calendar.owner")}</span>
              <select
                value={ownerType}
                onChange={(e) => {
                  setOwnerType(e.target.value as OwnerType);
                  setOwnerId("");
                }}
              >
                {(["ME", "CLASS", "TEACHER", "ROOM"] as const).map((o) => <option key={o} value={o}>{t(`calendar.ownerType.${o}`)}</option>)}
              </select>
            </label>
            {ownerType !== "ME" && (
              <label className="field">
                <span>{t(`calendar.ownerType.${ownerType}`)}</span>
                <select value={owner ?? ""} onChange={(e) => setOwnerId(e.target.value)}>
                  {owners.map((o) => <option key={o.id} value={o.id}>{o.label}</option>)}
                </select>
              </label>
            )}
          </>
        )}
        <div className="row" role="group" aria-label={t("calendar.week")}>
          <button className="secondary" onClick={() => setFrom(addDays(from, -7))}>{t("calendar.previous")}</button>
          <button className="secondary" onClick={() => setFrom(weekStart(today()))}>{t("calendar.thisWeek")}</button>
          <button className="secondary" onClick={() => setFrom(addDays(from, 7))}>{t("calendar.next")}</button>
        </div>
        <button className="secondary" onClick={() => ical.mutate()} disabled={ical.isPending || (ownerType !== "ME" && !owner)}>{t("calendar.ical")}</button>
      </section>
      <ErrorText error={ical.error} />

      <QueryState query={view}>
        <div className="week">
          {days.map((day) => {
            const items = onDay(day);
            return (
              <section key={day} className="week-day" aria-label={dayName.format(new Date(`${day}T00:00:00Z`))}>
                <h3>{dayName.format(new Date(`${day}T00:00:00Z`))}</h3>
                {items.length === 0 && <p className="muted small">{t("calendar.free")}</p>}
                <ul>
                  {items.map((o, i) => (
                    <li key={i} className={`occurrence ${o.kind!.toLowerCase()}`}>
                      {o.allDay ? <span className="muted small">{t("calendar.allDay")}</span> : <span className="muted small">{`${time.format(new Date(o.startsAt!))}–${time.format(new Date(o.endsAt!))}`}</span>}
                      <strong>{localized(o.title!, lng)}</strong>
                      {o.kind !== "LESSON" && <span className="badge">{t(`calendar.kind.${o.kind}`)}</span>}
                    </li>
                  ))}
                </ul>
              </section>
            );
          })}
        </div>
      </QueryState>
    </>
  );
}
