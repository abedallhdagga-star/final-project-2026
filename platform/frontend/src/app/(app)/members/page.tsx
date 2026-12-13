"use client";
import * as React from "react";
import Link from "next/link";
import { Plus, Users } from "lucide-react";
import { Card } from "@/components/ui/card";
import { Button } from "@/components/ui/button";
import { NativeSelect } from "@/components/ui/input";
import { Switch } from "@/components/ui/switch";
import { Table, TBody, TD, TH, THead, TR } from "@/components/ui/table";
import { EmptyState, TableSkeleton } from "@/components/ui/misc";
import { MoneyText, PageHeader, Pagination, SearchInput, StatusBadge } from "@/components/shared";
import { MemberFormDialog } from "@/components/dialogs";
import { useApi } from "@/lib/hooks";
import { useI18n } from "@/lib/i18n";
import { useAuth } from "@/lib/auth";
import { P } from "@/lib/constants";
import type { Paginated } from "@/lib/api";
import type { Member } from "@/lib/types";
import { toQuery } from "@/lib/utils";

export default function MembersPage() {
  const { t, date } = useI18n();
  const { can } = useAuth();
  const [q, setQ] = React.useState("");
  const [status, setStatus] = React.useState("");
  const [subscription, setSubscription] = React.useState("");
  const [hasDebt, setHasDebt] = React.useState(false);
  const [page, setPage] = React.useState(1);
  const [open, setOpen] = React.useState(false);
  const params = { q, status, subscription, hasDebt: hasDebt || undefined, page, pageSize: 20 };
  const { data, isLoading } = useApi<Paginated<Member>>(["members", params], `/members${toQuery(params)}`, { keepPrevious: true });
  const reset = <T,>(fn: (v: T) => void) => (v: T) => { fn(v); setPage(1); };

  return (
    <div>
      <PageHeader title={t("members.title")} subtitle={t("members.subtitle")} actions={can(P.MEMBERS_WRITE) && <Button onClick={() => setOpen(true)}><Plus />{t("members.add")}</Button>} />
      <Card>
        <div className="flex flex-col gap-3 border-b p-4 lg:flex-row lg:items-center">
          <SearchInput value={q} onChange={reset(setQ)} placeholder={t("members.searchPlaceholder")} className="lg:w-80" />
          <NativeSelect className="lg:w-40" value={status} onChange={(e) => reset(setStatus)(e.target.value)}>
            <option value="">{t("common.status")}: {t("common.all")}</option>
            <option value="ACTIVE">{t("status.member.ACTIVE")}</option>
            <option value="INACTIVE">{t("status.member.INACTIVE")}</option>
          </NativeSelect>
          <NativeSelect className="lg:w-48" value={subscription} onChange={(e) => reset(setSubscription)(e.target.value)}>
            <option value="">{t("members.current")}: {t("common.all")}</option>
            {["ACTIVE", "FROZEN", "EXPIRED"].map((s) => <option key={s} value={s}>{t(`status.subscription.${s}`)}</option>)}
            <option value="NONE">{t("members.noSubscription")}</option>
          </NativeSelect>
          <label className="flex items-center gap-2 text-sm"><Switch checked={hasDebt} onCheckedChange={reset(setHasDebt)} />{t("members.hasDebt")}</label>
        </div>
        {isLoading ? <TableSkeleton /> : !data?.data.length ? (
          <EmptyState icon={Users} title={q || status || subscription || hasDebt ? t("common.noResults") : t("members.emptyTitle")} description={q ? undefined : t("members.emptyDesc")} />
        ) : (
          <Table>
            <THead><TR><TH>{t("members.memberCode")}</TH><TH>{t("members.fullName")}</TH><TH>{t("members.phone")}</TH><TH>{t("members.current")}</TH><TH>{t("common.outstanding")}</TH><TH>{t("common.status")}</TH><TH>{t("members.registered")}</TH></TR></THead>
            <TBody>
              {data.data.map((m) => (
                <TR key={m.id}>
                  <TD className="num text-xs text-muted-foreground">{m.memberCode}</TD>
                  <TD><Link href={`/members/${m.id}`} className="font-medium hover:underline">{m.fullName}</Link>{m.email && <div className="text-xs text-muted-foreground" dir="ltr">{m.email}</div>}</TD>
                  <TD className="num" dir="ltr">{m.phone}</TD>
                  <TD>{m.currentSubscription ? <div className="flex flex-col gap-1"><span className="text-sm">{m.currentSubscription.plan.name}</span><span className="flex items-center gap-2"><StatusBadge kind="subscription" status={m.currentSubscription.status} /><span className="num text-xs text-muted-foreground">{date(m.currentSubscription.endDate)}</span></span></div> : <span className="text-xs text-muted-foreground">{t("members.noSubscription")}</span>}</TD>
                  <TD><MoneyText value={m.outstandingBalance} colored /></TD>
                  <TD><StatusBadge kind="member" status={m.status} /></TD>
                  <TD className="num text-xs">{date(m.registeredAt)}</TD>
                </TR>
              ))}
            </TBody>
          </Table>
        )}
        <Pagination meta={data?.meta} onPage={setPage} />
      </Card>
      <MemberFormDialog open={open} onOpenChange={setOpen} />
    </div>
  );
}
