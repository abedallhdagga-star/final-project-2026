"use client";
import { useMutation, useQuery, useQueryClient, type QueryKey } from "@tanstack/react-query";
import { toast } from "sonner";
import { api, ApiError, type RequestOptions } from "./api";
import { useI18n } from "./i18n";

export function useApi<T>(key: QueryKey, path: string | null, opts: { enabled?: boolean; keepPrevious?: boolean } = {}) {
  return useQuery<T, ApiError>({
    queryKey: key,
    queryFn: () => api<T>(path!),
    enabled: Boolean(path) && opts.enabled !== false,
    placeholderData: opts.keepPrevious ? (prev) => prev : undefined,
  });
}

/** Translates an API error into a user-facing message (by stable error code). */
export function useErrorMessage() {
  const { t } = useI18n();
  return (err: unknown) => {
    if (err instanceof ApiError) {
      if (err.code === "NETWORK") return t("errors.network");
      const translated = t(`errors.${err.code}`);
      return translated === `errors.${err.code}` ? err.message : translated;
    }
    return t("errors.generic");
  };
}

export function useApiMutation<TBody = unknown, TRes = unknown>(
  build: (body: TBody) => { path: string } & RequestOptions,
  opts: { invalidate?: QueryKey[]; success?: string | ((res: TRes) => string | null); onSuccess?: (res: TRes) => void; silentError?: boolean } = {},
) {
  const qc = useQueryClient();
  const msg = useErrorMessage();
  return useMutation<TRes, ApiError, TBody>({
    mutationFn: (body) => {
      const { path, ...rest } = build(body);
      return api<TRes>(path, rest);
    },
    onSuccess: (res) => {
      for (const k of opts.invalidate ?? [[]]) qc.invalidateQueries({ queryKey: k });
      const s = typeof opts.success === "function" ? opts.success(res) : opts.success;
      if (s) toast.success(s);
      opts.onSuccess?.(res);
    },
    onError: (err) => {
      if (!opts.silentError) toast.error(msg(err));
    },
  });
}
