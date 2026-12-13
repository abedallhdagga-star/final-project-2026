"use client";
import * as React from "react";
import { ChevronLeft, ChevronRight, Search } from "lucide-react";
import { Badge } from "@/components/ui/badge";
import { Button } from "@/components/ui/button";
import { Input, NativeSelect, Textarea } from "@/components/ui/input";
import { Field } from "@/components/ui/label";
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from "@/components/ui/dialog";
import { Switch } from "@/components/ui/switch";
import { useI18n } from "@/lib/i18n";
import { useApi } from "@/lib/hooks";
import { useAuth } from "@/lib/auth";
import { P } from "@/lib/constants";
import type { Member, PaymentMethod } from "@/lib/types";
import type { Paginated, Paginated as P2 } from "@/lib/api";
import { cn } from "@/lib/utils";

export function PageHeader({ title, subtitle, actions }: { title: string; subtitle?: string; actions?: React.ReactNode }) {
  return (
    <div className="mb-6 flex flex-col gap-3 sm:flex-row sm:items-end sm:justify-between">
      <div>
        <h1 className="text-2xl font-bold tracking-tight">{title}</h1>
        {subtitle && <p className="mt-1 text-sm text-muted-foreground">{subtitle}</p>}
      </div>
      {actions && <div className="flex flex-wrap items-center gap-2">{actions}</div>}
    </div>
  );
}

const SUB_VARIANT: Record<string, "success" | "info" | "warning" | "destructive" | "secondary" | "default"> = {
  ACTIVE: "success", FROZEN: "info", PENDING: "warning", EXPIRED: "secondary", CANCELLED: "destructive", SUSPENDED: "destructive",
  INACTIVE: "secondary", ARCHIVED: "secondary", SCHEDULED: "warning", COMPLETED: "secondary",
  ISSUED: "warning", PARTIALLY_PAID: "info", PAID: "success", VOID: "secondary",
  REVERSED: "destructive", SENT: "success", FAILED: "destructive", SKIPPED: "secondary",
};

export function StatusBadge({ status, kind }: { status: string; kind: "subscription" | "member" | "plan" | "freeze" | "invoice" | "payment" | "notification" }) {
  const { t } = useI18n();
  const label =
    kind === "invoice" ? t(`invoices.statuses.${status}`)
    : kind === "payment" ? t(`payments.statuses.${status}`)
    : kind === "notification" ? t(`settings.notificationStatuses.${status}`)
    : t(`status.${kind}.${status}`);
  return <Badge variant={SUB_VARIANT[status] ?? "secondary"}><span className="size-1.5 rounded-full bg-current opacity-70" />{label}</Badge>;
}

export function MoneyText({ value, className, colored }: { value: string | number | null | undefined; className?: string; colored?: boolean }) {
  const { money } = useI18n();
  const n = Number(value ?? 0);
  return <span className={cn("num font-medium", colored && n > 0 && "text-destructive", className)}>{money(value)}</span>;
}

export function Pagination({ meta, onPage }: { meta?: P2<unknown>["meta"]; onPage: (p: number) => void }) {
  const { t, dir } = useI18n();
  if (!meta || meta.totalPages <= 1) return meta ? <div className="px-4 py-3 text-xs text-muted-foreground">{t("common.rows", { n: meta.total })}</div> : null;
  const Prev = dir === "rtl" ? ChevronRight : ChevronLeft;
  const Next = dir === "rtl" ? ChevronLeft : ChevronRight;
  return (
    <div className="flex items-center justify-between gap-2 border-t px-4 py-3 text-sm">
      <span className="text-xs text-muted-foreground">{t("common.rows", { n: meta.total })} · {t("common.page", { page: meta.page, total: meta.totalPages })}</span>
      <div className="flex gap-1">
        <Button variant="outline" size="sm" disabled={meta.page <= 1} onClick={() => onPage(meta.page - 1)}><Prev />{t("common.previous")}</Button>
        <Button variant="outline" size="sm" disabled={meta.page >= meta.totalPages} onClick={() => onPage(meta.page + 1)}>{t("common.next")}<Next /></Button>
      </div>
    </div>
  );
}

export function SearchInput({ value, onChange, placeholder, className }: { value: string; onChange: (v: string) => void; placeholder?: string; className?: string }) {
  const [local, setLocal] = React.useState(value);
  React.useEffect(() => {
    const id = setTimeout(() => { if (local !== value) onChange(local); }, 300);
    return () => clearTimeout(id);
  }, [local, value, onChange]);
  return (
    <div className={cn("relative w-full sm:w-72", className)}>
      <Search className="pointer-events-none absolute start-2.5 top-1/2 size-4 -translate-y-1/2 text-muted-foreground" />
      <Input className="ps-8" value={local} onChange={(e) => setLocal(e.target.value)} placeholder={placeholder} />
    </div>
  );
}

