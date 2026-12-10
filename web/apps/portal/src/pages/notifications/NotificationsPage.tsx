import { useTranslation } from "react-i18next";
import { useMutation, useQuery, useQueryClient } from "@tanstack/react-query";
import { Link } from "react-router";
import { api, unwrap } from "../../api/client";
import { ErrorText, QueryState } from "../../components/ui";

/** In-app deep links are app paths; external or custom-scheme links are shown without navigation. */
function appPath(link: string | null | undefined): string | null {
  return link && link.startsWith("/") ? link : null;
}

/** Notification center (M25): newest first, unread marked, mark one or all as read. */
export function NotificationsPage() {
  const { t, i18n } = useTranslation();
  const qc = useQueryClient();
  const list = useQuery({
    queryKey: ["notifications", "all"],
    queryFn: async () => unwrap(await api.GET("/api/v1/notifications", { params: { query: { limit: 100 } } })),
  });
  const read = useMutation({
    mutationFn: async (body: { ids?: string[]; all?: boolean }) => unwrap(await api.POST("/api/v1/notifications/read", { body })),
    onSuccess: () => qc.invalidateQueries({ queryKey: ["notifications"] }),
  });
  const items = list.data?.items ?? [];
  const when = new Intl.DateTimeFormat(i18n.language === "en" ? "en-GB" : "ar-EG", { dateStyle: "medium", timeStyle: "short" });
  return (
    <>
      <div className="page-head">
        <h1>{t("notifications.title")}</h1>
        <button className="secondary" disabled={!list.data?.unreadCount || read.isPending} onClick={() => read.mutate({ all: true })}>{t("notifications.readAll")}</button>
      </div>
      <section className="card">
        <QueryState query={list}>
          {items.length === 0 ? <p className="muted">{t("notifications.none")}</p> : (
            <ul className="plain notifications" aria-label={t("notifications.title")}>
              {items.map((n) => {
                const path = appPath(n.deepLink);
                return (
                  <li key={n.id} className={n.readAt ? "read" : "unread"}>
                    <span className="badge">{t(`notifications.category.${n.category}`, { defaultValue: n.category })}</span>{" "}
                    <strong>{n.title}</strong>
                    <p>{n.body}</p>
                    <span className="muted small">{n.createdAt ? when.format(new Date(n.createdAt)) : ""}</span>{" "}
                    {path && <Link to={path} onClick={() => !n.readAt && read.mutate({ ids: [n.id!] })}>{t("notifications.open")}</Link>}{" "}
                    {!n.readAt && <button className="link" onClick={() => read.mutate({ ids: [n.id!] })}>{t("notifications.markRead")}</button>}
                  </li>
                );
              })}
            </ul>
          )}
        </QueryState>
        <ErrorText error={read.error} />
      </section>
    </>
  );
}
