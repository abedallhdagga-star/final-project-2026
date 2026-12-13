"use client";
import * as React from "react";
import { useRouter } from "next/navigation";
import { api, CurrentUser, refreshSession, tokenStore } from "./api";
import { useI18n } from "./i18n";

interface AuthValue {
  user: CurrentUser | null;
  ready: boolean;
  login: (email: string, password: string) => Promise<void>;
  logout: () => Promise<void>;
  can: (...perms: string[]) => boolean;
}

const Ctx = React.createContext<AuthValue | null>(null);

export function AuthProvider({ children }: { children: React.ReactNode }) {
  const [user, setUser] = React.useState<CurrentUser | null>(null);
  const [ready, setReady] = React.useState(false);
  const router = useRouter();
  const { setLocale } = useI18n();

  React.useEffect(() => {
    tokenStore.onUnauthorized(() => {
      tokenStore.set(null);
      setUser(null);
      router.replace("/login");
    });
    refreshSession()
      .then((r) => setUser(r?.user ?? null))
      .finally(() => setReady(true));
  }, [router]);

  const value = React.useMemo<AuthValue>(() => ({
    user,
    ready,
    async login(email, password) {
      const r = await api<{ accessToken: string; user: CurrentUser }>("/auth/login", { method: "POST", body: { email, password } });
      tokenStore.set(r.accessToken);
      setUser(r.user);
      if (r.user.locale === "ar" || r.user.locale === "en") setLocale(r.user.locale);
    },
    async logout() {
      try { await api("/auth/logout", { method: "POST", body: {} }); } catch { /* ignore */ }
      tokenStore.set(null);
      setUser(null);
      router.replace("/login");
    },
    can: (...perms) => Boolean(user && perms.every((p) => user.permissions.includes(p))),
  }), [user, ready, router, setLocale]);

  return <Ctx.Provider value={value}>{children}</Ctx.Provider>;
}

export function useAuth() {
  const v = React.useContext(Ctx);
  if (!v) throw new Error("useAuth must be used inside AuthProvider");
  return v;
}
