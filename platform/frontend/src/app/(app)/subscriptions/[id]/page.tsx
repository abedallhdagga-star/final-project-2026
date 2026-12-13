"use client";
import * as React from "react";
import Link from "next/link";
import { useParams } from "next/navigation";
import { Ban, CreditCard, PauseCircle, PlayCircle, RefreshCw, RotateCcw, ShieldAlert } from "lucide-react";
import { Card, CardContent, CardHeader, CardTitle } from "@/components/ui/card";
import { Button } from "@/components/ui/button";
import { Input, Textarea } from "@/components/ui/input";
import { Field } from "@/components/ui/label";
import { Switch } from "@/components/ui/switch";
import { Badge } from "@/components/ui/badge";
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from "@/components/ui/dialog";
import { Tabs, TabsContent, TabsList, TabsTrigger } from "@/components/ui/tabs";
import { Table, TBody, TD, TH, THead, TR } from "@/components/ui/table";
import { DescriptionList, EmptyState, Skeleton } from "@/components/ui/misc";
import { MoneyText, OverrideFields, PageHeader, ReasonDialog, StatusBadge } from "@/components/shared";
import { RecordPaymentDialog, RenewDialog } from "@/components/dialogs";
import { useApi, useApiMutation } from "@/lib/hooks";
import { useI18n } from "@/lib/i18n";
import { useAuth } from "@/lib/auth";
import { P } from "@/lib/constants";
import type { Invoice, SubscriptionDetail } from "@/lib/types";
import { addDaysStr, idempotencyKey, todayLocal } from "@/lib/utils";

interface History {
  renewals: { id: string; type: string; previousEndDate: string | null; periodStart: string; periodEnd: string; amount: string; overrideReason: string | null; createdAt: string; invoice: { invoiceNumber: string } | null }[];
  statusChanges: { id: string; fromStatus: string | null; toStatus: string; reason: string | null; createdAt: string }[];
  invoices: Invoice[];
}

const INVALIDATE = [["subscription"], ["subscriptions"], ["member"], ["members"], ["dashboard"], ["invoices"]];

function useReasonAction(id: string, path: string, onDone: () => void) {
  const { t } = useI18n();
  return useApiMutation<string>((reason) => ({ path: `/subscriptions/${id}/${path}`, method: "POST", body: { reason } }), { invalidate: INVALIDATE, success: t("common.saved"), onSuccess: onDone });
}

