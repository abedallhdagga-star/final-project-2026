"use client";
import * as React from "react";
import Link from "next/link";
import { Plus, Repeat } from "lucide-react";
import { Card } from "@/components/ui/card";
import { Button } from "@/components/ui/button";
import { Input, NativeSelect } from "@/components/ui/input";
import { Table, TBody, TD, TH, THead, TR } from "@/components/ui/table";
import { EmptyState, TableSkeleton } from "@/components/ui/misc";
import { MoneyText, PageHeader, Pagination, SearchInput, StatusBadge } from "@/components/shared";
import { NewSubscriptionDialog } from "@/components/dialogs";
import { useApi } from "@/lib/hooks";
import { useI18n } from "@/lib/i18n";
import { useAuth } from "@/lib/auth";
import { P } from "@/lib/constants";
import type { Paginated } from "@/lib/api";
import type { Plan, Subscription } from "@/lib/types";
import { toQuery } from "@/lib/utils";

const STATUSES = ["PENDING", "ACTIVE", "FROZEN", "EXPIRED", "CANCELLED", "SUSPENDED"];

export default function SubscriptionsPage() {
  const { t, date } = useI18n();
  const { can } = useAuth();
  const [q, setQ] = React.useState("");
  const [status, setStatus] = React.useState("");
  const [planId, setPlanId] = React.useState("");
  const [endingBefore, setEndingBefore] = React.useState("");
  const [page, setPage] = React.useState(1);
  const [open, setOpen] = React.useState(false);
  const plans = useApi<Paginated<Plan>>(["plans", "all"], "/plans?pageSize=100");
  const params = { q, status, planId, endingBefore, page, pageSize: 20, sortBy: endingBefore ? "endDate" : undefined, sortOrder: endingBefore ? "asc" : undefined };
  const { data, isLoading } = useApi<Paginated<Subscription>>(["subscriptions", params], `/subscriptions${toQuery(params)}`, { keepPrevious: true });

  return (
    <div>
      <PageHeader title={t("subscriptions.title")} subtitle={t("subscriptions.subtitle")} actions={can(P.SUBSCRIPTIONS_WRITE) && <Button onClick={() => setOpen(true)}><Plus />{t("subscriptions.new")}</Button>} />
      <Card>
        <div className="flex flex-col gap-3 border-b p-4 lg:flex-row lg:items-center">
          <SearchInput value={q} onChange={(v) => { setQ(v); setPage(1); }} placeholder={t("members.searchPlaceholder")} />
          <NativeSelect className="lg:w-44" value={status} onChange={(e) => { setStatus(e.target.value); setPage(1); }}>
            <option value="">{t("common.status")}: {t("common.all")}</option>
            {STATUSES.map((s) => <option key={s} value={s}>{t(`status.subscription.${s}`)}</option>)}
          </NativeSelect>
          <NativeSelect className="lg:w-48" value={planId} onChange={(e) => { setPlanId(e.target.value); setPage(1); }}>
            <option value="">{t("common.plan")}: {t("common.all")}</option>
            {plans.data?.data.map((p) => <option key={p.id} value={p.id}>{p.name}</option>)}
          </NativeSelect>
          <label className="flex items-center gap-2 text-sm whitespace-nowrap">{t("subscriptions.end")} ≤ <Input type="date" className="w-40" value={endingBefore} onChange={(e) => { setEndingBefore(e.target.value); setPage(1); }} /></label>
        </div>
        {isLoading ? <TableSkeleton /> : !data?.data.length ? <EmptyState icon={Repeat} title={t("subscriptions.emptyTitle")} /> : (
          <Table>
            <THead><TR><TH>{t("subscriptions.number")}</TH><TH>{t("common.member")}</TH><TH>{t("common.plan")}</TH><TH>{t("subscriptions.start")}</TH><TH>{t("subscriptions.end")}</TH><TH>{t("subscriptions.outstanding")}</TH><TH>{t("common.status")}</TH></TR></THead>
            <TBody>
              {data.data.map((s) => (
                <TR key={s.id}>
                  <TD><Link href={`/subscriptions/${s.id}`} className="num font-medium hover:underline">{s.subscriptionNo}</Link></TD>
                  <TD>{s.member ? <Link href={`/members/${s.member.id}`} className="hover:underline">{s.member.fullName}</Link> : "—"}<div className="num text-xs text-muted-foreground">{s.member?.memberCode}</div></TD>
                  <TD>{s.plan?.name}</TD>
                  <TD className="num">{date(s.startDate ?? s.plannedStartDate)}</TD>
                  <TD className="num">{date(s.endDate)}</TD>
                  <TD><MoneyText value={s.outstandingBalance} colored /></TD>
                  <TD><div className="flex items-center gap-1"><StatusBadge kind="subscription" status={s.status} />{s.autoRenew && <Repeat className="size-3.5 text-info" aria-label={t("subscriptions.autoRenew")} />}</div></TD>
                </TR>
              ))}
            </TBody>
          </Table>
        )}
        <Pagination meta={data?.meta} onPage={setPage} />
      </Card>
      <NewSubscriptionDialog open={open} onOpenChange={setOpen} />
    </div>
  );
}
