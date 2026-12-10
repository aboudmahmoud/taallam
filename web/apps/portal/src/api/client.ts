import createClient from "openapi-fetch";
import type { components, paths } from "./schema";
import { TokenStore, type TokenResponse } from "../auth/tokenStore";
import i18n from "../i18n";

export type Schemas = components["schemas"];
export type Problem = Schemas["Problem"];

/** Raw call used only for refresh, so it never recurses into the authenticated fetch. */
async function refreshCall(tenantCode: string, refreshToken: string): Promise<TokenResponse | null> {
  const res = await fetch("/api/v1/auth/token", {
    method: "POST",
    headers: { "Content-Type": "application/json" },
    body: JSON.stringify({ grantType: "refresh_token", tenantCode, refreshToken }),
  });
  return res.ok ? ((await res.json()) as TokenResponse) : null;
}

export const tokens = new TokenStore(refreshCall);

/** Adds the bearer token and language; on 401 refreshes once and retries the request. */
async function authFetch(request: Request): Promise<Response> {
  const retry = request.clone();
  const send = async (req: Request, token: string | null) => {
    req.headers.set("Accept-Language", i18n.language);
    if (token) req.headers.set("Authorization", `Bearer ${token}`);
    return fetch(req);
  };
  const token = await tokens.getAccessToken();
  const res = await send(request, token);
  if (res.status !== 401 || !token) return res;
  return (await tokens.refresh()) ? send(retry, await tokens.getAccessToken()) : res;
}

export const api = createClient<paths>({ baseUrl: window.location.origin, fetch: authFetch });

/** Thrown for non-2xx answers so React Query and forms can show a localized message from the problem code. */
export class ApiError extends Error {
  constructor(
    readonly status: number,
    readonly problem: Problem | undefined,
  ) {
    super(problem?.detail ?? `HTTP ${status}`);
  }
  get code(): string {
    return this.problem?.code ?? "unknown";
  }
}

/** Unwraps an openapi-fetch result: returns data or throws ApiError. */
export function unwrap<T>(result: { data?: T; error?: unknown; response: Response }): T {
  if (result.error !== undefined || !result.response.ok) {
    throw new ApiError(result.response.status, result.error as Problem | undefined);
  }
  return result.data as T;
}

/** Authenticated GET of a binary resource (template, PDF); returns the blob and the server-suggested file name. */
export async function fetchBlob(path: string, init?: RequestInit): Promise<{ blob: Blob; fileName: string | null }> {
  const res = await authFetch(new Request(new URL(path, window.location.origin), init));
  if (!res.ok) {
    const problem = (await res.json().catch(() => undefined)) as Problem | undefined;
    throw new ApiError(res.status, problem);
  }
  const disposition = res.headers.get("Content-Disposition") ?? "";
  const star = /filename\*=UTF-8''([^;]+)/i.exec(disposition);
  const plain = /filename="?([^";]+)"?/i.exec(disposition);
  const fileName = star ? decodeURIComponent(star[1]) : plain ? plain[1] : null;
  return { blob: await res.blob(), fileName };
}

/** A document made from what is sent, such as a template's PDF preview. */
export async function postForBlob(path: string, body: unknown): Promise<Blob> {
  return (await fetchBlob(path, { method: "POST", headers: { "Content-Type": "application/json" }, body: JSON.stringify(body) })).blob;
}

/** Saves a blob through a temporary link (the browser's download prompt). */
export function saveBlob(blob: Blob, fileName: string) {
  const url = URL.createObjectURL(blob);
  const a = document.createElement("a");
  a.href = url;
  a.download = fileName;
  a.click();
  setTimeout(() => URL.revokeObjectURL(url), 1000);
}

export type FilePurpose = NonNullable<paths["/api/v1/files"]["post"]["requestBody"]>["content"]["application/json"]["purpose"];

/** Upload ticket flow: POST /files for a ticket, then PUT the bytes to it. Returns the stored file id. */
export async function uploadFile(file: File, purpose: FilePurpose): Promise<string> {
  const ticket = unwrap(
    await api.POST("/api/v1/files", { body: { fileName: file.name, mime: file.type || "application/octet-stream", size: file.size, purpose } }),
  );
  const res = await authFetch(
    new Request(ticket.uploadUrl!, { method: "PUT", headers: { "Content-Type": file.type || "application/octet-stream" }, body: file }),
  );
  if (!res.ok) throw new ApiError(res.status, (await res.json().catch(() => undefined)) as Problem | undefined);
  return ticket.fileId!;
}
