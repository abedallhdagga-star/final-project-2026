"use client";
import Link from "next/link";
import { useParams } from "next/navigation";
import { ArrowLeft, Printer } from "lucide-react";
import { Button } from "@/components/ui/button";
import { Skeleton } from "@/components/ui/misc";
import { useMethodName } from "@/components/shared";
import { useApi } from "@/lib/hooks";
import { useI18n } from "@/lib/i18n";
import type { Payment } from "@/lib/types";

interface Receipt { business: { name: string; currency: string; timezone: string }; receiptNumber: string; payment: Payment; generatedAt: string }

export default function ReceiptPage() {
  const { id } = useParams<{ id: string }>();
  const { t, money, dateTime, date } = useI18n();
  const methodName = useMethodName();
  const { data } = useApi<Receipt>(["payment", id, "receipt"], `/payments/${id}/receipt`);
  if (!data) return <Skeleton className="mx-auto h-96 max-w-xl" />;
  const p = data.payment;
  const refunded = (p.refunds ?? []).reduce((s, r) => s + Number(r.amount), 0);
  return (
    <div className="mx-auto max-w-xl">
      <div className="no-print mb-4 flex justify-between">
        <Button variant="ghost" asChild><Link href={`/payments/${id}`}><ArrowLeft className="rtl:rotate-180" />{t("common.back")}</Link></Button>
        <Button onClick={() => window.print()}><Printer />{t("common.print")}</Button>
      </div>
      <article className="rounded-xl border bg-card p-8 shadow-xs print:border-0 print:shadow-none">
        <header className="flex items-start justify-between border-b pb-4">
          <div>
            <h1 className="text-xl font-bold">{data.business.name}</h1>
            <p className="text-sm text-muted-foreground">{t("payments.receiptTitle")}</p>
          </div>
          <div className="text-end text-sm">
            <p className="num font-semibold">{data.receiptNumber}</p>
            <p className="num text-muted-foreground">{dateTime(p.paidAt)}</p>
          </div>
        </header>
        <dl className="grid grid-cols-2 gap-y-2 py-4 text-sm">
          <dt className="text-muted-foreground">{t("common.member")}</dt><dd className="text-end font-medium">{p.member?.fullName} <span className="num text-xs text-muted-foreground">({p.member?.memberCode})</span></dd>
          <dt className="text-muted-foreground">{t("common.method")}</dt><dd className="text-end">{methodName(p.method)}</dd>
          {p.reference && (<><dt className="text-muted-foreground">{t("common.reference")}</dt><dd className="text-end">{p.reference}</dd></>)}
          <dt className="text-muted-foreground">{t("payments.issuedBy")}</dt><dd className="text-end">{p.recordedByName ?? "—"}</dd>
        </dl>
        <table className="w-full border-t text-sm">
          <thead><tr className="text-muted-foreground"><th className="py-2 text-start font-medium">{t("invoices.number")}</th><th className="py-2 text-end font-medium">{t("common.amount")}</th></tr></thead>
          <tbody>
            {(p.allocations ?? []).filter((a) => Number(a.amount) > 0).map((a) => (
              <tr key={a.id} className="border-t"><td className="num py-2">{a.invoice.invoiceNumber} <span className="text-xs text-muted-foreground">· {t(`invoices.types.${a.invoice.type}`)}</span></td><td className="num py-2 text-end">{money(a.amount)}</td></tr>
            ))}
            {Number(p.unallocatedAmount ?? 0) > 0 && <tr className="border-t"><td className="py-2">{t("payments.unallocated")}</td><td className="num py-2 text-end">{money(p.unallocatedAmount)}</td></tr>}
          </tbody>
          <tfoot>
            <tr className="border-t-2 font-bold"><td className="py-3">{t("common.total")}</td><td className="num py-3 text-end text-lg">{money(p.amount)}</td></tr>
            {refunded > 0 && <tr><td className="text-destructive">{t("payments.refundedAmount")}</td><td className="num text-end text-destructive">−{money(refunded)}</td></tr>}
          </tfoot>
        </table>
        {p.status === "REVERSED" && <p className="mt-4 rounded-md bg-destructive/10 p-2 text-center text-sm font-semibold text-destructive">{t("payments.statuses.REVERSED")}</p>}
        <footer className="mt-8 border-t pt-4 text-center text-xs text-muted-foreground">
          <p>{t("payments.thankYou")}</p>
          <p className="num mt-1">{date(data.generatedAt)}</p>
        </footer>
      </article>
    </div>
  );
}
