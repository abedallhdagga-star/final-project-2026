"use client";
import * as React from "react";
import { Card } from "@/components/ui/card";
import { Input, NativeSelect } from "@/components/ui/input";
import { Badge } from "@/components/ui/badge";
import { Dialog, DialogContent, DialogHeader, DialogTitle } from "@/components/ui/dialog";
import { Table, TBody, TD, TH, THead, TR } from "@/components/ui/table";
import { EmptyState, TableSkeleton } from "@/components/ui/misc";
import { PageHeader, Pagination } from "@/components/shared";
import { useApi } from "@/lib/hooks";
import { useI18n } from "@/lib/i18n";
import type { Paginated } from "@/lib/api";
import { toQuery } from "@/lib/utils";

interface Entry { id: string; action: string; entityType: string; entityId: string | null; before: unknown; after: unknown; reason: string | null; ip: string | null; createdAt: string; actorName: string | null }
const ENTITIES = ["Member", "Subscription", "Invoice", "Payment", "SubscriptionPlan", "User", "Setting", "PaymentMethod"];

export default function AuditPage() {
  const { t, dateTime } = useI18n();
  const [action, setAction] = React.useState("");
  const [entityType, setEntityType] = React.useState("");
  const [page, setPage] = React.useState(1);
  const [open, setOpen] = React.useState<Entry | null>(null);
  const params = { action, entityType, page, pageSize: 30 };
  const { data, isLoading } = useApi<Paginated<Entry>>(["audit", params], `/audit-logs${toQuery(params)}`, { keepPrevious: true });
  return (
    <div>
      <PageHeader title={t("audit.title")} subtitle={t("audit.subtitle")} />
      <Card>
        <div className="flex flex-col gap-3 border-b p-4 sm:flex-row">
          <Input dir="ltr" className="sm:w-60" placeholder="payment. / subscription.renew" value={action} onChange={(e) => { setAction(e.target.value); setPage(1); }} />
          <NativeSelect className="sm:w-52" value={entityType} onChange={(e) => { setEntityType(e.target.value); setPage(1); }}>
            <option value="">{t("audit.entity")}: {t("common.all")}</option>
            {ENTITIES.map((e) => <option key={e} value={e}>{e}</option>)}
          </NativeSelect>
        </div>
        {isLoading ? <TableSkeleton /> : !data?.data.length ? <EmptyState title={t("common.noResults")} /> : (
          <Table>
            <THead><TR><TH>{t("common.date")}</TH><TH>{t("audit.actor")}</TH><TH>{t("audit.action")}</TH><TH>{t("audit.entity")}</TH><TH>{t("common.reason")}</TH><TH>{t("audit.ip")}</TH></TR></THead>
            <TBody>
              {data.data.map((e) => (
                <TR key={e.id} className="cursor-pointer" onClick={() => setOpen(e)}>
                  <TD className="num whitespace-nowrap text-xs">{dateTime(e.createdAt)}</TD>
                  <TD>{e.actorName ?? "—"}</TD>
                  <TD><code dir="ltr" className="text-xs">{e.action}</code>{e.action.includes("override") && <Badge variant="warning" className="ms-2">{t("common.override")}</Badge>}</TD>
                  <TD className="text-xs">{e.entityType}<div className="num text-muted-foreground">{e.entityId?.slice(0, 8)}</div></TD>
                  <TD className="max-w-xs truncate">{e.reason ?? "—"}</TD>
                  <TD className="num text-xs">{e.ip ?? "—"}</TD>
                </TR>
              ))}
            </TBody>
          </Table>
        )}
        <Pagination meta={data?.meta} onPage={setPage} />
      </Card>
      <Dialog open={Boolean(open)} onOpenChange={(v) => !v && setOpen(null)}>
        <DialogContent wide>
          <DialogHeader><DialogTitle dir="ltr" className="text-start">{open?.action}</DialogTitle></DialogHeader>
          {open?.reason && <p className="text-sm">{t("common.reason")}: {open.reason}</p>}
          <div className="grid gap-3 md:grid-cols-2" dir="ltr">
            <pre className="max-h-80 overflow-auto rounded-md bg-muted p-3 text-xs">{JSON.stringify(open?.before ?? null, null, 2)}</pre>
            <pre className="max-h-80 overflow-auto rounded-md bg-muted p-3 text-xs">{JSON.stringify(open?.after ?? null, null, 2)}</pre>
          </div>
        </DialogContent>
      </Dialog>
    </div>
  );
}
