/**
 * Thin fetch client. The access token lives only in memory; the refresh token is an
 * httpOnly cookie handled by the browser. On a 401 the client refreshes once and retries.
 */
export class ApiError extends Error {
  constructor(public status: number, public code: string, message: string, public details?: Record<string, unknown>) {
    super(message);
  }
}

let accessToken: string | null = null;
let refreshing: Promise<boolean> | null = null;
let onUnauthorized: (() => void) | null = null;

export const tokenStore = {
  set(t: string | null) { accessToken = t; },
  get() { return accessToken; },
  onUnauthorized(fn: () => void) { onUnauthorized = fn; },
};

export async function refreshSession(): Promise<{ accessToken: string; user: CurrentUser } | null> {
  const res = await fetch("/api/auth/refresh", { method: "POST", credentials: "same-origin", headers: { "Content-Type": "application/json" }, body: "{}" });
  if (!res.ok) return null;
  const body = await res.json();
  accessToken = body.accessToken;
  return body;
}

async function tryRefresh(): Promise<boolean> {
  refreshing ??= refreshSession().then((r) => Boolean(r)).finally(() => { refreshing = null; });
  return refreshing;
}

export interface RequestOptions {
  method?: string;
  body?: unknown;
  idempotencyKey?: string;
  raw?: boolean;
}

export async function api<T = unknown>(path: string, opts: RequestOptions = {}, retry = true): Promise<T> {
  const headers: Record<string, string> = { Accept: "application/json" };
  if (opts.body !== undefined) headers["Content-Type"] = "application/json";
  if (accessToken) headers.Authorization = `Bearer ${accessToken}`;
  if (opts.idempotencyKey) headers["Idempotency-Key"] = opts.idempotencyKey;
  let res: Response;
  try {
    res = await fetch(`/api${path}`, { method: opts.method ?? "GET", headers, credentials: "same-origin", body: opts.body !== undefined ? JSON.stringify(opts.body) : undefined });
  } catch {
    throw new ApiError(0, "NETWORK", "Network error");
  }
  if (res.status === 401 && retry && !path.startsWith("/auth/")) {
    if (await tryRefresh()) return api<T>(path, opts, false);
    onUnauthorized?.();
  }
  if (!res.ok) {
    let body: { code?: string; message?: string; details?: Record<string, unknown> } = {};
    try { body = await res.json(); } catch { /* non-JSON error */ }
    throw new ApiError(res.status, body.code ?? "INTERNAL_ERROR", body.message ?? res.statusText, body.details);
  }
  if (opts.raw) return res as unknown as T;
  if (res.status === 204) return undefined as T;
  return res.json() as Promise<T>;
}

export async function download(path: string, filename: string) {
  const res = await api<Response>(path, { raw: true });
  const blob = await res.blob();
  const url = URL.createObjectURL(blob);
  const a = document.createElement("a");
  a.href = url;
  const cd = res.headers.get("Content-Disposition");
  a.download = /filename="([^"]+)"/.exec(cd ?? "")?.[1] ?? filename;
  a.click();
  URL.revokeObjectURL(url);
}

export interface CurrentUser {
  id: string;
  email: string;
  fullName: string;
  role: string;
  roleName: string;
  locale: string;
  permissions: string[];
}

export interface Paginated<T> {
  data: T[];
  meta: { page: number; pageSize: number; total: number; totalPages: number };
}
