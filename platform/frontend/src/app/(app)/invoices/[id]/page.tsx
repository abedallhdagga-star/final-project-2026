"use client";
import * as React from "react";
import Link from "next/link";
import { useParams } from "next/navigation";
import { Ban, CreditCard } from "lucide-react";
import { Card, CardContent, CardHeader, CardTitle } from "@/components/ui/card";
import { Button } from "@/components/ui/button";
import { Table, TBody, TD, TH, THead, TR } from "@/components/ui/table";
import { DescriptionList, Skeleton } from "@/components/ui/misc";
import { MoneyText, PageHeader, ReasonDialog, StatusBadge } from "@/components/shared";
import { RecordPaymentDialog } from "@/components/dialogs";
import { useApi, useApiMutation } from "@/lib/hooks";
import { useI18n } from "@/lib/i18n";
import { useAuth } from "@/lib/auth";
import { P } from "@/lib/constants";
import type { Invoice } from "@/lib/types";

type InvoiceDetail = Invoice & { allocations?: { id: string; amount: string; source: string; createdAt: string; payment: { id: string; transactionId: string } }[] };

export default function InvoiceDetailPage() {
  const { id } = useParams<{ id: string }>();
  const { t, date, dateTime } = useI18n();
  const { can } = useAuth();
  const { data: inv, isLoading } = useApi<InvoiceDetail>(["invoice", id], `/invoices/${id}`);
  const [dialog, setDialog] = React.useState<null | "void" | "pay">(null);
  const voidM = useApiMutation<string>((reason) => ({ path: `/invoices/${id}/void`, method: "POST", body: { reason } }), {
    invalidate: [["invoice"], ["invoices"], ["member"], ["members"], ["subscription"], ["subscriptions"], ["debts"], ["dashboard"]], success: t("common.saved"), onSuccess: () => setDialog(null),
  });
  if (isLoading || !inv) return <Skeleton className="h-64" />;
  const open = inv.status === "ISSUED" || inv.status === "PARTIALLY_PAID";
  return (
    <div>
      <PageHeader
        title={`${t("invoices.number")} ${inv.invoiceNumber}`}
        subtitle={inv.member?.fullName}
        actions={
          <>
            {can(P.PAYMENTS_WRITE) && open && <Button onClick={() => setDialog("pay")}><CreditCard />{t("members.recordPayment")}</Button>}
            {can(P.INVOICES_VOID) && open && <Button variant="destructive" onClick={() => setDialog("void")}><Ban />{t("invoices.void")}</Button>}
          </>
        }
      />
      <div className="grid gap-4 lg:grid-cols-3">
        <Card className="lg:col-span-2">
          <CardHeader className="flex-row items-center justify-between"><CardTitle>{t("common.details")}</CardTitle><StatusBadge kind="invoice" status={inv.status} /></CardHeader>
          <CardContent>
            <DescriptionList className="sm:grid-cols-3" items={[
              { label: t("common.member"), value: inv.member ? <Link href={`/members/${inv.member.id}`} className="hover:underline">{inv.member.fullName}</Link> : "—" },
              { label: t("common.type"), value: t(`invoices.types.${inv.type}`) },
              { label: t("nav.subscriptions"), value: inv.subscription ? <Link href={`/subscriptions/${inv.subscription.id}`} className="num hover:underline">{inv.subscription.subscriptionNo}</Link> : "—" },
              { label: t("invoices.issueDate"), value: <span className="num">{date(inv.issueDate)}</span> },
              { label: t("invoices.dueDate"), value: <span className="num">{date(inv.dueDate)}</span> },
              { label: t("common.total"), value: <MoneyText value={inv.total} /> },
              { label: t("common.paid"), value: <MoneyText value={inv.amountPaid} /> },
              { label: t("common.outstanding"), value: inv.status === "VOID" ? "—" : <MoneyText value={Number(inv.total) - Number(inv.amountPaid)} colored /> },
            ]} />
            {inv.notes && <p className="mt-4 rounded-md bg-muted p-2 text-sm">{inv.notes}</p>}
            {inv.voidReason && <p className="mt-2 rounded-md bg-destructive/10 p-2 text-sm text-destructive">{t("common.reason")}: {inv.voidReason}</p>}
          </CardContent>
        </Card>
        <Card>
          <CardHeader><CardTitle>{t("payments.allocations")}</CardTitle></CardHeader>
          <CardContent>
            {!inv.allocations?.length ? <p className="text-sm text-muted-foreground">{t("common.none")}</p> : (
              <ul className="space-y-2 text-sm">
                {inv.allocations.map((a) => (
                  <li key={a.id} className="flex justify-between gap-2">
                    <span><Link href={`/payments/${a.payment.id}`} className="num hover:underline">{a.payment.transactionId}</Link><span className="block text-xs text-muted-foreground">{a.source} · {dateTime(a.createdAt)}</span></span>
                    <MoneyText value={a.amount} className={Number(a.amount) < 0 ? "text-destructive" : ""} />
                  </li>
                ))}
              </ul>
            )}
          </CardContent>
        </Card>
      </div>
      <Card className="mt-4">
        <CardHeader><CardTitle>{t("invoices.items")}</CardTitle></CardHeader>
        <Table>
          <THead><TR><TH>{t("common.description")}</TH><TH>{t("common.quantity")}</TH><TH>{t("common.unitPrice")}</TH><TH>{t("common.discount")}</TH><TH>{t("common.total")}</TH></TR></THead>
          <TBody>
            {inv.items?.map((i) => (
              <TR key={i.id}><TD>{i.description}</TD><TD className="num">{i.quantity}</TD><TD><MoneyText value={i.unitPrice} /></TD><TD><MoneyText value={i.discount} /></TD><TD><MoneyText value={i.lineTotal} /></TD></TR>
            ))}
          </TBody>
        </Table>
      </Card>
      <ReasonDialog open={dialog === "void"} onOpenChange={(v) => !v && setDialog(null)} title={t("invoices.voidTitle")} description={t("invoices.voidHint")} destructive loading={voidM.isPending} onConfirm={(r) => voidM.mutate(r)} />
      <RecordPaymentDialog open={dialog === "pay"} onOpenChange={(v) => !v && setDialog(null)} memberId={inv.memberId} />
    </div>
  );
}
