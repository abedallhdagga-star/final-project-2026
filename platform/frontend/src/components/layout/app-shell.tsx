"use client";
import * as React from "react";
import Link from "next/link";
import { usePathname, useRouter } from "next/navigation";
import {
  BarChart3, Building2, CreditCard, FileText, Gauge, Languages, LogOut, Menu, Package, Repeat, Settings, ShieldCheck, Users, UserCog, Wallet, X,
} from "lucide-react";
import { Button } from "@/components/ui/button";
import { DropdownMenu, DropdownMenuContent, DropdownMenuItem, DropdownMenuLabel, DropdownMenuSeparator, DropdownMenuTrigger } from "@/components/ui/dropdown-menu";
import { useAuth } from "@/lib/auth";
import { useI18n } from "@/lib/i18n";
import { api } from "@/lib/api";
import { P } from "@/lib/constants";
import { cn } from "@/lib/utils";
import { Skeleton } from "@/components/ui/misc";

const NAV = [
  { group: "nav.operations", items: [
    { href: "/", label: "nav.dashboard", icon: Gauge, perm: P.DASHBOARD_READ },
    { href: "/members", label: "nav.members", icon: Users, perm: P.MEMBERS_READ },
    { href: "/subscriptions", label: "nav.subscriptions", icon: Repeat, perm: P.SUBSCRIPTIONS_READ },
    { href: "/plans", label: "nav.plans", icon: Package, perm: P.PLANS_READ },
  ] },
  { group: "nav.finance", items: [
    { href: "/payments", label: "nav.payments", icon: CreditCard, perm: P.PAYMENTS_READ },
    { href: "/invoices", label: "nav.invoices", icon: FileText, perm: P.INVOICES_READ },
    { href: "/debts", label: "nav.debts", icon: Wallet, perm: P.INVOICES_READ },
    { href: "/reports", label: "nav.reports", icon: BarChart3, perm: P.REPORTS_READ },
  ] },
  { group: "nav.administration", items: [
    { href: "/users", label: "nav.users", icon: UserCog, perm: P.USERS_READ },
    { href: "/audit", label: "nav.audit", icon: ShieldCheck, perm: P.AUDIT_READ },
    { href: "/settings", label: "nav.settings", icon: Settings, perm: P.SETTINGS_READ },
  ] },
];

export function AppShell({ children }: { children: React.ReactNode }) {
  const { user, ready, logout, can } = useAuth();
  const { t, locale, setLocale, setCurrency } = useI18n();
  const pathname = usePathname();
  const router = useRouter();
  const [open, setOpen] = React.useState(false);

  React.useEffect(() => { if (ready && !user) router.replace("/login"); }, [ready, user, router]);
  React.useEffect(() => {
    if (user && can(P.SETTINGS_READ)) {
      api<{ values: Record<string, unknown> }>("/settings").then((s) => setCurrency(String(s.values["business.currency"] ?? "ILS"))).catch(() => undefined);
    }
  }, [user, can, setCurrency]);

  if (!ready || !user) {
    return <div className="flex min-h-screen items-center justify-center"><Skeleton className="h-8 w-48" /></div>;
  }

  const switchLocale = () => {
    const next = locale === "ar" ? "en" : "ar";
    setLocale(next);
    api("/me/locale", { method: "PATCH", body: { locale: next } }).catch(() => undefined);
  };

  const sidebar = (
    <nav className="flex h-full flex-col gap-6 overflow-y-auto px-3 py-5">
      <Link href="/" className="flex items-center gap-2 px-2 text-white">
        <div className="rounded-lg bg-primary p-1.5"><Building2 className="size-5" /></div>
        <div className="leading-tight">
          <div className="font-semibold">{t("app.name")}</div>
          <div className="text-[11px] text-sidebar-muted">{t("app.tagline")}</div>
        </div>
      </Link>
      {NAV.map((g) => {
        const items = g.items.filter((i) => can(i.perm));
        if (!items.length) return null;
        return (
          <div key={g.group}>
            <p className="mb-1.5 px-2 text-[11px] font-semibold uppercase tracking-wider text-sidebar-muted">{t(g.group)}</p>
            <ul className="grid gap-0.5">
              {items.map((i) => {
                const active = i.href === "/" ? pathname === "/" : pathname.startsWith(i.href);
                return (
                  <li key={i.href}>
                    <Link href={i.href} onClick={() => setOpen(false)} className={cn("flex items-center gap-2.5 rounded-md px-2.5 py-2 text-sm transition-colors", active ? "bg-primary text-white shadow-sm" : "text-sidebar-foreground hover:bg-sidebar-accent")}>
                      <i.icon className="size-4" />{t(i.label)}
                    </Link>
                  </li>
                );
              })}
            </ul>
          </div>
        );
      })}
    </nav>
  );

  return (
    <div className="min-h-screen lg:ps-64 print:ps-0">
      <aside className="no-print fixed inset-y-0 start-0 z-40 hidden w-64 bg-sidebar lg:block">{sidebar}</aside>
      {open && (
        <div className="fixed inset-0 z-50 lg:hidden">
          <div className="absolute inset-0 bg-black/40" onClick={() => setOpen(false)} />
          <aside className="absolute inset-y-0 start-0 w-64 bg-sidebar">
            <button className="absolute end-2 top-2 rounded p-1 text-sidebar-foreground" onClick={() => setOpen(false)}><X className="size-5" /></button>
            {sidebar}
          </aside>
        </div>
      )}
      <header className="no-print sticky top-0 z-30 flex h-14 items-center gap-3 border-b bg-card/90 px-4 backdrop-blur lg:px-8">
        <Button variant="ghost" size="icon" className="lg:hidden" onClick={() => setOpen(true)}><Menu /></Button>
        <div className="flex-1" />
        <Button variant="ghost" size="sm" onClick={switchLocale}><Languages />{t("common.language")}</Button>
        <DropdownMenu>
          <DropdownMenuTrigger asChild>
            <button className="flex cursor-pointer items-center gap-2 rounded-md px-2 py-1 hover:bg-muted">
              <div className="flex size-8 items-center justify-center rounded-full bg-primary/15 text-sm font-semibold text-primary">{user.fullName.slice(0, 1)}</div>
              <div className="hidden text-start leading-tight sm:block">
                <div className="text-sm font-medium">{user.fullName}</div>
                <div className="text-[11px] text-muted-foreground">{t(`users.roles.${user.role}`)}</div>
              </div>
            </button>
          </DropdownMenuTrigger>
          <DropdownMenuContent align="end">
            <DropdownMenuLabel dir="ltr">{user.email}</DropdownMenuLabel>
            <DropdownMenuSeparator />
            <DropdownMenuItem onSelect={() => logout()}><LogOut />{t("common.signOut")}</DropdownMenuItem>
          </DropdownMenuContent>
        </DropdownMenu>
      </header>
      <main className="mx-auto max-w-[1400px] p-4 lg:p-8 print:p-0">{children}</main>
    </div>
  );
}
