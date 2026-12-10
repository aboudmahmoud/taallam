import { createContext, useCallback, useContext, useMemo, useSyncExternalStore, type ReactNode } from "react";
import { useQuery, useQueryClient } from "@tanstack/react-query";
import { api, tokens, unwrap } from "../api/client";
import type { components } from "../api/schema";
import type { TokenResponse } from "./tokenStore";
import { setSchoolZone } from "../lib/time";

export type Me = components["schemas"]["Me"];

interface AuthState {
  status: "anonymous" | "loading" | "authenticated";
  me: Me | undefined;
  signedIn: (tenantCode: string, pair: TokenResponse) => void;
  switchContext: (assignmentId: string) => Promise<void>;
  logout: () => Promise<void>;
  can: (permission: string) => boolean;
}

const AuthContext = createContext<AuthState | null>(null);

/**
 * Wildcard match identical to the server's PermissionMatcher: a trailing '*' matches the rest,
 * a '*' in the middle matches exactly one segment.
 */
export function permissionMatches(granted: string, required: string): boolean {
  if (granted === required) return true;
  // An institution's "*" never covers platform permissions (ADR-0022).
  if (required.startsWith("platform:") && !granted.startsWith("platform:")) return false;
  if (granted === "*") return true;
  const g = granted.split(":");
  const r = required.split(":");
  for (let i = 0; i < g.length; i++) {
    if (g[i] === "*" && i === g.length - 1) return r.length > i;
    if (i >= r.length) return false;
    if (g[i] !== "*" && g[i] !== r[i]) return false;
  }
  return g.length === r.length;
}

export function AuthProvider({ children }: { children: ReactNode }) {
  const queryClient = useQueryClient();
  const hasSession = useSyncExternalStore(
    (cb) => tokens.subscribe(cb),
    () => tokens.hasSession,
  );

  const meQuery = useQuery({
    queryKey: ["me"],
    enabled: hasSession,
    queryFn: async () => {
      const me = unwrap(await api.GET("/api/v1/auth/me")) as Me;
      setSchoolZone(me.tenant.timeZone);
      return me;
    },
    retry: false,
    staleTime: 60_000,
  });

  const signedIn = useCallback(
    (tenantCode: string, pair: TokenResponse) => {
      // A session that expired leaves its answers behind; the next person must not see them.
      queryClient.clear();
      tokens.save(tenantCode, pair);
    },
    [queryClient],
  );

  const switchContext = useCallback(
    async (assignmentId: string) => {
      const pair = unwrap(await api.POST("/api/v1/auth/context", { body: { assignmentId } })) as TokenResponse;
      tokens.save(tokens.tenantCode!, pair);
      // Every cached answer was computed for the previous role.
      queryClient.clear();
    },
    [queryClient],
  );

  const logout = useCallback(async () => {
    await api.POST("/api/v1/auth/logout").catch(() => undefined);
    tokens.clear();
    queryClient.clear();
  }, [queryClient]);

  const value = useMemo<AuthState>(() => {
    const me = hasSession ? meQuery.data : undefined;
    const status = !hasSession || meQuery.isError ? "anonymous" : me ? "authenticated" : "loading";
    return {
      status,
      me,
      signedIn,
      switchContext,
      logout,
      // A "*" in the required permission asks whether the user holds any permission it covers (e.g. "finance:*:view").
      can: (permission) => (me?.permissions ?? []).some((p) => permissionMatches(p, permission) || (permission.includes("*") && permissionMatches(permission, p))),
    };
  }, [hasSession, meQuery.data, meQuery.isError, signedIn, switchContext, logout]);

  return <AuthContext.Provider value={value}>{children}</AuthContext.Provider>;
}

export function useAuth(): AuthState {
  const ctx = useContext(AuthContext);
  if (!ctx) throw new Error("useAuth must be used inside AuthProvider");
  return ctx;
}
