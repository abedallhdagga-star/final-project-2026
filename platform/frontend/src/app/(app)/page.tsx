"use client";
import * as React from "react";
import Link from "next/link";
import { Bar, BarChart, CartesianGrid, Legend, ResponsiveContainer, Tooltip, XAxis, YAxis } from "recharts";
import { AlertTriangle, CalendarClock, Banknote, PauseCircle, TimerOff, Users, UserCheck, Wallet } from "lucide-react";
import { Card, CardContent, CardHeader, CardTitle } from "@/components/ui/card";
import { Table, TBody, TD, TR } from "@/components/ui/table";
import { Button } from "@/components/ui/button";
import { EmptyState, Skeleton } from "@/components/ui/misc";
import { MoneyText, PageHeader, StatCard } from "@/components/shared";
import { Badge } from "@/components/ui/badge";
import { useApi } from "@/lib/hooks";
import { useI18n } from "@/lib/i18n";
import { addDaysStr, todayLocal, toQuery } from "@/lib/utils";

interface DashboardData {
  range: { from: string; to: string };
  cards: {
    totalMembers: number; activeMembers: number; activeSubscriptions: number; frozenSubscriptions: number; expiredSubscriptions: number;
    pendingSubscriptions: number; membersWithDebt: number; outstandingDebt: string; revenueToday: string; revenueThisMonth: string; revenueInRange: string;
  };
  upcomingExpirations: { id: string; member: { id: string; fullName: string; memberCode: string }; plan: string; endDate: string; autoRenew: boolean }[];
  recentPayments: { id: string; transactionId: string; member: { id: string; fullName: string }; amount: string; kind: string; method: string; paidAt: string }[];
  recentRenewals: { id: string; type: string; member: { id: string; fullName: string }; plan: string; periodEnd: string; amount: string; createdAt: string }[];
  revenueChart: { date: string; net: string }[];
  subscriptionTrend: { period: string; created: number; activated: number; expired: number }[];
}

const PRESETS = [
  { key: "last7", days: 6 },
  { key: "last30", days: 29 },
  { key: "last90", days: 89 },
  { key: "thisYear", days: -1 },
] as const;

function rangeFor(preset: (typeof PRESETS)[number]) {
  const to = todayLocal();
  const from = preset.days < 0 ? `${to.slice(0, 4)}-01-01` : addDaysStr(to, -preset.days);
  return { from, to };
}

