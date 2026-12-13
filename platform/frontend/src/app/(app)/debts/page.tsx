"use client";
import * as React from "react";
import Link from "next/link";
import { CircleCheck, CreditCard } from "lucide-react";
import { Card } from "@/components/ui/card";
import { Button } from "@/components/ui/button";
import { Switch } from "@/components/ui/switch";
import { Table, TBody, TD, TH, THead, TR } from "@/components/ui/table";
import { EmptyState, TableSkeleton } from "@/components/ui/misc";
import { MoneyText, PageHeader, Pagination, SearchInput } from "@/components/shared";
import { RecordPaymentDialog } from "@/components/dialogs";
import { useApi } from "@/lib/hooks";
import { useI18n } from "@/lib/i18n";
import { useAuth } from "@/lib/auth";
import { P } from "@/lib/constants";
import type { Paginated } from "@/lib/api";
import { toQuery } from "@/lib/utils";

interface Debtor {
  memberId: string; fullName: string; memberCode: string; phone: string; outstanding: string; overdue: string;
  aging: { days0to30: string; days31to60: string; days61plus: string }; oldestDueDate: string; openInvoices: number;
}

export default function DebtsPage() {
  const { t, date, num } = useI18n();
  const { can } = useAuth();
  const [q, setQ] = React.useState("");
  const [overdueOnly, setOverdueOnly] = React.useState(false);
  const [page, setPage] = React.useState(1);
  const [collect, setCollect] = React.useState<string | null>(null);
  const params = { q, overdueOnly: overdueOnly || undefined, page, pageSize: 20 };
  const { data, isLoading } = useApi<Paginated<Debtor> & { totals: { members: number; outstanding: string; overdue: string } }>(["debts", params], `/debts${toQuery(params)}`, { keepPrevious: true });

  return (
    <div>
      <PageHeader title={t("debts.title")} subtitle={t("debts.subtitle")} />
      {data && (
        <div className="mb-4 grid gap-4 sm:grid-cols-3">
          <Card className="p-4"><p className="text-xs text-muted-foreground">{t("debts.members")}</p><p className="num text-2xl font-bold">{num(data.totals.members)}</p></Card>
          <Card className="p-4"><p className="text-xs text-muted-foreground">{t("common.outstanding")}</p><MoneyText value={data.totals.outstanding} colored className="text-2xl" /></Card>
          <Card className="p-4"><p className="text-xs text-muted-foreground">{t("common.overdue")}</p><MoneyText value={data.totals.overdue} colored className="text-2xl" /></Card>
        </div>
      )}
      <Card>
        <div className="flex flex-col gap-3 border-b p-4 sm:flex-row sm:items-center">
          <SearchInput value={q} onChange={(v) => { setQ(v); setPage(1); }} placeholder={t("members.searchPlaceholder")} />
          <label className="flex items-center gap-2 text-sm"><Switch checked={overdueOnly} onCheckedChange={(v) => { setOverdueOnly(v); setPage(1); }} />{t("debts.overdueOnly")}</label>
        </div>
        {isLoading ? <TableSkeleton /> : !data?.data.length ? <EmptyState icon={CircleCheck} title={t("debts.emptyTitle")} description={t("debts.emptyDesc")} /> : (
          <Table>
            <THead>
              <TR>
                <TH>{t("common.member")}</TH><TH>{t("common.outstanding")}</TH><TH>{t("common.overdue")}</TH>
                <TH>{t("debts.days0to30")}</TH><TH>{t("debts.days31to60")}</TH><TH>{t("debts.days61plus")}</TH>
                <TH>{t("debts.oldest")}</TH><TH>{t("debts.openInvoices")}</TH><TH />
              </TR>
            </THead>
            <TBody>
              {data.data.map((d) => (
                <TR key={d.memberId}>
                  <TD><Link href={`/members/${d.memberId}`} className="font-medium hover:underline">{d.fullName}</Link><div className="num text-xs text-muted-foreground" dir="ltr">{d.memberCode} · {d.phone}</div></TD>
                  <TD><MoneyText value={d.outstanding} colored /></TD>
                  <TD><MoneyText value={d.overdue} colored /></TD>
                  <TD><MoneyText value={d.aging.days0to30} /></TD>
                  <TD><MoneyText value={d.aging.days31to60} /></TD>
                  <TD><MoneyText value={d.aging.days61plus} /></TD>
                  <TD className="num">{date(d.oldestDueDate)}</TD>
                  <TD className="num">{d.openInvoices}</TD>
                  <TD>{can(P.PAYMENTS_WRITE) && <Button size="sm" variant="outline" onClick={() => setCollect(d.memberId)}><CreditCard />{t("debts.collect")}</Button>}</TD>
                </TR>
              ))}
            </TBody>
          </Table>
        )}
        <Pagination meta={data?.meta} onPage={setPage} />
      </Card>
      <RecordPaymentDialog open={Boolean(collect)} onOpenChange={(v) => !v && setCollect(null)} memberId={collect ?? undefined} />
    </div>
  );
}
