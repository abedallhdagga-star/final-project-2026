"use client";
import * as React from "react";
import Link from "next/link";
import { FileText, Plus, Trash2 } from "lucide-react";
import { Card } from "@/components/ui/card";
import { Button } from "@/components/ui/button";
import { Input, NativeSelect, Textarea } from "@/components/ui/input";
import { Field } from "@/components/ui/label";
import { Switch } from "@/components/ui/switch";
import { Dialog, DialogContent, DialogFooter, DialogHeader, DialogTitle } from "@/components/ui/dialog";
import { Table, TBody, TD, TH, THead, TR } from "@/components/ui/table";
import { EmptyState, TableSkeleton } from "@/components/ui/misc";
import { MemberPicker, MoneyText, PageHeader, Pagination, SearchInput, StatusBadge } from "@/components/shared";
import { useApi, useApiMutation } from "@/lib/hooks";
import { useI18n } from "@/lib/i18n";
import { useAuth } from "@/lib/auth";
import { P } from "@/lib/constants";
import type { Paginated } from "@/lib/api";
import type { Invoice } from "@/lib/types";
import { idempotencyKey, toQuery } from "@/lib/utils";

export default function InvoicesPage() {
  const { t, date } = useI18n();
  const { can } = useAuth();
  const [q, setQ] = React.useState("");
  const [status, setStatus] = React.useState("");
  const [type, setType] = React.useState("");
  const [overdue, setOverdue] = React.useState(false);
  const [page, setPage] = React.useState(1);
  const [open, setOpen] = React.useState(false);
  const params = { q, status, type, overdue: overdue || undefined, page, pageSize: 20 };
  const { data, isLoading } = useApi<Paginated<Invoice>>(["invoices", params], `/invoices${toQuery(params)}`, { keepPrevious: true });
  const f = <T,>(fn: (v: T) => void) => (v: T) => { fn(v); setPage(1); };
  return (
    <div>
      <PageHeader title={t("invoices.title")} subtitle={t("invoices.subtitle")} actions={can(P.INVOICES_WRITE) && <Button onClick={() => setOpen(true)}><Plus />{t("invoices.new")}</Button>} />
      <Card>
        <div className="flex flex-col gap-3 border-b p-4 lg:flex-row lg:items-center">
          <SearchInput value={q} onChange={f(setQ)} placeholder={`${t("invoices.number")} / ${t("common.member")}`} />
          <NativeSelect className="lg:w-44" value={status} onChange={(e) => f(setStatus)(e.target.value)}>
            <option value="">{t("common.status")}: {t("common.all")}</option>
            {["ISSUED", "PARTIALLY_PAID", "PAID", "VOID"].map((s) => <option key={s} value={s}>{t(`invoices.statuses.${s}`)}</option>)}
          </NativeSelect>
          <NativeSelect className="lg:w-44" value={type} onChange={(e) => f(setType)(e.target.value)}>
            <option value="">{t("common.type")}: {t("common.all")}</option>
            {["SUBSCRIPTION", "RENEWAL", "MANUAL"].map((s) => <option key={s} value={s}>{t(`invoices.types.${s}`)}</option>)}
          </NativeSelect>
          <label className="flex items-center gap-2 text-sm"><Switch checked={overdue} onCheckedChange={f(setOverdue)} />{t("invoices.overdueOnly")}</label>
        </div>
        {isLoading ? <TableSkeleton /> : !data?.data.length ? <EmptyState icon={FileText} title={t("invoices.emptyTitle")} /> : (
          <Table>
            <THead><TR><TH>{t("invoices.number")}</TH><TH>{t("common.member")}</TH><TH>{t("common.type")}</TH><TH>{t("invoices.issueDate")}</TH><TH>{t("invoices.dueDate")}</TH><TH>{t("common.total")}</TH><TH>{t("common.outstanding")}</TH><TH>{t("common.status")}</TH></TR></THead>
            <TBody>
              {data.data.map((i) => (
                <TR key={i.id}>
                  <TD><Link href={`/invoices/${i.id}`} className="num font-medium hover:underline">{i.invoiceNumber}</Link></TD>
                  <TD>{i.member ? <Link href={`/members/${i.member.id}`} className="hover:underline">{i.member.fullName}</Link> : "—"}</TD>
                  <TD>{t(`invoices.types.${i.type}`)}{i.subscription && <div className="num text-xs text-muted-foreground">{i.subscription.subscriptionNo}</div>}</TD>
                  <TD className="num">{date(i.issueDate)}</TD>
                  <TD className="num">{date(i.dueDate)}</TD>
                  <TD><MoneyText value={i.total} /></TD>
                  <TD>{i.status === "VOID" ? "—" : <MoneyText value={Number(i.total) - Number(i.amountPaid)} colored />}</TD>
                  <TD><StatusBadge kind="invoice" status={i.status} /></TD>
                </TR>
              ))}
            </TBody>
          </Table>
        )}
        <Pagination meta={data?.meta} onPage={setPage} />
      </Card>
      <NewChargeDialog open={open} onOpenChange={setOpen} />
    </div>
  );
}

