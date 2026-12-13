"use client";
import * as React from "react";
import Link from "next/link";
import { useParams } from "next/navigation";
import { Printer, Undo2, RotateCcw } from "lucide-react";
import { Card, CardContent, CardHeader, CardTitle } from "@/components/ui/card";
import { Button } from "@/components/ui/button";
import { Input, Textarea } from "@/components/ui/input";
import { Field } from "@/components/ui/label";
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from "@/components/ui/dialog";
import { Table, TBody, TD, TH, THead, TR } from "@/components/ui/table";
import { DescriptionList, Skeleton } from "@/components/ui/misc";
import { MethodSelect, MoneyText, PageHeader, ReasonDialog, StatusBadge, useMethodName } from "@/components/shared";
import { useApi, useApiMutation } from "@/lib/hooks";
import { useI18n } from "@/lib/i18n";
import { useAuth } from "@/lib/auth";
import { P } from "@/lib/constants";
import type { Payment } from "@/lib/types";
import { idempotencyKey } from "@/lib/utils";

const INVALIDATE = [["payment"], ["payments"], ["member"], ["members"], ["invoices"], ["dashboard"], ["debts"], ["subscription"]];

export default function PaymentDetailPage() {
  const { id } = useParams<{ id: string }>();
  const { t, dateTime } = useI18n();
  const { can } = useAuth();
  const methodName = useMethodName();
  const { data: p, isLoading } = useApi<Payment>(["payment", id], `/payments/${id}`);
  const [dialog, setDialog] = React.useState<null | "refund" | "reverse">(null);
  const reverseKey = React.useRef(idempotencyKey("rev"));
  const reverse = useApiMutation<string>((reason) => ({ path: `/payments/${id}/reverse`, method: "POST", idempotencyKey: reverseKey.current, body: { reason } }), {
    invalidate: INVALIDATE, success: t("common.saved"), onSuccess: () => setDialog(null),
  });

  if (isLoading || !p) return <Skeleton className="h-64" />;
  const isPayment = p.kind === "PAYMENT" && p.status === "COMPLETED";

  return (
    <div>
      <PageHeader
        title={`${t(`payments.kinds.${p.kind}`)} · ${p.transactionId}`}
        subtitle={p.member?.fullName}
        actions={
          <>
            {p.kind === "PAYMENT" && <Button variant="outline" asChild><Link href={`/payments/${p.id}/receipt`}><Printer />{t("payments.receipt")}</Link></Button>}
            {can(P.PAYMENTS_REFUND) && isPayment && Number(p.refundableAmount) > 0 && <Button variant="outline" onClick={() => setDialog("refund")}><Undo2 />{t("payments.refund")}</Button>}
            {can(P.PAYMENTS_REVERSE) && isPayment && Number(p.refundedAmount) === 0 && <Button variant="destructive" onClick={() => { reverseKey.current = idempotencyKey("rev"); setDialog("reverse"); }}><RotateCcw />{t("payments.reverse")}</Button>}
          </>
        }
      />
      <div className="grid gap-4 lg:grid-cols-3">
        <Card className="lg:col-span-2">
          <CardHeader className="flex-row items-center justify-between"><CardTitle>{t("common.details")}</CardTitle><StatusBadge kind="payment" status={p.status} /></CardHeader>
          <CardContent>
            <DescriptionList className="sm:grid-cols-3" items={[
              { label: t("common.member"), value: p.member ? <Link href={`/members/${p.member.id}`} className="hover:underline">{p.member.fullName} <span className="num text-xs text-muted-foreground">{p.member.memberCode}</span></Link> : "—" },
              { label: t("common.amount"), value: <MoneyText value={p.amount} className="text-lg" /> },
              { label: t("common.method"), value: methodName(p.method) },
              { label: t("payments.paidAt"), value: <span className="num">{dateTime(p.paidAt)}</span> },
              { label: t("common.reference"), value: p.reference || "—" },
              { label: t("common.recordedBy"), value: p.recordedByName ?? "—" },
              { label: t("payments.refundedAmount"), value: <MoneyText value={p.refundedAmount} /> },
              { label: t("payments.unallocated"), value: <MoneyText value={p.unallocatedAmount} /> },
              ...(p.reversesPayment ? [{ label: t("payments.reverse"), value: <Link className="num hover:underline" href={`/payments/${p.reversesPayment.id}`}>{p.reversesPayment.transactionId}</Link> }] : []),
            ]} />
            {p.notes && <p className="mt-4 rounded-md bg-muted p-2 text-sm">{p.notes}</p>}
          </CardContent>
        </Card>
        <Card>
          <CardHeader><CardTitle>{t("payments.refunds")}</CardTitle></CardHeader>
          <CardContent>
            {!p.refunds?.length ? <p className="text-sm text-muted-foreground">{t("common.none")}</p> : (
              <ul className="space-y-3 text-sm">
                {p.refunds.map((r) => (
                  <li key={r.id} className="rounded-md border p-2">
                    <div className="flex justify-between"><span className="num font-medium">{r.refundNumber}</span><MoneyText value={r.amount} className="text-destructive" /></div>
                    <p className="text-xs text-muted-foreground">{methodName(r.method)} · {dateTime(r.refundedAt)} · {r.refundedByName ?? "—"}</p>
                    <p className="mt-1 text-xs">{r.reason}</p>
                  </li>
                ))}
              </ul>
            )}
          </CardContent>
        </Card>
      </div>
      <Card className="mt-4">
        <CardHeader><CardTitle>{t("payments.allocations")}</CardTitle></CardHeader>
        <Table>
          <THead><TR><TH>{t("invoices.number")}</TH><TH>{t("common.type")}</TH><TH>{t("common.amount")}</TH><TH>{t("common.status")}</TH><TH>{t("common.date")}</TH></TR></THead>
          <TBody>
            {!p.allocations?.length && <TR><TD colSpan={5} className="py-6 text-center text-muted-foreground">{t("common.none")}</TD></TR>}
            {p.allocations?.map((a) => (
              <TR key={a.id}>
                <TD><Link href={`/invoices/${a.invoice.id}`} className="num hover:underline">{a.invoice.invoiceNumber}</Link></TD>
                <TD>{t(`invoices.types.${a.invoice.type}`)} <span className="text-xs text-muted-foreground">({a.source})</span></TD>
                <TD><MoneyText value={a.amount} className={Number(a.amount) < 0 ? "text-destructive" : ""} /></TD>
                <TD><StatusBadge kind="invoice" status={a.invoice.status} /></TD>
                <TD className="num text-xs">{dateTime(a.createdAt)}</TD>
              </TR>
            ))}
          </TBody>
        </Table>
      </Card>
      <RefundDialog open={dialog === "refund"} onOpenChange={(v) => !v && setDialog(null)} payment={p} />
      <ReasonDialog open={dialog === "reverse"} onOpenChange={(v) => !v && setDialog(null)} title={t("payments.reverseTitle")} description={t("payments.reverseHint")} destructive loading={reverse.isPending} onConfirm={(r) => reverse.mutate(r)} />
    </div>
  );
}

