"use client";
import * as React from "react";
import Link from "next/link";
import { useParams } from "next/navigation";
import { CreditCard, Pencil, Plus, Power } from "lucide-react";
import { Card, CardContent, CardHeader, CardTitle } from "@/components/ui/card";
import { Button } from "@/components/ui/button";
import { Badge } from "@/components/ui/badge";
import { Textarea } from "@/components/ui/input";
import { Tabs, TabsContent, TabsList, TabsTrigger } from "@/components/ui/tabs";
import { Table, TBody, TD, TH, THead, TR } from "@/components/ui/table";
import { DescriptionList, EmptyState, Skeleton } from "@/components/ui/misc";
import { MoneyText, PageHeader, Pagination, ReasonDialog, StatusBadge, useMethodName } from "@/components/shared";
import { MemberFormDialog, NewSubscriptionDialog, RecordPaymentDialog } from "@/components/dialogs";
import { useApi, useApiMutation } from "@/lib/hooks";
import { useI18n } from "@/lib/i18n";
import { useAuth } from "@/lib/auth";
import { P } from "@/lib/constants";
import type { Paginated } from "@/lib/api";
import type { Invoice, MemberProfile, Payment, Subscription } from "@/lib/types";

export default function MemberProfilePage() {
  const { id } = useParams<{ id: string }>();
  const { t, date, dateTime } = useI18n();
  const { can } = useAuth();
  const methodName = useMethodName();
  const { data: m, isLoading } = useApi<MemberProfile>(["member", id], `/members/${id}`);
  const [dialog, setDialog] = React.useState<null | "edit" | "sub" | "pay" | "status">(null);
  const [tab, setTab] = React.useState("overview");
  const [payPage, setPayPage] = React.useState(1);
  const subs = useApi<Subscription[]>(["member", id, "subscriptions"], `/members/${id}/subscriptions`, { enabled: tab === "subscriptions" });
  const pays = useApi<Paginated<Payment>>(["member", id, "payments", payPage], `/members/${id}/payments?page=${payPage}&pageSize=15`, { enabled: tab === "payments", keepPrevious: true });
  const invs = useApi<Invoice[]>(["member", id, "invoices"], `/members/${id}/invoices`, { enabled: tab === "invoices" });
  const notes = useApi<{ id: string; body: string; createdAt: string; authorName: string | null }[]>(["member", id, "notes"], `/members/${id}/notes`, { enabled: tab === "notes" && can(P.MEMBERS_NOTES) });
  const [note, setNote] = React.useState("");
  const addNote = useApiMutation(() => ({ path: `/members/${id}/notes`, method: "POST", body: { body: note.trim() } }), { invalidate: [["member", id]], onSuccess: () => setNote("") });
  const setStatus = useApiMutation<string>((reason) => ({ path: `/members/${id}/status`, method: "POST", body: { status: m?.status === "ACTIVE" ? "INACTIVE" : "ACTIVE", reason } }), {
    invalidate: [["member", id], ["members"]], success: t("common.saved"), onSuccess: () => setDialog(null),
  });

  if (isLoading || !m) return <div className="space-y-4"><Skeleton className="h-10 w-64" /><Skeleton className="h-40" /></div>;
  const b = m.balance;
  const cur = m.currentSubscription;

  return (
    <div>
      <PageHeader
        title={m.fullName}
        subtitle={`${m.memberCode} · ${t("members.registered")} ${date(m.registeredAt)}`}
        actions={
          <>
            {can(P.SUBSCRIPTIONS_WRITE) && m.status === "ACTIVE" && <Button onClick={() => setDialog("sub")}><Plus />{t("members.newSubscription")}</Button>}
            {can(P.PAYMENTS_WRITE) && <Button variant="outline" onClick={() => setDialog("pay")}><CreditCard />{t("members.recordPayment")}</Button>}
            {can(P.MEMBERS_WRITE) && <Button variant="outline" onClick={() => setDialog("edit")}><Pencil />{t("common.edit")}</Button>}
            {can(P.MEMBERS_STATUS) && <Button variant="ghost" onClick={() => setDialog("status")}><Power />{m.status === "ACTIVE" ? t("members.deactivate") : t("members.activate")}</Button>}
          </>
        }
      />

      <div className="mb-6 grid gap-4 md:grid-cols-4">
        <Card className="p-4"><p className="text-xs text-muted-foreground">{t("common.outstanding")}</p><MoneyText value={b.outstanding} colored className="text-xl" />{Number(b.overdue) > 0 && <p className="text-xs text-destructive">{t("common.overdue")}: <MoneyText value={b.overdue} /></p>}</Card>
        <Card className="p-4"><p className="text-xs text-muted-foreground">{t("common.credit")}</p><MoneyText value={b.credit} className="text-xl" /></Card>
        <Card className="p-4"><p className="text-xs text-muted-foreground">{t("members.totalPaid")}</p><MoneyText value={m.totalPaid} className="text-xl" /></Card>
        <Card className="p-4">
          <p className="text-xs text-muted-foreground">{t("members.current")}</p>
          {b.renewalBlocked ? <Badge variant="destructive" className="mt-2">{t("members.renewalBlocked")}</Badge> : <Badge variant="success" className="mt-2">{t("members.renewalAllowed")}</Badge>}
        </Card>
      </div>

      <Tabs value={tab} onValueChange={setTab}>
        <TabsList>
          {(["overview", "subscriptions", "payments", "invoices", ...(can(P.MEMBERS_NOTES) ? ["notes"] : [])] as const).map((k) => <TabsTrigger key={k} value={k}>{t(`members.tabs.${k}`)}</TabsTrigger>)}
        </TabsList>

        <TabsContent value="overview" className="grid gap-4 lg:grid-cols-2">
          <Card>
            <CardHeader><CardTitle>{t("members.profile")}</CardTitle></CardHeader>
            <CardContent>
              <DescriptionList items={[
                { label: t("members.memberCode"), value: <span className="num">{m.memberCode}</span> },
                { label: t("common.status"), value: <StatusBadge kind="member" status={m.status} /> },
                { label: t("members.phone"), value: <span className="num" dir="ltr">{m.phone}</span> },
                { label: t("members.email"), value: m.email ? <span dir="ltr">{m.email}</span> : "—" },
                { label: t("members.address"), value: m.address || "—" },
                { label: t("members.registered"), value: date(m.registeredAt) },
              ]} />
            </CardContent>
          </Card>
          <Card>
            <CardHeader><CardTitle>{t("members.current")}</CardTitle></CardHeader>
            <CardContent>
              {cur ? (
                <div className="space-y-3">
                  <div className="flex items-center justify-between">
                    <Link href={`/subscriptions/${cur.id}`} className="font-semibold hover:underline">{cur.plan.name} · <span className="num">{cur.subscriptionNo}</span></Link>
                    <StatusBadge kind="subscription" status={cur.status} />
                  </div>
                  <DescriptionList items={[
                    { label: t("subscriptions.start"), value: date(cur.startDate) },
                    { label: t("subscriptions.end"), value: date(cur.endDate) },
                    { label: t("subscriptions.daysRemainingLabel"), value: cur.daysRemaining ?? "—" },
                  ]} />
                </div>
              ) : <p className="text-sm text-muted-foreground">{t("members.noSubscription")}</p>}
              {b.openInvoices.length > 0 && (
                <div className="mt-4 border-t pt-3">
                  <p className="mb-2 text-sm font-medium">{t("payments.openInvoices")}</p>
                  <ul className="space-y-1 text-sm">
                    {b.openInvoices.map((i) => (
                      <li key={i.id} className="flex justify-between gap-2">
                        <Link href={`/invoices/${i.id}`} className="num hover:underline">{i.invoiceNumber} <span className="text-xs text-muted-foreground">({t(`invoices.types.${i.type}`)} · {t("invoices.dueDate")} {date(i.dueDate)})</span></Link>
                        <MoneyText value={i.outstanding} colored />
                      </li>
                    ))}
                  </ul>
                </div>
              )}
            </CardContent>
          </Card>
        </TabsContent>

        <TabsContent value="subscriptions">
          <Card>
            {!subs.data?.length ? <EmptyState title={t("subscriptions.emptyTitle")} /> : (
              <Table>
                <THead><TR><TH>{t("subscriptions.number")}</TH><TH>{t("common.plan")}</TH><TH>{t("subscriptions.start")}</TH><TH>{t("subscriptions.end")}</TH><TH>{t("common.status")}</TH><TH>{t("subscriptions.renewals")}</TH></TR></THead>
                <TBody>
                  {subs.data.map((s) => (
                    <TR key={s.id}>
                      <TD><Link className="num font-medium hover:underline" href={`/subscriptions/${s.id}`}>{s.subscriptionNo}</Link></TD>
                      <TD>{s.plan?.name}</TD>
                      <TD className="num">{date(s.startDate)}</TD>
                      <TD className="num">{date(s.endDate)}</TD>
                      <TD><StatusBadge kind="subscription" status={s.status} /></TD>
                      <TD className="num">{(s as Subscription & { renewals?: unknown[] }).renewals?.length ?? 0}</TD>
                    </TR>
                  ))}
                </TBody>
              </Table>
            )}
          </Card>
        </TabsContent>

        <TabsContent value="payments">
          <Card>
            {!pays.data?.data.length ? <EmptyState title={t("payments.emptyTitle")} /> : (
              <Table>
                <THead><TR><TH>{t("payments.transaction")}</TH><TH>{t("payments.paidAt")}</TH><TH>{t("common.method")}</TH><TH>{t("common.amount")}</TH><TH>{t("common.status")}</TH></TR></THead>
                <TBody>
                  {pays.data.data.map((p) => (
                    <TR key={p.id}>
                      <TD><Link className="num font-medium hover:underline" href={`/payments/${p.id}`}>{p.transactionId}</Link>{p.kind === "REVERSAL" && <Badge variant="destructive" className="ms-2">{t("payments.kinds.REVERSAL")}</Badge>}</TD>
                      <TD className="num text-xs">{dateTime(p.paidAt)}</TD>
                      <TD>{methodName(p.method)}</TD>
                      <TD><MoneyText value={p.amount} /></TD>
                      <TD><StatusBadge kind="payment" status={p.status} /></TD>
                    </TR>
                  ))}
                </TBody>
              </Table>
            )}
            <Pagination meta={pays.data?.meta} onPage={setPayPage} />
          </Card>
        </TabsContent>

        <TabsContent value="invoices">
          <Card>
            {!invs.data?.length ? <EmptyState title={t("invoices.emptyTitle")} /> : (
              <Table>
                <THead><TR><TH>{t("invoices.number")}</TH><TH>{t("common.type")}</TH><TH>{t("invoices.issueDate")}</TH><TH>{t("invoices.dueDate")}</TH><TH>{t("common.total")}</TH><TH>{t("common.paid")}</TH><TH>{t("common.status")}</TH></TR></THead>
                <TBody>
                  {invs.data.map((i) => (
                    <TR key={i.id}>
                      <TD><Link className="num font-medium hover:underline" href={`/invoices/${i.id}`}>{i.invoiceNumber}</Link></TD>
                      <TD>{t(`invoices.types.${i.type}`)}</TD>
                      <TD className="num">{date(i.issueDate)}</TD>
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

        <TabsContent value="notes">
          <Card className="p-4">
            <div className="flex flex-col gap-2">
              <Textarea rows={3} value={note} onChange={(e) => setNote(e.target.value)} placeholder={t("members.notePlaceholder")} />
              <div><Button size="sm" disabled={!note.trim()} loading={addNote.isPending} onClick={() => addNote.mutate(undefined)}>{t("members.addNote")}</Button></div>
            </div>
            <ul className="mt-4 divide-y">
              {notes.data?.map((n) => (
                <li key={n.id} className="py-3">
                  <p className="whitespace-pre-wrap text-sm">{n.body}</p>
                  <p className="mt-1 text-xs text-muted-foreground">{n.authorName ?? "—"} · {dateTime(n.createdAt)}</p>
                </li>
              ))}
            </ul>
          </Card>
        </TabsContent>
      </Tabs>

      <MemberFormDialog open={dialog === "edit"} onOpenChange={(v) => setDialog(v ? "edit" : null)} member={m} />
      <NewSubscriptionDialog open={dialog === "sub"} onOpenChange={(v) => setDialog(v ? "sub" : null)} memberId={m.id} />
      <RecordPaymentDialog open={dialog === "pay"} onOpenChange={(v) => setDialog(v ? "pay" : null)} memberId={m.id} />
      <ReasonDialog
        open={dialog === "status"} onOpenChange={(v) => setDialog(v ? "status" : null)}
        title={m.status === "ACTIVE" ? t("members.deactivate") : t("members.activate")} description={t("members.statusReason")}
        destructive={m.status === "ACTIVE"} loading={setStatus.isPending} onConfirm={(r) => setStatus.mutate(r)}
      />
    </div>
  );
}
