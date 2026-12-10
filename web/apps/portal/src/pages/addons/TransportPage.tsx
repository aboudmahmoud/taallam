import { useState } from "react";
import { useTranslation } from "react-i18next";
import { useMutation, useQuery, useQueryClient } from "@tanstack/react-query";
import { api, unwrap } from "../../api/client";
import { useAuth } from "../../auth/AuthProvider";
import { BranchPicker, ErrorText, NameFields, QueryState, useBranch } from "../../components/ui";
import type { BusRoute } from "../../lib/addons";
import { PersonPicker, useL, useWhen, type Person } from "./common";

/** M34 transport: routes with stops and riders, and where a bus is now. A family sees only its own stop. */
export function TransportPage() {
  const { t } = useTranslation();
  const { can } = useAuth();
  const l = useL();
  const qc = useQueryClient();
  const [editing, setEditing] = useState<BusRoute | "new" | null>(null);
  const routes = useQuery({ queryKey: ["bus-routes"], refetchInterval: 60_000, queryFn: async () => unwrap(await api.GET("/api/v1/addons/transport/routes")) as BusRoute[] });
  const manage = can("addons:transport:manage");
  const refresh = () => qc.invalidateQueries({ queryKey: ["bus-routes"] });
  const remove = useMutation({ mutationFn: async (id: string) => unwrap(await api.DELETE("/api/v1/addons/transport/routes/{id}", { params: { path: { id } } })), onSuccess: refresh });
  if (editing) return <RouteEditor route={editing === "new" ? null : editing} onDone={() => { setEditing(null); void refresh(); }} onCancel={() => setEditing(null)} />;
  return (
    <>
      <div className="page-head">
        <h1>{t("addons.transport.title")}</h1>
        {manage && <button onClick={() => setEditing("new")}>{t("addons.transport.newRoute")}</button>}
      </div>
      <ErrorText error={remove.error} />
      <QueryState query={routes}>
        {routes.data?.length === 0 && <p className="muted">{t("addons.transport.empty")}</p>}
        {routes.data?.map((r) => (
          <section key={r.id} className="card" aria-label={l(r.name)}>
            <div className="page-head">
              <h2>{l(r.name)}{r.vehiclePlate && <span className="muted"> · {r.vehiclePlate}</span>}</h2>
              <span className="actions">
                {r.activeTripId ? <span className="badge ok">{t("addons.transport.onTheWay")}</span> : <span className="badge">{t("addons.transport.parked")}</span>}
                {manage && <button className="secondary" onClick={() => setEditing(r)}>{t("common.edit")}</button>}
                {manage && <button className="link" disabled={remove.isPending} onClick={() => remove.mutate(r.id!)}>{t("common.delete")}</button>}
              </span>
            </div>
            <Stops route={r} showRiders={manage} />
          </section>
        ))}
      </QueryState>
    </>
  );
}

function Stops({ route, showRiders }: { route: BusRoute; showRiders: boolean }) {
  const { t } = useTranslation();
  const when = useWhen();
  const tripId = route.activeTripId;
  const live = useQuery({
    queryKey: ["bus-position", tripId],
    enabled: !!tripId,
    refetchInterval: 15_000,
    queryFn: async () => unwrap(await api.GET("/api/v1/addons/transport/trips/{id}/positions", { params: { path: { id: tripId! } } })),
  });
  const eta = new Map(live.data?.etas?.map((e) => [e.stopId, e.eta]));
  const at = live.data?.position;
  return (
    <>
      {tripId && (at ? (
        <p>
          {t("addons.transport.lastSeen", { time: when(at.at) })} ·{" "}
          <a href={`https://www.openstreetmap.org/?mlat=${at.lat}&mlon=${at.lng}#map=16/${at.lat}/${at.lng}`} target="_blank" rel="noreferrer">{t("addons.transport.map")}</a>
        </p>
      ) : live.isSuccess && <p className="muted">{t("addons.transport.noPosition")}</p>)}
      <ErrorText error={live.error} />
      <ol className="item-list">
        {route.stops.map((s) => (
          <li key={s.id}>
            {s.name}
            {eta.get(s.id) && <strong> · {t("addons.transport.eta", { time: when(eta.get(s.id)) })}</strong>}
            {showRiders && <span className="muted small"> · {t("addons.transport.riders", { count: s.studentIds?.length ?? 0 })}</span>}
          </li>
        ))}
      </ol>
    </>
  );
}

type StopForm = { id?: string; name: string; lat: string; lng: string; students: Person[] };