export default function SubscriptionDetailPage() {
  const { id } = useParams<{ id: string }>();
  const { t, date, dateTime } = useI18n();
  const { can } = useAuth();
  const { data: s, isLoading } = useApi<SubscriptionDetail>(["subscription", id], `/subscriptions/${id}`);
  const history = useApi<History>(["subscription", id, "history"], `/subscriptions/${id}/history`);
  const [dialog, setDialog] = React.useState<null | "renew" | "freeze" | "cancel" | "suspend" | "restore" | "pay">(null);
  const close = (v: boolean) => { if (!v) setDialog(null); };

  const done = () => setDialog(null);
  const cancel = useReasonAction(id, "cancel", done);
  const suspend = useReasonAction(id, "suspend", done);
  const restore = useReasonAction(id, "restore", done);
  const resume = useApiMutation(() => ({ path: `/subscriptions/${id}/resume`, method: "POST", body: {} }), { invalidate: INVALIDATE, success: t("common.saved") });
  const cancelFreeze = useApiMutation<string>((fid) => ({ path: `/subscriptions/${id}/freezes/${fid}/cancel`, method: "POST", body: {} }), { invalidate: INVALIDATE, success: t("common.saved") });
  const autoRenew = useApiMutation<boolean>((v) => ({ path: `/subscriptions/${id}`, method: "PATCH", body: { autoRenew: v } }), { invalidate: INVALIDATE, success: t("common.saved") });

  if (isLoading || !s) return <div className="space-y-4"><Skeleton className="h-10 w-64" /><Skeleton className="h-48" /></div>;
  const fa = s.freezeAllowance;
  const renewable = ["ACTIVE", "EXPIRED", "FROZEN"].includes(s.status);
  const scheduled = s.freezes.find((f) => f.status === "SCHEDULED");

  return (
    <div>
      <PageHeader
        title={`${s.plan?.name ?? ""} · ${s.subscriptionNo}`}
        subtitle={s.member ? `${s.member.fullName} · ${s.member.memberCode}` : undefined}
        actions={
          <>
            {can(P.SUBSCRIPTIONS_WRITE) && renewable && <Button onClick={() => setDialog("renew")}><RefreshCw />{t("subscriptions.renew")}</Button>}
            {can(P.PAYMENTS_WRITE) && <Button variant="outline" onClick={() => setDialog("pay")}><CreditCard />{t("members.recordPayment")}</Button>}
            {can(P.SUBSCRIPTIONS_FREEZE) && s.status === "ACTIVE" && (s.freezeAllowance.remainingDays > 0 || can(P.SUBSCRIPTIONS_OVERRIDE)) && <Button variant="outline" onClick={() => setDialog("freeze")}><PauseCircle />{t("subscriptions.freeze")}</Button>}
            {can(P.SUBSCRIPTIONS_FREEZE) && s.status === "FROZEN" && <Button variant="outline" loading={resume.isPending} onClick={() => resume.mutate(undefined)}><PlayCircle />{t("subscriptions.resume")}</Button>}
            {can(P.SUBSCRIPTIONS_SUSPEND) && s.status === "ACTIVE" && <Button variant="outline" onClick={() => setDialog("suspend")}><ShieldAlert />{t("subscriptions.suspend")}</Button>}
            {can(P.SUBSCRIPTIONS_RESTORE) && ["CANCELLED", "SUSPENDED"].includes(s.status) && <Button variant="outline" onClick={() => setDialog("restore")}><RotateCcw />{t("subscriptions.restore")}</Button>}
            {can(P.SUBSCRIPTIONS_CANCEL) && ["ACTIVE", "FROZEN", "PENDING", "SUSPENDED"].includes(s.status) && <Button variant="destructive" onClick={() => setDialog("cancel")}><Ban />{t("subscriptions.cancel")}</Button>}
          </>
        }
      />

      <div className="grid gap-4 lg:grid-cols-3">
        <Card className="lg:col-span-2">
          <CardHeader className="flex-row items-center justify-between"><CardTitle>{t("common.details")}</CardTitle><StatusBadge kind="subscription" status={s.status} /></CardHeader>
          <CardContent>
            <DescriptionList className="sm:grid-cols-3" items={[
              { label: t("common.member"), value: s.member ? <Link href={`/members/${s.member.id}`} className="hover:underline">{s.member.fullName}</Link> : "—" },
              { label: t("subscriptions.start"), value: <span className="num">{date(s.startDate ?? s.plannedStartDate)}</span> },
              { label: t("subscriptions.end"), value: <span className="num">{date(s.endDate)}</span> },
              { label: t("subscriptions.price"), value: <MoneyText value={s.price} /> },
              { label: t("common.discount"), value: <MoneyText value={s.discount} /> },
              { label: t("subscriptions.daysRemainingLabel"), value: s.status === "ACTIVE" || s.status === "FROZEN" ? <span className="num">{s.daysRemaining}</span> : "—" },
              { label: t("subscriptions.amountPaid"), value: <MoneyText value={s.amountPaid} /> },
              { label: t("subscriptions.outstanding"), value: <MoneyText value={s.outstandingBalance} colored /> },
              {
                label: t("subscriptions.autoRenew"),
                value: <Switch checked={s.autoRenew} disabled={!can(P.SUBSCRIPTIONS_WRITE) || autoRenew.isPending || ["CANCELLED", "SUSPENDED"].includes(s.status)} onCheckedChange={(v) => autoRenew.mutate(v)} />,
              },
            ]} />
            {s.statusReason && <p className="mt-4 rounded-md bg-muted p-2 text-sm">{t("common.reason")}: {s.statusReason}</p>}
          </CardContent>
        </Card>
        <Card>
          <CardHeader><CardTitle>{t("subscriptions.freezeAllowance")}</CardTitle></CardHeader>
          <CardContent className="space-y-3">
            <p className="text-sm">{t("subscriptions.freezeRemaining", { remaining: fa.remainingDays, max: fa.maxDays, used: fa.usedCount, count: fa.maxCount })}</p>
            <div className="h-2 overflow-hidden rounded-full bg-muted">
              <div className="h-full bg-info" style={{ width: `${fa.maxDays ? Math.min(100, ((fa.usedDays + fa.reservedDays) / fa.maxDays) * 100) : 0}%` }} />
            </div>
            {scheduled && (
              <div className="flex items-center justify-between rounded-md border p-2 text-sm">
                <span><Badge variant="warning">{t("subscriptions.scheduled")}</Badge> <span className="num">{date(scheduled.startDate)} – {date(scheduled.endDate)}</span></span>
                {can(P.SUBSCRIPTIONS_FREEZE) && <Button size="sm" variant="ghost" loading={cancelFreeze.isPending} onClick={() => cancelFreeze.mutate(scheduled.id)}>{t("subscriptions.cancelFreeze")}</Button>}
              </div>
            )}
          </CardContent>
        </Card>
      </div>

      <Tabs defaultValue="renewals" className="mt-6">
        <TabsList>
          <TabsTrigger value="renewals">{t("subscriptions.renewals")}</TabsTrigger>
          <TabsTrigger value="invoices">{t("subscriptions.invoices")}</TabsTrigger>
          <TabsTrigger value="freezes">{t("subscriptions.freezes")}</TabsTrigger>
          <TabsTrigger value="status">{t("subscriptions.statusChanges")}</TabsTrigger>
        </TabsList>
        <TabsContent value="renewals">
          <Card>
            {!history.data?.renewals.length ? <EmptyState title={t("common.noResults")} /> : (
              <Table>
                <THead><TR><TH>{t("common.type")}</TH><TH>{t("common.period")}</TH><TH>{t("common.amount")}</TH><TH>{t("invoices.number")}</TH><TH>{t("common.createdAt")}</TH></TR></THead>
                <TBody>
                  {history.data.renewals.map((r) => (
                    <TR key={r.id}>
                      <TD>{t(`subscriptions.renewalTypes.${r.type}`)}{r.overrideReason && <Badge variant="warning" className="ms-2" title={r.overrideReason}>{t("common.override")}</Badge>}</TD>
                      <TD className="num">{date(r.periodStart)} – {date(r.periodEnd)}</TD>
                      <TD><MoneyText value={r.amount} /></TD>
                      <TD className="num">{r.invoice?.invoiceNumber ?? "—"}</TD>
                      <TD className="num text-xs">{dateTime(r.createdAt)}</TD>
                    </TR>
                  ))}
                </TBody>
              </Table>
            )}
          </Card>
        </TabsContent>
        <TabsContent value="invoices">
          <Card>
            {!history.data?.invoices.length ? <EmptyState title={t("invoices.emptyTitle")} /> : (
              <Table>
                <THead><TR><TH>{t("invoices.number")}</TH><TH>{t("common.type")}</TH><TH>{t("invoices.dueDate")}</TH><TH>{t("common.total")}</TH><TH>{t("common.paid")}</TH><TH>{t("common.status")}</TH></TR></THead>
                <TBody>
                  {history.data.invoices.map((i) => (
                    <TR key={i.id}>
                      <TD><Link href={`/invoices/${i.id}`} className="num font-medium hover:underline">{i.invoiceNumber}</Link></TD>
                      <TD>{t(`invoices.types.${i.type}`)}</TD>
                      <TD className="num">{date(i.dueDate)}</TD>
                      <TD><MoneyText value={i.total} /></TD>
                      <TD><MoneyText value={i.amountPaid} /></TD>
                      <TD><StatusBadge kind="invoice" status={i.status} /></TD>
                    </TR>
                  ))}
                </TBody>
              </Table>
            )}
          </Card>
        </TabsContent>
        <TabsContent value="freezes">
          <Card>
            {!s.freezes.length ? <EmptyState title={t("common.noResults")} /> : (
              <Table>
                <THead><TR><TH>{t("common.period")}</TH><TH>{t("reports.columns.days")}</TH><TH>{t("common.reason")}</TH><TH>{t("common.status")}</TH></TR></THead>
                <TBody>
                  {s.freezes.map((f) => (
                    <TR key={f.id}>
                      <TD className="num">{date(f.startDate)} – {date(f.actualEndDate ?? f.endDate)}</TD>
                      <TD className="num">{f.creditedDays}</TD>
                      <TD className="max-w-xs truncate" title={f.reason}>{f.reason}</TD>
                      <TD><StatusBadge kind="freeze" status={f.status} /></TD>
                    </TR>
                  ))}
                </TBody>
              </Table>
            )}
          </Card>
        </TabsContent>
        <TabsContent value="status">
          <Card>
            {!history.data?.statusChanges.length ? <EmptyState title={t("common.noResults")} /> : (
              <Table>
                <THead><TR><TH>{t("common.status")}</TH><TH>{t("common.reason")}</TH><TH>{t("common.date")}</TH></TR></THead>
                <TBody>
                  {history.data.statusChanges.map((c) => (
                    <TR key={c.id}>
                      <TD className="whitespace-nowrap">{c.fromStatus ? <StatusBadge kind="subscription" status={c.fromStatus} /> : "—"} → <StatusBadge kind="subscription" status={c.toStatus} /></TD>
                      <TD>{c.reason ?? "—"}</TD>
                      <TD className="num text-xs">{dateTime(c.createdAt)}</TD>
                    </TR>
                  ))}
                </TBody>
              </Table>
            )}
          </Card>
        </TabsContent>
      </Tabs>

      <RenewDialog open={dialog === "renew"} onOpenChange={close} subscription={s} />
      <RecordPaymentDialog open={dialog === "pay"} onOpenChange={close} memberId={s.memberId} renewSubscriptionId={renewable ? s.id : undefined} />
      <FreezeDialog open={dialog === "freeze"} onOpenChange={close} subscription={s} />
      <ReasonDialog open={dialog === "cancel"} onOpenChange={close} title={t("subscriptions.cancel")} description={t("subscriptions.cancelConfirm")} destructive loading={cancel.isPending} onConfirm={(r) => cancel.mutate(r)} />
      <ReasonDialog open={dialog === "suspend"} onOpenChange={close} title={t("subscriptions.suspend")} destructive loading={suspend.isPending} onConfirm={(r) => suspend.mutate(r)} />
      <ReasonDialog open={dialog === "restore"} onOpenChange={close} title={t("subscriptions.restore")} loading={restore.isPending} onConfirm={(r) => restore.mutate(r)} />
    </div>
  );
}

