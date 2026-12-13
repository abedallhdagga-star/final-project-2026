"use client";
import * as React from "react";
import Link from "next/link";
import { CreditCard, Plus } from "lucide-react";
import { Card } from "@/components/ui/card";
import { Button } from "@/components/ui/button";
import { Input, NativeSelect } from "@/components/ui/input";
import { Badge } from "@/components/ui/badge";
import { Table, TBody, TD, TH, THead, TR } from "@/components/ui/table";
import { EmptyState, TableSkeleton } from "@/components/ui/misc";
import { MethodSelect, MoneyText, PageHeader, Pagination, SearchInput, StatusBadge, useMethodName } from "@/components/shared";
import { RecordPaymentDialog } from "@/components/dialogs";
import { useApi } from "@/lib/hooks";
import { useI18n } from "@/lib/i18n";
import { useAuth } from "@/lib/auth";
import { P } from "@/lib/constants";
import type { Paginated } from "@/lib/api";
import type { Payment } from "@/lib/types";
import { toQuery } from "@/lib/utils";

export default function PaymentsPage() {
  const { t, dateTime } = useI18n();
  const { can } = useAuth();
  const methodName = useMethodName();
  const [q, setQ] = React.useState("");
  const [method, setMethod] = React.useState("");
  const [kind, setKind] = React.useState("");
  const [from, setFrom] = React.useState("");
  const [to, setTo] = React.useState("");
  const [page, setPage] = React.useState(1);
  const [open, setOpen] = React.useState(false);
  const params = { q, method, kind, from, to, page, pageSize: 20 };
  const { data, isLoading } = useApi<Paginated<Payment> & { totals: { amount: string } }>(["payments", params], `/payments${toQuery(params)}`, { keepPrevious: true });
  const f = <T,>(fn: (v: T) => void) => (v: T) => { fn(v); setPage(1); };

  return (
    <div>
      <PageHeader title={t("payments.title")} subtitle={t("payments.subtitle")} actions={can(P.PAYMENTS_WRITE) && <Button onClick={() => setOpen(true)}><Plus />{t("payments.record")}</Button>} />
      <Card>
        <div className="flex flex-col gap-3 border-b p-4 xl:flex-row xl:items-center">
          <SearchInput value={q} onChange={f(setQ)} placeholder={`${t("payments.transaction")} / ${t("common.reference")} / ${t("common.member")}`} />
          <div className="w-full xl:w-44"><MethodSelect value={method} onChange={f(setMethod)} includeEmpty={`${t("common.method")}: ${t("common.all")}`} /></div>
          <NativeSelect className="xl:w-40" value={kind} onChange={(e) => f(setKind)(e.target.value)}>
            <option value="">{t("common.type")}: {t("common.all")}</option>
            <option value="PAYMENT">{t("payments.kinds.PAYMENT")}</option>
            <option value="REVERSAL">{t("payments.kinds.REVERSAL")}</option>
          </NativeSelect>
          <label className="flex items-center gap-2 text-sm">{t("common.from")}<Input type="date" className="w-40" value={from} onChange={(e) => f(setFrom)(e.target.value)} /></label>
          <label className="flex items-center gap-2 text-sm">{t("common.to")}<Input type="date" className="w-40" value={to} onChange={(e) => f(setTo)(e.target.value)} /></label>
        </div>
        {data && <div className="border-b bg-muted/30 px-4 py-2 text-sm">{t("payments.totalShown")}: <MoneyText value={data.totals.amount} /></div>}
        {isLoading ? <TableSkeleton /> : !data?.data.length ? <EmptyState icon={CreditCard} title={t("payments.emptyTitle")} /> : (
          <Table>
            <THead><TR><TH>{t("payments.transaction")}</TH><TH>{t("common.member")}</TH><TH>{t("payments.paidAt")}</TH><TH>{t("common.method")}</TH><TH>{t("common.amount")}</TH><TH>{t("payments.refundedAmount")}</TH><TH>{t("common.status")}</TH><TH>{t("common.recordedBy")}</TH></TR></THead>
            <TBody>
              {data.data.map((p) => (
                <TR key={p.id}>
                  <TD><Link href={`/payments/${p.id}`} className="num font-medium hover:underline">{p.transactionId}</Link>{p.kind === "REVERSAL" && <Badge variant="destructive" className="ms-2">{t("payments.kinds.REVERSAL")}</Badge>}{p.reference && <div className="text-xs text-muted-foreground">{p.reference}</div>}</TD>
                  <TD>{p.member ? <Link href={`/members/${p.member.id}`} className="hover:underline">{p.member.fullName}</Link> : "—"}</TD>
                  <TD className="num text-xs">{dateTime(p.paidAt)}</TD>
                  <TD>{methodName(p.method)}</TD>
                  <TD><MoneyText value={p.amount} className={Number(p.amount) < 0 ? "text-destructive" : ""} /></TD>
                  <TD>{Number(p.refundedAmount) > 0 ? <MoneyText value={p.refundedAmount} className="text-destructive" /> : "—"}</TD>
                  <TD><StatusBadge kind="payment" status={p.status} /></TD>
                  <TD className="text-xs text-muted-foreground">{p.recordedByName ?? "—"}</TD>
                </TR>
              ))}
            </TBody>
          </Table>
        )}
        <Pagination meta={data?.meta} onPage={setPage} />
      </Card>
      <RecordPaymentDialog open={open} onOpenChange={setOpen} />
    </div>
  );
}