/** Searchable member select (server-side search). */
export function MemberPicker({ value, onChange, disabled }: { value: string; onChange: (id: string, m?: Member) => void; disabled?: boolean }) {
  const { t } = useI18n();
  const [q, setQ] = React.useState("");
  const { data } = useApi<Paginated<Member>>(["members", "picker", q], `/members?pageSize=20&status=ACTIVE${q ? `&q=${encodeURIComponent(q)}` : ""}`, { keepPrevious: true });
  const selected = data?.data.find((m) => m.id === value);
  return (
    <div className="grid gap-2">
      <SearchInput value={q} onChange={setQ} placeholder={t("members.searchPlaceholder")} className="sm:w-full" />
      <NativeSelect value={value} disabled={disabled} onChange={(e) => onChange(e.target.value, data?.data.find((m) => m.id === e.target.value))}>
        <option value="">{t("common.member")}…</option>
        {value && !selected && <option value={value}>{value.slice(0, 8)}…</option>}
        {data?.data.map((m) => <option key={m.id} value={m.id}>{m.fullName} · {m.memberCode} · {m.phone}</option>)}
      </NativeSelect>
    </div>
  );
}

export function MethodSelect({ value, onChange, includeEmpty }: { value: string; onChange: (v: string) => void; includeEmpty?: string }) {
  const { locale } = useI18n();
  const { data } = useApi<PaymentMethod[]>(["payment-methods"], "/payment-methods");
  return (
    <NativeSelect value={value} onChange={(e) => onChange(e.target.value)}>
      {includeEmpty !== undefined && <option value="">{includeEmpty}</option>}
      {data?.filter((m) => m.isActive).map((m) => <option key={m.code} value={m.code}>{locale === "ar" ? m.nameAr : m.nameEn}</option>)}
    </NativeSelect>
  );
}

export function useMethodName() {
  const { locale } = useI18n();
  return (m?: { nameEn: string; nameAr: string; code: string } | null) => (m ? (locale === "ar" ? m.nameAr : m.nameEn) : "—");
}

/** Optional override block shown only to users holding subscriptions.override. */
export function OverrideFields({ enabled, setEnabled, reason, setReason }: { enabled: boolean; setEnabled: (v: boolean) => void; reason: string; setReason: (v: string) => void }) {
  const { t } = useI18n();
  const { can } = useAuth();
  if (!can(P.SUBSCRIPTIONS_OVERRIDE)) return null;
  return (
    <div className="rounded-lg border border-warning/50 bg-warning/5 p-3">
      <label className="flex items-center justify-between gap-3 text-sm font-medium">
        {t("common.override")}
        <Switch checked={enabled} onCheckedChange={setEnabled} />
      </label>
      <p className="mt-1 text-xs text-muted-foreground">{t("common.overrideHint")}</p>
      {enabled && <Textarea className="mt-2" rows={2} value={reason} onChange={(e) => setReason(e.target.value)} placeholder={t("common.overrideReason")} />}
    </div>
  );
}

/** Confirmation dialog that asks for a reason (min 3 chars). */
export function ReasonDialog(props: React.ComponentProps<typeof ReasonDialogBody>) {
  return (
    <Dialog open={props.open} onOpenChange={props.onOpenChange}>
      <DialogContent>
        <ReasonDialogBody {...props} />
      </DialogContent>
    </Dialog>
  );
}

function ReasonDialogBody({ onOpenChange, title, description, confirmLabel, destructive, loading, onConfirm }: {
  open: boolean; onOpenChange: (v: boolean) => void; title: string; description?: string; confirmLabel?: string; destructive?: boolean; loading?: boolean; onConfirm: (reason: string) => void;
}) {
  const { t } = useI18n();
  const [reason, setReason] = React.useState("");
  return (
    <>
        <DialogHeader>
          <DialogTitle>{title}</DialogTitle>
          {description && <DialogDescription>{description}</DialogDescription>}
        </DialogHeader>
        <Field label={t("common.reason")}><Textarea value={reason} onChange={(e) => setReason(e.target.value)} rows={3} /></Field>
        <DialogFooter>
          <Button variant="outline" onClick={() => onOpenChange(false)}>{t("common.cancel")}</Button>
          <Button variant={destructive ? "destructive" : "default"} disabled={reason.trim().length < 3} loading={loading} onClick={() => onConfirm(reason.trim())}>{confirmLabel ?? t("common.confirm")}</Button>
        </DialogFooter>
    </>
  );
}

export function StatCard({ label, value, icon: Icon, hint, tone = "default" }: { label: string; value: React.ReactNode; icon: React.ComponentType<{ className?: string }>; hint?: React.ReactNode; tone?: "default" | "success" | "info" | "warning" | "destructive" }) {
  const tones = { default: "bg-primary/10 text-primary", success: "bg-success/12 text-success", info: "bg-info/12 text-info", warning: "bg-warning/18 text-[oklch(0.55_0.13_65)]", destructive: "bg-destructive/10 text-destructive" };
  return (
    <div className="rounded-xl border bg-card p-4 shadow-xs">
      <div className="flex items-start justify-between gap-3">
        <div className="min-w-0">
          <p className="truncate text-xs font-medium text-muted-foreground">{label}</p>
          <p className="mt-1.5 text-2xl font-bold tracking-tight">{value}</p>
          {hint && <p className="mt-1 text-xs text-muted-foreground">{hint}</p>}
        </div>
        <div className={cn("rounded-lg p-2", tones[tone])}><Icon className="size-5" /></div>
      </div>
    </div>
  );
}
