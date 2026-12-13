"use client";
import * as React from "react";
import { Play, Plus } from "lucide-react";
import { Card, CardContent, CardHeader, CardTitle } from "@/components/ui/card";
import { Button } from "@/components/ui/button";
import { Input, NativeSelect } from "@/components/ui/input";
import { Field } from "@/components/ui/label";
import { Switch } from "@/components/ui/switch";
import { Badge } from "@/components/ui/badge";
import { Tabs, TabsContent, TabsList, TabsTrigger } from "@/components/ui/tabs";
import { Table, TBody, TD, TH, THead, TR } from "@/components/ui/table";
import { Dialog, DialogContent, DialogFooter, DialogHeader, DialogTitle } from "@/components/ui/dialog";
import { EmptyState, Skeleton } from "@/components/ui/misc";
import { PageHeader, Pagination, StatusBadge } from "@/components/shared";
import { useApi, useApiMutation } from "@/lib/hooks";
import { useI18n } from "@/lib/i18n";
import { useAuth } from "@/lib/auth";
import { P } from "@/lib/constants";
import type { Paginated } from "@/lib/api";
import type { PaymentMethod } from "@/lib/types";

type Values = Record<string, string | number | boolean | number[] | string[]>;
const JOBS = ["freezes", "expire", "renewals", "reminders", "notifications"];
const CHANNELS = ["EMAIL", "SMS", "WHATSAPP"];
const SELECTS: Record<string, string[]> = {
  "billing.allocationStrategy": ["OLDEST_DUE_FIRST", "OLDEST_ISSUED_FIRST"],
  "subscriptions.activationPolicy": ["FULL_PAYMENT", "FIRST_PAYMENT", "IMMEDIATE"],
  "renewal.debtPolicy": ["ANY_OUTSTANDING", "OVERDUE_ONLY"],
};
const GROUPS = {
  general: ["business.name", "business.timezone", "business.currency"],
  billing: ["billing.invoiceDueDays", "billing.allocationStrategy", "billing.applyCreditToNewInvoices", "subscriptions.activationPolicy", "subscriptions.allowOverlap", "renewal.debtPolicy", "renewal.autoRenewWindowDays"],
  notifications: ["notifications.expiryReminderDays", "notifications.channels"],
};

export default function SettingsPage() {
  const { t } = useI18n();
  const { can } = useAuth();
  return (
    <div>
      <PageHeader title={t("settings.title")} subtitle={t("settings.subtitle")} />
      <Tabs defaultValue="rules">
        <TabsList>
          <TabsTrigger value="rules">{t("settings.billing")}</TabsTrigger>
          <TabsTrigger value="methods">{t("settings.methods")}</TabsTrigger>
          {can(P.NOTIFICATIONS_READ) && <TabsTrigger value="notifications">{t("settings.notifications")}</TabsTrigger>}
          <TabsTrigger value="jobs">{t("settings.jobs")}</TabsTrigger>
        </TabsList>
        <TabsContent value="rules"><RulesForm /></TabsContent>
        <TabsContent value="methods"><MethodsTab /></TabsContent>
        <TabsContent value="notifications"><NotificationsTab /></TabsContent>
        <TabsContent value="jobs"><JobsTab /></TabsContent>
      </Tabs>
    </div>
  );
}