function RouteEditor({ route, onDone, onCancel }: { route: BusRoute | null; onDone: () => void; onCancel: () => void }) {
  const { t } = useTranslation();
  const l = useL();
  const { branches, branchId, setBranchId } = useBranch();
  const [name, setName] = useState<{ ar: string; en?: string | null }>(route?.name ?? { ar: "" });
  const [plate, setPlate] = useState(route?.vehiclePlate ?? "");
  const [capacity, setCapacity] = useState(String(route?.capacity ?? 30));
  const [driver, setDriver] = useState<string>(route?.driverStaffId ?? "");
  const [supervisor, setSupervisor] = useState<string>(route?.supervisorStaffId ?? "");
  const [stops, setStops] = useState<StopForm[]>(
    route?.stops.map((s) => ({ id: s.id, name: s.name ?? "", lat: String(s.lat), lng: String(s.lng), students: (s.studentIds ?? []).map((id) => ({ id, name: "" })) })) ?? [{ name: "", lat: "", lng: "", students: [] }],
  );
  const staff = useQuery({
    queryKey: ["staff", "all", branchId],
    queryFn: async () => (unwrap(await api.GET("/api/v1/staff", { params: { query: { limit: 200, branchId: branchId ?? undefined } } })) as { items?: { id?: string; fullName: { ar: string; en?: string | null } }[] }).items ?? [],
  });
  // Names of the riders already on the route (the route itself carries only their ids).
  const known = useQuery({
    queryKey: ["bus-riders", route?.id],
    enabled: !!route,
    queryFn: async () => {
      const ids = route!.stops.flatMap((s) => s.studentIds ?? []);
      const list = await Promise.all(ids.map(async (id) => unwrap(await api.GET("/api/v1/students/{id}", { params: { path: { id } } })) as { fullName: { ar: string; en?: string | null } }));
      return new Map(ids.map((id, i) => [id, l(list[i]!.fullName)]));
    },
  });
  const setStop = (i: number, patch: Partial<StopForm>) => setStops(stops.map((s, n) => (n === i ? { ...s, ...patch } : s)));
  const save = useMutation({
    mutationFn: async () => {
      const body = {
        name: { ar: name.ar, en: name.en ?? undefined }, vehiclePlate: plate || undefined, capacity: Number(capacity) || undefined, branchId: route?.branchId ?? branchId ?? undefined,
        driverStaffId: driver || undefined, supervisorStaffId: supervisor || undefined,
        stops: stops.map((s, i) => ({ ...(s.id ? { id: s.id } : {}), name: s.name, lat: Number(s.lat), lng: Number(s.lng), ordinal: i + 1, studentIds: s.students.map((p) => p.id) })),
      };
      return route ? unwrap(await api.PUT("/api/v1/addons/transport/routes/{id}", { params: { path: { id: route.id! } }, body })) : unwrap(await api.POST("/api/v1/addons/transport/routes", { body }));
    },
    onSuccess: onDone,
  });
  const people = (value: string, set: (v: string) => void, label: string) => (
    <label className="field"><span>{label}</span>
      <select value={value} onChange={(e) => set(e.target.value)}><option value="">—</option>{staff.data?.map((s) => <option key={s.id} value={s.id}>{l(s.fullName)}</option>)}</select>
    </label>
  );
  return (
    <form onSubmit={(e) => { e.preventDefault(); save.mutate(); }}>
      <div className="page-head">
        <h1>{route ? t("addons.transport.editRoute") : t("addons.transport.newRoute")}</h1>
        {!route && <BranchPicker branches={branches} value={branchId} onChange={setBranchId} />}
      </div>
      <section className="card">
        <NameFields value={name} onChange={setName} />
        <div className="row">
          <label className="field"><span>{t("addons.transport.plate")}</span><input maxLength={30} value={plate} onChange={(e) => setPlate(e.target.value)} /></label>
          <label className="field"><span>{t("addons.transport.capacity")}</span><input type="number" min={1} max={200} value={capacity} onChange={(e) => setCapacity(e.target.value)} /></label>
          {people(driver, setDriver, t("addons.transport.driver"))}
          {people(supervisor, setSupervisor, t("addons.transport.supervisor"))}
        </div>
      </section>
      {stops.map((s, i) => (
        <fieldset key={i}>
          <legend>{t("addons.transport.stopN", { n: i + 1 })}</legend>
          <div className="row end">
            <label className="field grow"><span>{t("common.name")}</span><input required maxLength={120} value={s.name} onChange={(e) => setStop(i, { name: e.target.value })} /></label>
            <label className="field"><span>{t("addons.transport.lat")}</span><input required type="number" step="any" min={-90} max={90} dir="ltr" value={s.lat} onChange={(e) => setStop(i, { lat: e.target.value })} /></label>
            <label className="field"><span>{t("addons.transport.lng")}</span><input required type="number" step="any" min={-180} max={180} dir="ltr" value={s.lng} onChange={(e) => setStop(i, { lng: e.target.value })} /></label>
            {stops.length > 1 && <button type="button" className="link" onClick={() => setStops(stops.filter((_, n) => n !== i))}>{t("common.remove")}</button>}
          </div>
          <div className="chips">
            {s.students.map((p) => (
              <span key={p.id} className="badge">{p.name || known.data?.get(p.id) || "…"} <button type="button" className="link" aria-label={t("addons.transport.removeRider", { name: p.name || known.data?.get(p.id) || "" })} onClick={() => setStop(i, { students: s.students.filter((x) => x.id !== p.id) })}>×</button></span>
            ))}
          </div>
          <PersonPicker kind="student" label={t("addons.transport.addRider")} value={null} onChange={(p) => { if (p && !s.students.some((x) => x.id === p.id)) setStop(i, { students: [...s.students, p] }); }} />
        </fieldset>
      ))}
      <button type="button" className="secondary" onClick={() => setStops([...stops, { name: "", lat: "", lng: "", students: [] }])}>{t("addons.transport.addStop")}</button>
      <ErrorText error={save.error} />
      <div className="actions">
        <button type="submit" disabled={save.isPending}>{t("common.save")}</button>
        <button type="button" className="secondary" onClick={onCancel}>{t("common.cancel")}</button>
      </div>
    </form>
  );
}