export default function DashboardPage() {
  const { t, money, date, dateTime, dir, num } = useI18n();
  const [preset, setPreset] = React.useState<(typeof PRESETS)[number]>(PRESETS[1]);
  const range = rangeFor(preset);
  const { data, isLoading } = useApi<DashboardData>(["dashboard", range], `/dashboard${toQuery(range)}`, { keepPrevious: true });
  const rtl = dir === "rtl";

  const revenue = React.useMemo(() => (data?.revenueChart ?? []).map((r) => ({ date: r.date, net: Number(r.net) })), [data]);
  const shortDate = (d: string) => date(d).replace(/,?\s*\d{4}$/, "");

  return (
    <div>
      <PageHeader
        title={t("dashboard.title")}
        subtitle={t("dashboard.subtitle")}
        actions={
          <div className="flex rounded-lg border bg-card p-0.5" role="group">
            {PRESETS.map((p) => (
              <Button key={p.key} size="sm" variant={p.key === preset.key ? "default" : "ghost"} onClick={() => setPreset(p)}>{t(`dashboard.${p.key}`)}</Button>
            ))}
          </div>
        }
      />

      {isLoading || !data ? (
        <div className="grid gap-4 sm:grid-cols-2 xl:grid-cols-4">{Array.from({ length: 8 }).map((_, i) => <Skeleton key={i} className="h-24" />)}</div>
      ) : (
        <>
          <div className="grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
            <StatCard label={t("dashboard.totalMembers")} value={<span className="num">{num(data.cards.totalMembers)}</span>} icon={Users} />
            <StatCard label={t("dashboard.activeSubscriptions")} value={<span className="num">{num(data.cards.activeSubscriptions)}</span>} icon={UserCheck} tone="success" />
            <StatCard label={t("dashboard.frozenSubscriptions")} value={<span className="num">{num(data.cards.frozenSubscriptions)}</span>} icon={PauseCircle} tone="info" />
            <StatCard label={t("dashboard.expiredSubscriptions")} value={<span className="num">{num(data.cards.expiredSubscriptions)}</span>} icon={TimerOff} />
            <StatCard
              label={t("dashboard.membersWithDebt")}
              value={<span className="num">{num(data.cards.membersWithDebt)}</span>}
              hint={<Link href="/debts" className="hover:underline">{t("dashboard.outstandingTotal", { amount: money(data.cards.outstandingDebt) })}</Link>}
              icon={AlertTriangle}
              tone="destructive"
            />
            <StatCard label={t("dashboard.revenueToday")} value={<MoneyText value={data.cards.revenueToday} />} icon={Banknote} tone="success" />
            <StatCard label={t("dashboard.revenueMonth")} value={<MoneyText value={data.cards.revenueThisMonth} />} icon={Wallet} tone="success" />
            <StatCard label={t("dashboard.revenueRange")} value={<MoneyText value={data.cards.revenueInRange} />} hint={`${date(data.range.from)} – ${date(data.range.to)}`} icon={CalendarClock} />
          </div>

          <div className="mt-6 grid gap-4 xl:grid-cols-5">
            <Card className="xl:col-span-3">
              <CardHeader><CardTitle>{t("dashboard.revenueChart")}</CardTitle></CardHeader>
              <CardContent className="h-72">
                <ResponsiveContainer width="100%" height="100%">
                  <BarChart data={revenue} margin={{ top: 8, right: 8, left: 8, bottom: 0 }} barCategoryGap="15%">
                    <CartesianGrid vertical={false} stroke="var(--border)" />
                    <XAxis dataKey="date" reversed={rtl} tickFormatter={shortDate} tick={{ fontSize: 11, fill: "var(--muted-foreground)" }} tickLine={false} axisLine={{ stroke: "var(--border)" }} minTickGap={24} />
                    <YAxis orientation={rtl ? "right" : "left"} tick={{ fontSize: 11, fill: "var(--muted-foreground)" }} tickLine={false} axisLine={false} width={56} tickFormatter={(v) => num(v)} />
                    <Tooltip
                      cursor={{ fill: "var(--muted)", opacity: 0.5 }}
                      formatter={(v) => [money(Number(v)), t("reports.columns.net")]}
                      labelFormatter={(l) => date(String(l))}
                      contentStyle={{ borderRadius: 8, borderColor: "var(--border)", fontSize: 12 }}
                    />
                    <Bar dataKey="net" fill="var(--chart-1)" radius={[4, 4, 0, 0]} maxBarSize={18} />
                  </BarChart>
                </ResponsiveContainer>
              </CardContent>
            </Card>
            <Card className="xl:col-span-2">
              <CardHeader><CardTitle>{t("dashboard.subscriptionTrend")}</CardTitle></CardHeader>
              <CardContent className="h-72">
                <ResponsiveContainer width="100%" height="100%">
                  <BarChart data={data.subscriptionTrend} margin={{ top: 8, right: 8, left: 0, bottom: 0 }} barGap={2} barCategoryGap="20%">
                    <CartesianGrid vertical={false} stroke="var(--border)" />
                    <XAxis dataKey="period" reversed={rtl} tickFormatter={shortDate} tick={{ fontSize: 11, fill: "var(--muted-foreground)" }} tickLine={false} axisLine={{ stroke: "var(--border)" }} minTickGap={24} />
                    <YAxis orientation={rtl ? "right" : "left"} allowDecimals={false} tick={{ fontSize: 11, fill: "var(--muted-foreground)" }} tickLine={false} axisLine={false} width={32} />
                    <Tooltip cursor={{ fill: "var(--muted)", opacity: 0.5 }} labelFormatter={(l) => date(String(l))} contentStyle={{ borderRadius: 8, borderColor: "var(--border)", fontSize: 12 }} />
                    <Legend iconType="circle" iconSize={8} wrapperStyle={{ fontSize: 12 }} />
                    <Bar dataKey="created" name={t("dashboard.created")} fill="var(--chart-1)" radius={[4, 4, 0, 0]} maxBarSize={14} />
                    <Bar dataKey="activated" name={t("dashboard.activated")} fill="var(--chart-2)" radius={[4, 4, 0, 0]} maxBarSize={14} />
                    <Bar dataKey="expired" name={t("dashboard.expired")} fill="var(--chart-3)" radius={[4, 4, 0, 0]} maxBarSize={14} />
                  </BarChart>
                </ResponsiveContainer>
              </CardContent>
            </Card>
          </div>

          <div className="mt-6 grid gap-4 xl:grid-cols-3">
            <Card>
              <CardHeader><CardTitle>{t("dashboard.upcoming")}</CardTitle></CardHeader>
              {data.upcomingExpirations.length === 0 ? (
                <EmptyState title={t("dashboard.noUpcoming")} icon={CalendarClock} />
              ) : (
                <Table>
                  <TBody>
                    {data.upcomingExpirations.map((s) => (
                      <TR key={s.id}>
                        <TD><Link href={`/subscriptions/${s.id}`} className="block font-medium hover:underline">{s.member.fullName}</Link><div className="text-xs text-muted-foreground">{s.plan}</div></TD>
                        <TD className="text-end"><span className="num text-sm">{date(s.endDate)}</span>{s.autoRenew && <div><Badge variant="info">{t("subscriptions.autoRenew")}</Badge></div>}</TD>
                      </TR>
                    ))}
                  </TBody>
                </Table>
              )}
            </Card>
            <Card>
              <CardHeader><CardTitle>{t("dashboard.recentPayments")}</CardTitle></CardHeader>
              <Table>
                <TBody>
                  {data.recentPayments.length === 0 && <TR><TD className="py-8 text-center text-muted-foreground">{t("common.noResults")}</TD></TR>}
                  {data.recentPayments.map((p) => (
                    <TR key={p.id}>
                      <TD><Link href={`/payments/${p.id}`} className="block font-medium hover:underline">{p.member.fullName}</Link><div className="num text-xs text-muted-foreground">{p.transactionId} · {dateTime(p.paidAt)}</div></TD>
                      <TD className="text-end"><MoneyText value={p.amount} className={Number(p.amount) < 0 ? "text-destructive" : ""} /></TD>
                    </TR>
                  ))}
                </TBody>
              </Table>
            </Card>
            <Card>
              <CardHeader><CardTitle>{t("dashboard.recentRenewals")}</CardTitle></CardHeader>
              <Table>
                <TBody>
                  {data.recentRenewals.length === 0 && <TR><TD className="py-8 text-center text-muted-foreground">{t("common.noResults")}</TD></TR>}
                  {data.recentRenewals.map((r) => (
                    <TR key={r.id}>
                      <TD><span className="block font-medium">{r.member.fullName}</span><div className="text-xs text-muted-foreground">{r.plan} · {t(`subscriptions.renewalTypes.${r.type}`)}</div></TD>
                      <TD className="text-end"><MoneyText value={r.amount} /><div className="num text-xs text-muted-foreground">→ {date(r.periodEnd)}</div></TD>
                    </TR>
                  ))}
                </TBody>
              </Table>
            </Card>
          </div>
        </>
      )}
    </div>
  );
}