function RulesForm() {
  const { t, setCurrency } = useI18n();
  const { can } = useAuth();
  const { data } = useApi<{ values: Values }>(["settings"], "/settings");
  const [draft, setDraft] = React.useState<Values>({});
  const v: Values | null = data ? { ...data.values, ...draft } : null;
  const writable = can(P.SETTINGS_WRITE);
  const changed = data && v ? Object.fromEntries(Object.entries(v).filter(([k, x]) => JSON.stringify(x) !== JSON.stringify(data.values[k]))) : {};
  const save = useApiMutation(() => ({ path: "/settings", method: "PATCH", body: { values: changed } }), {
    invalidate: [["settings"]], success: t("common.saved"), onSuccess: (r) => { setDraft({}); const c = (r as { values: Values }).values["business.currency"]; if (typeof c === "string") setCurrency(c); },
  });
  if (!v) return <Skeleton className="h-96" />;
  const set = (k: string, x: Values[string]) => setDraft((cur) => ({ ...cur, [k]: x }));

  const control = (k: string) => {
    const val = v[k];
    if (typeof val === "boolean") return <Switch checked={val} disabled={!writable} onCheckedChange={(x) => set(k, x)} />;
    if (SELECTS[k]) return <NativeSelect value={String(val)} disabled={!writable} onChange={(e) => set(k, e.target.value)}>{SELECTS[k].map((o) => <option key={o} value={o}>{t(`settings.options.${o}`)}</option>)}</NativeSelect>;
    if (k === "notifications.channels") {
      const list = val as string[];
      return <div className="flex gap-4">{CHANNELS.map((c) => <label key={c} className="flex items-center gap-2 text-sm"><Switch checked={list.includes(c)} disabled={!writable} onCheckedChange={(x) => set(k, x ? [...list, c] : list.filter((y) => y !== c))} />{c}</label>)}</div>;
    }
    if (Array.isArray(val)) return <Input dir="ltr" disabled={!writable} defaultValue={val.join(", ")} onBlur={(e) => set(k, e.target.value.split(",").map((x) => Number(x.trim())).filter((x) => Number.isInteger(x)))} />;
    if (typeof val === "number") return <Input type="number" disabled={!writable} value={val} onChange={(e) => set(k, Number(e.target.value))} />;
    return <Input disabled={!writable} dir={k === "business.name" ? undefined : "ltr"} value={String(val)} onChange={(e) => set(k, k === "business.currency" ? e.target.value.toUpperCase() : e.target.value)} />;
  };

  return (
    <div className="grid gap-4">
      {(Object.keys(GROUPS) as (keyof typeof GROUPS)[]).map((g) => (
        <Card key={g}>
          <CardHeader><CardTitle>{t(`settings.${g}`)}</CardTitle></CardHeader>
          <CardContent className="grid gap-4 md:grid-cols-2">
            {GROUPS[g].map((k) => <Field key={k} label={t(`settings.keys.${k}`)}>{control(k)}</Field>)}
          </CardContent>
        </Card>
      ))}
      {writable && <div><Button disabled={!Object.keys(changed).length} loading={save.isPending} onClick={() => save.mutate(undefined)}>{t("common.save")}</Button></div>}
    </div>
  );
}

function MethodsTab() {
  const { t } = useI18n();
  const { can } = useAuth();
  const { data } = useApi<PaymentMethod[]>(["payment-methods"], "/payment-methods");
  const [open, setOpen] = React.useState(false);
  const [f, setF] = React.useState({ code: "", nameEn: "", nameAr: "" });
  const create = useApiMutation(() => ({ path: "/payment-methods", method: "POST", body: f }), { invalidate: [["payment-methods"]], success: t("common.saved"), onSuccess: () => { setOpen(false); setF({ code: "", nameEn: "", nameAr: "" }); } });
  const toggle = useApiMutation<PaymentMethod>((m) => ({ path: `/payment-methods/${m.id}`, method: "PATCH", body: { isActive: !m.isActive } }), { invalidate: [["payment-methods"]], success: t("common.saved") });
  const writable = can(P.SETTINGS_WRITE);
  return (
    <Card>
      <CardHeader className="flex-row items-center justify-between"><CardTitle>{t("settings.methods")}</CardTitle>{writable && <Button size="sm" onClick={() => setOpen(true)}><Plus />{t("settings.addMethod")}</Button>}</CardHeader>
      <Table>
        <THead><TR><TH>{t("settings.code")}</TH><TH>{t("settings.nameEn")}</TH><TH>{t("settings.nameAr")}</TH><TH>{t("settings.active")}</TH></TR></THead>
        <TBody>
          {data?.map((m) => (
            <TR key={m.id}><TD className="num">{m.code}</TD><TD>{m.nameEn}</TD><TD>{m.nameAr}</TD><TD><Switch checked={m.isActive} disabled={!writable} onCheckedChange={() => toggle.mutate(m)} /></TD></TR>
          ))}
        </TBody>
      </Table>
      <Dialog open={open} onOpenChange={setOpen}>
        <DialogContent>
          <DialogHeader><DialogTitle>{t("settings.addMethod")}</DialogTitle></DialogHeader>
          <div className="grid gap-3">
            <Field label={t("settings.code")} hint="WALLET"><Input dir="ltr" value={f.code} onChange={(e) => setF({ ...f, code: e.target.value.toUpperCase().replace(/[^A-Z0-9_]/g, "") })} /></Field>
            <Field label={t("settings.nameEn")}><Input dir="ltr" value={f.nameEn} onChange={(e) => setF({ ...f, nameEn: e.target.value })} /></Field>
            <Field label={t("settings.nameAr")}><Input dir="rtl" value={f.nameAr} onChange={(e) => setF({ ...f, nameAr: e.target.value })} /></Field>
          </div>
          <DialogFooter>
            <Button variant="outline" onClick={() => setOpen(false)}>{t("common.cancel")}</Button>
            <Button disabled={!/^[A-Z][A-Z0-9_]{1,39}$/.test(f.code) || f.nameEn.trim().length < 2 || f.nameAr.trim().length < 2} loading={create.isPending} onClick={() => create.mutate(undefined)}>{t("common.create")}</Button>
          </DialogFooter>
        </DialogContent>
      </Dialog>
    </Card>
  );
}

