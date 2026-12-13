"use client";
import * as React from "react";
import { useRouter } from "next/navigation";
import { Building2, Languages } from "lucide-react";
import { Button } from "@/components/ui/button";
import { Input } from "@/components/ui/input";
import { Field } from "@/components/ui/label";
import { useAuth } from "@/lib/auth";
import { useI18n } from "@/lib/i18n";
import { useErrorMessage } from "@/lib/hooks";

const DEMO = [
  ["admin@cowork.local", "Admin@12345", "SUPER_ADMIN"],
  ["manager@cowork.local", "Staff@12345", "MANAGER"],
  ["accountant@cowork.local", "Staff@12345", "ACCOUNTANT"],
  ["reception@cowork.local", "Staff@12345", "RECEPTIONIST"],
];

export default function LoginPage() {
  const { login, user, ready } = useAuth();
  const { t, locale, setLocale } = useI18n();
  const errorMessage = useErrorMessage();
  const router = useRouter();
  const [email, setEmail] = React.useState("");
  const [password, setPassword] = React.useState("");
  const [error, setError] = React.useState<string | null>(null);
  const [loading, setLoading] = React.useState(false);

  React.useEffect(() => { if (ready && user) router.replace("/"); }, [ready, user, router]);

  async function submit(e: React.FormEvent) {
    e.preventDefault();
    setError(null);
    setLoading(true);
    try {
      await login(email, password);
      router.replace("/");
    } catch (err) {
      setError(errorMessage(err));
    } finally {
      setLoading(false);
    }
  }

  return (
    <div className="grid min-h-screen lg:grid-cols-2">
      <div className="relative hidden flex-col justify-between bg-sidebar p-10 text-sidebar-foreground lg:flex">
        <div className="flex items-center gap-2 text-lg font-semibold text-white"><Building2 className="size-6 text-[oklch(0.75_0.12_190)]" />{t("app.name")}</div>
        <div>
          <p className="text-3xl font-bold leading-snug text-white">{t("auth.subtitle")}</p>
          <div className="mt-8 grid grid-cols-3 gap-3 text-sm">
            {["nav.members", "nav.subscriptions", "nav.payments", "nav.debts", "nav.reports", "nav.audit"].map((k) => (
              <div key={k} className="rounded-lg bg-sidebar-accent px-3 py-2">{t(k)}</div>
            ))}
          </div>
        </div>
        <p className="text-xs text-sidebar-muted">© {new Date().getFullYear()} {t("app.name")}</p>
      </div>
      <div className="flex items-center justify-center p-6">
        <div className="w-full max-w-sm">
          <div className="mb-2 flex justify-end">
            <Button variant="ghost" size="sm" onClick={() => setLocale(locale === "ar" ? "en" : "ar")}><Languages />{t("common.language")}</Button>
          </div>
          <h1 className="text-2xl font-bold">{t("auth.title")}</h1>
          <p className="mt-1 text-sm text-muted-foreground">{t("auth.subtitle")}</p>
          <form onSubmit={submit} className="mt-6 grid gap-4">
            <Field label={t("auth.email")}><Input type="email" autoComplete="username" required value={email} onChange={(e) => setEmail(e.target.value)} dir="ltr" /></Field>
            <Field label={t("auth.password")}><Input type="password" autoComplete="current-password" required value={password} onChange={(e) => setPassword(e.target.value)} dir="ltr" /></Field>
            {error && <p className="rounded-md bg-destructive/10 px-3 py-2 text-sm text-destructive">{error}</p>}
            <Button type="submit" loading={loading} className="w-full">{t("auth.signIn")}</Button>
          </form>
          {process.env.NEXT_PUBLIC_SHOW_DEMO_ACCOUNTS !== "false" && (
            <div className="mt-8 rounded-lg border bg-muted/40 p-3">
              <p className="mb-2 text-xs font-semibold text-muted-foreground">{t("auth.demo")}</p>
              <div className="grid gap-1">
                {DEMO.map(([e, p, r]) => (
                  <button key={e} type="button" className="flex cursor-pointer justify-between rounded px-2 py-1 text-start text-xs hover:bg-muted" onClick={() => { setEmail(e); setPassword(p); }}>
                    <span dir="ltr">{e}</span><span className="text-muted-foreground">{t(`users.roles.${r}`)}</span>
                  </button>
                ))}
              </div>
            </div>
          )}
        </div>
      </div>
    </div>
  );
}
