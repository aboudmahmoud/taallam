import { useQuery } from "@tanstack/react-query";
import { api, unwrap } from "../api/client";

/** Unread count for the bell in the top bar; refreshed every minute and whenever notification queries are invalidated. */
export function useUnreadNotifications() {
  return useQuery({
    queryKey: ["notifications", "unread"],
    queryFn: async () => unwrap(await api.GET("/api/v1/notifications", { params: { query: { unreadOnly: true, limit: 1 } } })).unreadCount ?? 0,
    refetchInterval: 60_000,
  });
}
