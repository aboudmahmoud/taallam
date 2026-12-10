import { useTranslation } from "react-i18next";
import { useMutation, useQuery, useQueryClient } from "@tanstack/react-query";
import { api, unwrap } from "../api/client";
import { useAuth } from "../auth/AuthProvider";
import { localized } from "../i18n";

export function HomePage() {
  const { t, i18n } = useTranslation();
  const { me, switchContext } = useAuth();
  const queryClient = useQueryClient();
  const lng = i18n.language;

  const sessions = useQuery({
    queryKey: ["sessions"],
    queryFn: async () => unwrap(await api.GET("/api/v1/auth/sessions")),
  });
  const revoke = useMutation({
    mutationFn: async (id: string) => unwrap(await api.DELETE("/api/v1/auth/sessions/{id}", { params: { path: { id } } })),
    onSuccess: () => queryClient.invalidateQueries({ queryKey: ["sessions"] }),
  });

  if (!me) return null;
  const roleLabel = (key: string | undefined, name: { ar: string; en?: string | null } | undefined) =>
    t(`roles.${key}`, { defaultValue: localized(name, lng) });
  const dateFormat = new Intl.DateTimeFormat(lng === "ar" ? "ar-EG" : "en-GB", { dateStyle: "medium", timeStyle: "short", timeZone: me.tenant.timeZone });

  return (
    <>
      <h1>{t("home.welcome", { name: me.user.displayName })}</h1>

      <section className="card">
        <h2>{t("home.activeRole")}</h2>
        {me.contexts.length === 0 ? (
          <p className="muted">{t("home.noRole")}</p>
        ) : (
          <>
            <p>
              <strong>{roleLabel(me.activeContext?.roleKey, me.activeContext?.roleName)}</strong>{" "}
              <span className="muted">
                · {me.permissions.includes("*") ? t("home.allPermissions") : t("home.permissions", { count: me.permissions.length })}
              </span>
            </p>
            {me.contexts.length > 1 && (
              <label className="field">
                <span>{t("home.switchRole")}</span>
                <select value={me.activeContext?.assignmentId ?? ""} onChange={(e) => void switchContext(e.target.value)}>
                  {me.contexts.map((c) => (
                    <option key={c.assignmentId} value={c.assignmentId}>{roleLabel(c.roleKey, c.roleName)}</option>
                  ))}
                </select>
              </label>
            )}
          </>
        )}
      </section>

      <section className="card">
        <h2>{t("home.sessions")}</h2>
        {sessions.isPending && <p className="muted">{t("common.loading")}</p>}
        <ul className="list">
          {sessions.data?.map((s) => (
            <li key={s.id}>
              <div>
                <strong>{s.current ? t("home.thisDevice") : s.deviceName || t("home.unknownDevice")}</strong>
                <div className="muted">{t("home.lastSeen")}: {s.lastSeenAt ? dateFormat.format(new Date(s.lastSeenAt)) : "—"}</div>
              </div>
              {!s.current && (
                <button className="secondary" disabled={revoke.isPending} onClick={() => revoke.mutate(s.id!)}>{t("home.signOutDevice")}</button>
              )}
            </li>
          ))}
        </ul>
      </section>
    </>
  );
}
