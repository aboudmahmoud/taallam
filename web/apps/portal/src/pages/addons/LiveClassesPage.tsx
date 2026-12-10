import { useState } from "react";
import { useTranslation } from "react-i18next";
import { useMutation, useQuery, useQueryClient } from "@tanstack/react-query";
import { api, unwrap } from "../../api/client";
import { useAuth } from "../../auth/AuthProvider";
import { ErrorText, QueryState, today } from "../../components/ui";
import type { LiveClass } from "../../lib/addons";
import { addDays, type Occurrence } from "../../lib/schedule";
import { useL, useWhen } from "./common";

/** M34 live classes: a teacher opens a meeting for one of their coming lessons; the class joins from here. */
export function LiveClassesPage() {
  const { t } = useTranslation();
  const { can } = useAuth();
  const l = useL();
  const when = useWhen();
  const qc = useQueryClient();
  const list = useQuery({ queryKey: ["live-classes"], queryFn: async () => unwrap(await api.GET("/api/v1/addons/live-classes")) as { providers: string[]; items: LiveClass[] } });
  const refresh = () => qc.invalidateQueries({ queryKey: ["live-classes"] });
  const cancel = useMutation({ mutationFn: async (id: string) => unwrap(await api.DELETE("/api/v1/addons/live-classes/{id}", { params: { path: { id } } })), onSuccess: refresh });
  return (
    <>
      <div className="page-head"><h1>{t("addons.live.title")}</h1></div>
      {list.data && can("addons:liveclass:create") && <Create providers={list.data.providers} onDone={() => void refresh()} />}
      <section className="card">
        <ErrorText error={cancel.error} />
        <QueryState query={list}>
          {list.data?.items.length === 0 && <p className="muted">{t("addons.live.empty")}</p>}
          <ul className="list">
            {list.data?.items.map((x) => (
              <li key={x.id}>
                <span><strong>{l(x.title)}</strong> <span className="muted">· {when(x.startsAt)} · {t("addons.live.minutes", { count: x.durationMinutes })} · {t(`addons.live.providers.${x.provider}`)}</span></span>
                <span className="actions">
                  <a href={x.hostUrl ?? x.joinUrl} target="_blank" rel="noreferrer">{x.hostUrl ? t("addons.live.start") : t("addons.live.join")}</a>
                  {x.hostUrl && <button className="link" disabled={cancel.isPending} onClick={() => cancel.mutate(x.id)}>{t("addons.live.cancel")}</button>}
                </span>
              </li>
            ))}
          </ul>
        </QueryState>
      </section>
    </>
  );
}

function Create({ providers, onDone }: { providers: string[]; onDone: () => void }) {
  const { t } = useTranslation();
  const l = useL();
  const when = useWhen();
  const [chosen, setChosen] = useState("");
  const [provider, setProvider] = useState("");
  const from = today();
  const lessons = useQuery({
    queryKey: ["calendar", "ME", "live", from],
    enabled: providers.length > 0,
    queryFn: async () => (unwrap(await api.GET("/api/v1/calendar/view", { params: { query: { ownerType: "ME", from, to: addDays(from, 7) } } })) as Occurrence[]).filter((o) => o.kind === "LESSON" && o.refId && new Date(o.endsAt!).getTime() > Date.now()),
  });
  const create = useMutation({
    mutationFn: async () => {
      const o = lessons.data!.find((x) => `${x.refId}|${x.startsAt}` === chosen)!;
      const minutes = Math.round((new Date(o.endsAt!).getTime() - new Date(o.startsAt!).getTime()) / 60_000);
      return unwrap(await api.POST("/api/v1/addons/live-classes", { body: { provider: (provider || providers[0]) as "ZOOM", timetableEntryId: o.refId, startsAt: o.startsAt!, durationMinutes: minutes } }));
    },
    onSuccess: () => { setChosen(""); onDone(); },
  });
  if (providers.length === 0) return <p className="card hint">{t("addons.live.noProvider")}</p>;
  return (
    <form className="card" onSubmit={(e) => { e.preventDefault(); create.mutate(); }}>
      <h2>{t("addons.live.new")}</h2>
      <QueryState query={lessons}>
        {lessons.data?.length === 0 ? <p className="muted">{t("addons.live.noLessons")}</p> : (
          <div className="row end">
            <label className="field grow"><span>{t("addons.live.lesson")}</span><select required value={chosen} onChange={(e) => setChosen(e.target.value)}><option value="">—</option>{lessons.data?.map((o) => <option key={`${o.refId}|${o.startsAt}`} value={`${o.refId}|${o.startsAt}`}>{l(o.title)} — {when(o.startsAt)}</option>)}</select></label>
            {providers.length > 1 && <label className="field"><span>{t("addons.live.provider")}</span><select value={provider || providers[0]} onChange={(e) => setProvider(e.target.value)}>{providers.map((p) => <option key={p} value={p}>{t(`addons.live.providers.${p}`)}</option>)}</select></label>}
            <button type="submit" disabled={!chosen || create.isPending}>{t("addons.live.create")}</button>
          </div>
        )}
      </QueryState>
      <ErrorText error={create.error} />
    </form>
  );
}