function NewChargeDialog(props: React.ComponentProps<typeof NewChargeDialogBody>) {
  return (
    <Dialog open={props.open} onOpenChange={props.onOpenChange}>
      <DialogContent wide>
        <NewChargeDialogBody {...props} />
      </DialogContent>
    </Dialog>
  );
}

function NewChargeDialogBody({ onOpenChange }: { open: boolean; onOpenChange: (v: boolean) => void }) {
  const { t } = useI18n();
  const [memberId, setMemberId] = React.useState("");
  const [items, setItems] = React.useState([{ description: "", unitPrice: "", quantity: "1" }]);
  const [notes, setNotes] = React.useState("");
  const [dueDate, setDueDate] = React.useState("");
  const key = React.useRef(idempotencyKey("inv"));
  const upd = (i: number, k: "description" | "unitPrice" | "quantity", v: string) => setItems((xs) => xs.map((x, j) => (j === i ? { ...x, [k]: v } : x)));
  const m = useApiMutation(() => ({
    path: "/invoices", method: "POST", idempotencyKey: key.current,
    body: { memberId, items: items.map((i) => ({ description: i.description.trim(), unitPrice: i.unitPrice, quantity: Number(i.quantity) })), notes: notes || undefined, dueDate: dueDate || undefined },
  }), { invalidate: [["invoices"], ["member"], ["members"], ["debts"], ["dashboard"]], success: t("common.saved"), onSuccess: () => onOpenChange(false) });
  const valid = memberId && items.every((i) => i.description.trim().length >= 2 && /^\d{1,10}(\.\d{1,2})?$/.test(i.unitPrice) && Number(i.quantity) >= 1);
  const total = items.reduce((s, i) => s + Number(i.unitPrice || 0) * Number(i.quantity || 0), 0);
  return (
    <>
        <DialogHeader><DialogTitle>{t("invoices.new")}</DialogTitle></DialogHeader>
        <div className="grid gap-4">
          <Field label={t("common.member")}><MemberPicker value={memberId} onChange={(id) => setMemberId(id)} /></Field>
          <div className="grid gap-2">
            <p className="text-sm font-medium">{t("invoices.items")}</p>
            {items.map((it, i) => (
              <div key={i} className="grid grid-cols-[1fr_6rem_4rem_auto] gap-2">
                <Input placeholder={t("common.description")} value={it.description} onChange={(e) => upd(i, "description", e.target.value)} />
                <Input placeholder={t("common.unitPrice")} inputMode="decimal" className="num" value={it.unitPrice} onChange={(e) => upd(i, "unitPrice", e.target.value.trim())} />
                <Input type="number" min={1} aria-label={t("common.quantity")} value={it.quantity} onChange={(e) => upd(i, "quantity", e.target.value)} />
                <Button variant="ghost" size="icon" disabled={items.length === 1} onClick={() => setItems((xs) => xs.filter((_, j) => j !== i))}><Trash2 /></Button>
              </div>
            ))}
            <div className="flex items-center justify-between">
              <Button variant="outline" size="sm" onClick={() => setItems((xs) => [...xs, { description: "", unitPrice: "", quantity: "1" }])}><Plus />{t("invoices.addItem")}</Button>
              <span className="text-sm">{t("common.total")}: <MoneyText value={total} /></span>
            </div>
          </div>
          <div className="grid gap-3 sm:grid-cols-2">
            <Field label={`${t("invoices.dueDate")} (${t("common.optional")})`}><Input type="date" value={dueDate} onChange={(e) => setDueDate(e.target.value)} /></Field>
            <Field label={`${t("common.notes")} (${t("common.optional")})`}><Textarea rows={1} value={notes} onChange={(e) => setNotes(e.target.value)} /></Field>
          </div>
        </div>
        <DialogFooter>
          <Button variant="outline" onClick={() => onOpenChange(false)}>{t("common.cancel")}</Button>
          <Button disabled={!valid} loading={m.isPending} onClick={() => m.mutate(undefined)}>{t("common.create")}</Button>
        </DialogFooter>
    </>
  );
}