function NotificationsTab() {
  const { t, dateTime } = useI18n();
  const [page, setPage] = React.useState(1);
  const channels = useApi<{ channel: string; configured: boolean }[]>(["notifications", "channels"], "/notifications/channels");
  const list = useApi<Paginated<{ id: string; channel: string; type: string; recipient: string | null; subject: string | null; status: string; lastError: string | null; createdAt: string; member: { fullName: string } | null }>>(["notifications", page], `/notifications?page=${page}&pageSize=20`, { keepPrevious: true });
  return (
    <div className="grid gap-4">
      <div className="flex flex-wrap gap-2">
        {channels.data?.map((c) => <Badge key={c.channel} variant={c.configured ? "success" : "secondary"}>{c.channel}: {c.configured ? t("settings.configured") : t("settings.notConfigured")}</Badge>)}
      </div>
      <Card>
        {!list.data?.data.length ? <EmptyState title={t("common.noResults")} /> : (
          <Table>
            <THead><TR><TH>{t("common.date")}</TH><TH>{t("settings.channel")}</TH><TH>{t("common.member")}</TH><TH>{t("settings.recipient")}</TH><TH>{t("settings.subjectCol")}</TH><TH>{t("common.status")}</TH></TR></THead>
            <TBody>
              {list.data.data.map((n) => (
                <TR key={n.id}>
                  <TD className="num text-xs">{dateTime(n.createdAt)}</TD><TD>{n.channel}</TD><TD>{n.member?.fullName ?? "—"}</TD>
                  <TD dir="ltr" className="text-xs">{n.recipient ?? "—"}</TD><TD className="max-w-xs truncate">{n.subject ?? n.type}</TD>
                  <TD title={n.lastError ?? undefined}><StatusBadge kind="notification" status={n.status} /></TD>
                </TR>
              ))}
            </TBody>
          </Table>
        )}
        <Pagination meta={list.data?.meta} onPage={setPage} />
      </Card>
    </div>
  );
}

function JobsTab() {
  const { t, dateTime } = useI18n();
  const { can } = useAuth();
  const runs = useApi<{ id: string; job: string; startedAt: string; finishedAt: string | null; status: string; result: unknown; error: string | null }[]>(["jobs"], "/jobs/runs");
  const run = useApiMutation<string>((name) => ({ path: `/jobs/${name}/run`, method: "POST" }), { invalidate: [["jobs"], ["dashboard"], ["subscriptions"], ["notifications"]], success: t("common.saved") });
  return (
    <div className="grid gap-4">
      {can(P.SETTINGS_WRITE) && (
        <div className="flex flex-wrap gap-2">
          {JOBS.map((j) => <Button key={j} variant="outline" size="sm" loading={run.isPending && run.variables === j} onClick={() => run.mutate(j)}><Play />{t(`settings.jobNames.${j}`)}</Button>)}
        </div>
      )}
      <Card>
        <CardHeader><CardTitle>{t("settings.lastRuns")}</CardTitle></CardHeader>
        <Table>
          <THead><TR><TH>{t("settings.job")}</TH><TH>{t("settings.started")}</TH><TH>{t("common.status")}</TH><TH>{t("settings.result")}</TH></TR></THead>
          <TBody>
            {runs.data?.map((r) => (
              <TR key={r.id}>
                <TD>{t(`settings.jobNames.${r.job}`)}</TD>
                <TD className="num text-xs">{dateTime(r.startedAt)}</TD>
                <TD><Badge variant={r.status === "SUCCESS" ? "success" : r.status === "FAILED" ? "destructive" : "secondary"}>{r.status}</Badge></TD>
                <TD dir="ltr" className="max-w-md truncate font-mono text-xs" title={r.error ?? JSON.stringify(r.result)}>{r.error ?? JSON.stringify(r.result)}</TD>
              </TR>
            ))}
          </TBody>
        </Table>
      </Card>
    </div>
  );
}