function FreezeDialog(props: React.ComponentProps<typeof FreezeDialogBody>) {
  return (
    <Dialog open={props.open} onOpenChange={props.onOpenChange}>
      <DialogContent>
        <FreezeDialogBody {...props} />
      </DialogContent>
    </Dialog>
  );
}

function FreezeDialogBody({ onOpenChange, subscription: s }: { open: boolean; onOpenChange: (v: boolean) => void; subscription: SubscriptionDetail }) {
  const { t } = useI18n();
  const [startDate, setStart] = React.useState(todayLocal());
  const [endDate, setEnd] = React.useState(addDaysStr(todayLocal(), Math.max(0, Math.min(6, s.freezeAllowance.remainingDays - 1))));
  const [reason, setReason] = React.useState("");
  const [override, setOverride] = React.useState(false);
  const [overrideReason, setOverrideReason] = React.useState("");
  const key = React.useRef(idempotencyKey("freeze"));
  const days = Math.round((Date.parse(endDate) - Date.parse(startDate)) / 86_400_000) + 1;
  const m = useApiMutation(() => ({ path: `/subscriptions/${s.id}/freeze`, method: "POST", idempotencyKey: key.current, body: { startDate, endDate, reason: reason.trim(), override: override ? { reason: overrideReason } : undefined } }), {
    invalidate: INVALIDATE, success: t("common.saved"), onSuccess: () => onOpenChange(false),
  });
  const valid = days >= 1 && reason.trim().length >= 3 && (!override || overrideReason.trim().length >= 3);
  return (
    <>
        <DialogHeader>
          <DialogTitle>{t("subscriptions.freeze")}</DialogTitle>
          <DialogDescription>{t("subscriptions.freezeRemaining", { remaining: s.freezeAllowance.remainingDays, max: s.freezeAllowance.maxDays, used: s.freezeAllowance.usedCount, count: s.freezeAllowance.maxCount })}</DialogDescription>
        </DialogHeader>
        <div className="grid gap-3">
          <div className="grid gap-3 sm:grid-cols-2">
            <Field label={t("subscriptions.freezeStart")}><Input type="date" value={startDate} onChange={(e) => setStart(e.target.value)} /></Field>
            <Field label={t("subscriptions.freezeEnd")} hint={days >= 1 ? t("common.days", { n: days }) : undefined}><Input type="date" value={endDate} min={startDate} onChange={(e) => setEnd(e.target.value)} /></Field>
          </div>
          <Field label={t("subscriptions.freezeReason")}><Textarea rows={2} value={reason} onChange={(e) => setReason(e.target.value)} /></Field>
          <OverrideFields enabled={override} setEnabled={setOverride} reason={overrideReason} setReason={setOverrideReason} />
        </div>
        <DialogFooter>
          <Button variant="outline" onClick={() => onOpenChange(false)}>{t("common.cancel")}</Button>
          <Button disabled={!valid} loading={m.isPending} onClick={() => m.mutate(undefined)}>{t("subscriptions.freeze")}</Button>
        </DialogFooter>
    </>
  );
}