function RefundDialog(props: React.ComponentProps<typeof RefundDialogBody>) {
  return (
    <Dialog open={props.open} onOpenChange={props.onOpenChange}>
      <DialogContent>
        <RefundDialogBody {...props} />
      </DialogContent>
    </Dialog>
  );
}

function RefundDialogBody({ onOpenChange, payment }: { open: boolean; onOpenChange: (v: boolean) => void; payment: Payment }) {
  const { t, money } = useI18n();
  const [amount, setAmount] = React.useState(Number(payment.refundableAmount).toFixed(2));
  const [reason, setReason] = React.useState("");
  const [method, setMethod] = React.useState(payment.method.code);
  const key = React.useRef(idempotencyKey("refund"));
  const m = useApiMutation(() => ({ path: `/payments/${payment.id}/refund`, method: "POST", idempotencyKey: key.current, body: { amount, reason: reason.trim(), method } }), {
    invalidate: INVALIDATE, success: t("common.saved"), onSuccess: () => onOpenChange(false),
  });
  const valid = /^\d{1,10}(\.\d{1,2})?$/.test(amount) && Number(amount) > 0 && Number(amount) <= Number(payment.refundableAmount) && reason.trim().length >= 3;
  return (
    <>
        <DialogHeader><DialogTitle>{t("payments.refundTitle")}</DialogTitle><DialogDescription>{t("payments.refundable", { amount: money(payment.refundableAmount) })}</DialogDescription></DialogHeader>
        <div className="grid gap-3">
          <div className="grid gap-3 sm:grid-cols-2">
            <Field label={t("common.amount")}><Input inputMode="decimal" className="num" value={amount} onChange={(e) => setAmount(e.target.value.trim())} /></Field>
            <Field label={t("payments.refundMethod")}><MethodSelect value={method} onChange={setMethod} /></Field>
          </div>
          <Field label={t("common.reason")}><Textarea rows={2} value={reason} onChange={(e) => setReason(e.target.value)} /></Field>
        </div>
        <DialogFooter>
          <Button variant="outline" onClick={() => onOpenChange(false)}>{t("common.cancel")}</Button>
          <Button variant="destructive" disabled={!valid} loading={m.isPending} onClick={() => m.mutate(undefined)}>{t("payments.refund")}</Button>
        </DialogFooter>
    </>
  );
}
