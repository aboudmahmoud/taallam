import { useTranslation } from "react-i18next";
import { useMutation, useQuery, useQueryClient } from "@tanstack/react-query";
import { MonitorSmartphone } from "lucide-react";
import { api, unwrap } from "../api/client";
import { useAuth } from "../auth/AuthProvider";
import { ErrorText, QueryState } from "../components/ui";

/** The devices signed in to this account, each of which can be signed out from here. */
export function DevicesPage() {
  const { t, i18n } = useTranslation();
  const { me } = useAuth();
  const queryClient = useQueryClient();
  const sessions = useQuery({
    queryKey: ["sessions"],
    queryFn: async () => unwrap(await api.GET("/api/v1/auth/sessions")),
  });
  const revoke = useMutation({
    mutationFn: async (id: string) => unwrap(await api.DELETE("/api/v1/auth/sessions/{id}", { params: { path: { id } } })),
    onSuccess: () => queryClient.invalidateQueries({ queryKey: ["sessions"] }),
  });
  const date = new Intl.DateTimeFormat(i18n.language === "ar" ? "ar-EG" : "en-GB", { dateStyle: "medium", timeStyle: "short", timeZone: me?.tenant.timeZone });
  return (
    <>
      <div className="page-head"><h1>{t("home.sessions")}</h1></div>
      <ErrorText error={revoke.error} />
      <QueryState query={sessions}>
        <ul className="device-grid">
          {sessions.data?.map((s) => (
            <li key={s.id} className="card">
              <MonitorSmartphone aria-hidden />
              <strong>{s.current ? t("home.thisDevice") : s.deviceName || t("home.unknownDevice")}</strong>
              <span className="muted small">{t("home.lastSeen")}: {s.lastSeenAt ? date.format(new Date(s.lastSeenAt)) : "—"}</span>
              {!s.current && <button className="secondary" disabled={revoke.isPending} onClick={() => revoke.mutate(s.id!)}>{t("home.signOutDevice")}</button>}
            </li>
          ))}
        </ul>
      </QueryState>
    </>
  );
}
