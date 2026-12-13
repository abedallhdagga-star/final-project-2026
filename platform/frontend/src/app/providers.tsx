"use client";
import * as React from "react";
import { QueryClient, QueryClientProvider } from "@tanstack/react-query";
import { Toaster } from "sonner";
import { I18nProvider, useI18n } from "@/lib/i18n";
import { AuthProvider } from "@/lib/auth";

let browserClient: QueryClient | undefined;
function getQueryClient() {
  const make = () => new QueryClient({ defaultOptions: { queries: { staleTime: 15_000, retry: 1, refetchOnWindowFocus: false } } });
  if (typeof window === "undefined") return make();
  browserClient ??= make();
  return browserClient;
}

function ToasterWithDir() {
  const { dir } = useI18n();
  return <Toaster richColors position={dir === "rtl" ? "top-left" : "top-right"} dir={dir} closeButton />;
}

export function Providers({ children }: { children: React.ReactNode }) {
  return (
    <QueryClientProvider client={getQueryClient()}>
      <I18nProvider>
        <AuthProvider>
          {children}
          <ToasterWithDir />
        </AuthProvider>
      </I18nProvider>
    </QueryClientProvider>
  );
}
