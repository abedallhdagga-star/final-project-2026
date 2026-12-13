"use client";
import * as React from "react";
import { useRouter } from "next/navigation";
import { toast } from "sonner";
import { Button } from "@/components/ui/button";
import { Input, NativeSelect, Textarea } from "@/components/ui/input";
import { Field } from "@/components/ui/label";
import { Switch } from "@/components/ui/switch";
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from "@/components/ui/dialog";
import { MemberPicker, MethodSelect, MoneyText, OverrideFields } from "@/components/shared";
import { useApi, useApiMutation, useErrorMessage } from "@/lib/hooks";
import { useI18n } from "@/lib/i18n";
import { useAuth } from "@/lib/auth";
import { P } from "@/lib/constants";
import { ApiError, type Paginated } from "@/lib/api";
import type { Balance, Member, Plan, Subscription } from "@/lib/types";
import { idempotencyKey, todayLocal } from "@/lib/utils";

const MONEY_RE = /^\d{1,10}(\.\d{1,2})?$/;

/** Shows the server's renewal-blocked / insufficient-payment details next to the form. */
export function BlockedNotice({ error, offered = "" }: { error: ApiError | null; offered?: string }) {
  const { t, money } = useI18n();
  if (!error) return null;
  const d = error.details as Record<string, string | { invoiceNumber: string; outstanding: string }[]> | undefined;
  if (error.code === "RENEWAL_BLOCKED_DEBT" && d) {
    const invoices = (d.blockingInvoices as { invoiceNumber: string; outstanding: string }[]) ?? [];
    return (
      <div className="rounded-lg border border-destructive/40 bg-destructive/5 p-3 text-sm">
        <p className="font-semibold text-destructive">{t("subscriptions.blockedTitle")}</p>
        <p className="mt-1">{t("errors.RENEWAL_BLOCKED_DEBT")}</p>
        <ul className="mt-2 space-y-0.5 text-xs">
          {invoices.map((i) => <li key={i.invoiceNumber} className="num">{i.invoiceNumber}</li>)}
        </ul>
        {/* The server computes the shortfall after applying the offered money, so the total to pay is offered + shortfall. */}
        <p className="mt-2 font-medium">{t("subscriptions.required", { amount: money(Number(offered || 0) + Number(d.amountRequired)) })}</p>
      </div>
    );
  }
  if (error.code === "PAYMENT_INSUFFICIENT" && d) {
    return (
      <div className="rounded-lg border border-destructive/40 bg-destructive/5 p-3 text-sm">
        <p className="font-semibold text-destructive">{t("errors.PAYMENT_INSUFFICIENT")}</p>
        <p className="mt-1">{t("subscriptions.shortfall", { amount: money(d.shortfall as string) })}</p>
        <p className="mt-1 font-medium">{t("subscriptions.required", { amount: money(Number(offered || 0) + Number(d.shortfall)) })}</p>
      </div>
    );
  }
  return null;
}

function PaymentFields({ amount, setAmount, method, setMethod, reference, setReference }: { amount: string; setAmount: (v: string) => void; method: string; setMethod: (v: string) => void; reference: string; setReference: (v: string) => void }) {
  const { t } = useI18n();
  return (
    <div className="grid gap-3 sm:grid-cols-3">
      <Field label={t("common.amount")} error={amount && !MONEY_RE.test(amount) ? t("errors.VALIDATION_FAILED") : undefined}>
        <Input inputMode="decimal" className="num" value={amount} onChange={(e) => setAmount(e.target.value.trim())} placeholder="0.00" />
      </Field>
      <Field label={t("common.method")}><MethodSelect value={method} onChange={setMethod} /></Field>
      <Field label={`${t("common.reference")} (${t("common.optional")})`}><Input value={reference} onChange={(e) => setReference(e.target.value)} /></Field>
    </div>
  );
}

export function NewSubscriptionDialog(props: React.ComponentProps<typeof NewSubscriptionDialogBody>) {
  return (
    <Dialog open={props.open} onOpenChange={props.onOpenChange}>
      <DialogContent wide>
        <NewSubscriptionDialogBody {...props} />
      </DialogContent>
    </Dialog>
  );
}

function NewSubscriptionDialogBody({ open, onOpenChange, memberId }: { open: boolean; onOpenChange: (v: boolean) => void; memberId?: string }) {
  const { t, money, date } = useI18n();
  const router = useRouter();
  const [member, setMember] = React.useState(memberId ?? "");
  const [planId, setPlanId] = React.useState("");
  const [startDate, setStartDate] = React.useState(todayLocal());
  const [discount, setDiscount] = React.useState("");
  const [autoRenew, setAutoRenew] = React.useState(false);
  const [amount, setAmount] = React.useState("");
  const [method, setMethod] = React.useState("CASH");
  const [reference, setReference] = React.useState("");
  const [override, setOverride] = React.useState(false);
  const [overrideReason, setOverrideReason] = React.useState("");
  const [activateNow, setActivateNow] = React.useState(false);
  const key = React.useRef(idempotencyKey("sub"));
  const plans = useApi<Paginated<Plan>>(["plans", "active"], "/plans?status=ACTIVE&pageSize=100", { enabled: open });
  const plan = plans.data?.data.find((p) => p.id === planId);
  const prefill = (pid: string, disc: string) => {
    const p = plans.data?.data.find((x) => x.id === pid);
    const net = p ? Number(p.price) - Number(disc || 0) : 0;
    setAmount(net > 0 ? net.toFixed(2) : "");
  };


  const m = useApiMutation<void, { subscription: Subscription; activated: boolean }>(
    () => ({
      path: "/subscriptions", method: "POST", idempotencyKey: key.current,
      body: {
        memberId: member, planId, startDate, discount: discount || undefined, autoRenew,
        payment: amount ? { amount, method, reference: reference || undefined } : undefined,
        activateImmediately: override && activateNow ? true : undefined,
        override: override ? { reason: overrideReason } : undefined,
      },
    }),
    {
      invalidate: [["subscriptions"], ["members"], ["member"], ["dashboard"], ["payments"], ["invoices"]],
      success: (r) => (r.activated ? t("subscriptions.activated", { date: date(r.subscription.endDate) }) : t("subscriptions.pendingPayment")),
      onSuccess: (r) => { onOpenChange(false); router.push(`/subscriptions/${r.subscription.id}`); },
    },
  );
  const valid = member && planId && (!amount || MONEY_RE.test(amount)) && (!discount || MONEY_RE.test(discount)) && (!override || overrideReason.trim().length >= 3);

  return (
    <>
        <DialogHeader><DialogTitle>{t("subscriptions.new")}</DialogTitle></DialogHeader>
        <div className="grid gap-4">
          {!memberId && <Field label={t("common.member")}><MemberPicker value={member} onChange={(id) => setMember(id)} /></Field>}
          <div className="grid gap-3 sm:grid-cols-3">
            <Field label={t("common.plan")} className="sm:col-span-2">
              <NativeSelect value={planId} onChange={(e) => { setPlanId(e.target.value); prefill(e.target.value, discount); }}>
                <option value="">—</option>
                {plans.data?.data.map((p) => <option key={p.id} value={p.id}>{p.name} · {money(p.price)} / {p.durationValue} {t(`plans.units.${p.durationUnit}`)}</option>)}
              </NativeSelect>
            </Field>
            <Field label={t("subscriptions.plannedStart")}><Input type="date" value={startDate} onChange={(e) => setStartDate(e.target.value)} /></Field>
          </div>
          <div className="grid gap-3 sm:grid-cols-3">
            <Field label={`${t("common.discount")} (${t("common.optional")})`}><Input inputMode="decimal" className="num" value={discount} onChange={(e) => { setDiscount(e.target.value.trim()); prefill(planId, e.target.value.trim()); }} placeholder="0.00" /></Field>
            <label className="flex items-center gap-2 pt-6 text-sm"><Switch checked={autoRenew} onCheckedChange={setAutoRenew} />{t("subscriptions.autoRenew")}</label>
            {plan && <div className="pt-6 text-sm">{t("common.total")}: <MoneyText value={Math.max(0, Number(plan.price) - Number(discount || 0))} /></div>}
          </div>
          <div className="rounded-lg border p-3">
            <p className="mb-2 text-sm font-medium">{t("subscriptions.payNow")}</p>
            <PaymentFields {...{ amount, setAmount, method, setMethod, reference, setReference }} />
            <p className="mt-2 text-xs text-muted-foreground">{t("subscriptions.payNowHint")}</p>
          </div>
          <OverrideFields enabled={override} setEnabled={setOverride} reason={overrideReason} setReason={setOverrideReason} />
          {override && <label className="flex items-center gap-2 text-sm"><Switch checked={activateNow} onCheckedChange={setActivateNow} />{t("subscriptions.activateImmediately")}</label>}
        </div>
        <DialogFooter>
          <Button variant="outline" onClick={() => onOpenChange(false)}>{t("common.cancel")}</Button>
          <Button disabled={!valid} loading={m.isPending} onClick={() => m.mutate()}>{t("common.create")}</Button>
        </DialogFooter>
    </>
  );
}

export function RenewDialog(props: React.ComponentProps<typeof RenewDialogBody>) {
  return (
    <Dialog open={props.open} onOpenChange={props.onOpenChange}>
      <DialogContent wide>
        <RenewDialogBody {...props} />
      </DialogContent>
    </Dialog>
  );
}

function RenewDialogBody({ open, onOpenChange, subscription }: { open: boolean; onOpenChange: (v: boolean) => void; subscription: Subscription }) {
  const { t, money, date } = useI18n();
  const [planId, setPlanId] = React.useState("");
  const [discount, setDiscount] = React.useState("");
  const [amount, setAmount] = React.useState("");
  const [method, setMethod] = React.useState("CASH");
  const [reference, setReference] = React.useState("");
  const [override, setOverride] = React.useState(false);
  const [overrideReason, setOverrideReason] = React.useState("");
  const [blocked, setBlocked] = React.useState<ApiError | null>(null);
  const key = React.useRef(idempotencyKey("renew"));
  const errMsg = useErrorMessage();
  const plans = useApi<Paginated<Plan>>(["plans", "active"], "/plans?status=ACTIVE&pageSize=100", { enabled: open });
  const balance = useApi<Balance>(["member", subscription.memberId, "debts"], `/members/${subscription.memberId}/debts`, { enabled: open });
  const plan = plans.data?.data.find((p) => p.id === (planId || subscription.planId));
  const renewalAmount = plan ? Math.max(0, Number(plan.price) - Number(discount || 0)) : 0;
  const debt = Number(balance.data?.renewalBlocked ? balance.data.outstanding : 0);
  const credit = Number(balance.data?.credit ?? 0);


  const m = useApiMutation<void, { status: string; subscription: Subscription }>(
    () => ({
      path: `/subscriptions/${subscription.id}/renew`, method: "POST", idempotencyKey: key.current,
      body: { planId: planId || undefined, discount: discount || undefined, payment: amount ? { amount, method, reference: reference || undefined } : undefined, override: override ? { reason: overrideReason } : undefined },
    }),
    {
      invalidate: [["subscriptions"], ["subscription"], ["members"], ["member"], ["dashboard"], ["payments"], ["invoices"]],
      silentError: true,
      success: (r) => (r.status === "RENEWED" ? t("subscriptions.renewed", { date: date(r.subscription.endDate) }) : t("subscriptions.awaiting")),
      onSuccess: () => onOpenChange(false),
    },
  );
  const submit = () => m.mutate(undefined, {
    onError: (e) => {
      if (e.code === "RENEWAL_BLOCKED_DEBT" || e.code === "PAYMENT_INSUFFICIENT") setBlocked(e);
      else { setBlocked(null); toast.error(errMsg(e)); }
      key.current = idempotencyKey("renew");
    },
  });
  const valid = (!amount || MONEY_RE.test(amount)) && (!discount || MONEY_RE.test(discount)) && (!override || overrideReason.trim().length >= 3);

  return (
    <>
        <DialogHeader>
          <DialogTitle>{t("subscriptions.renewTitle")} · <span className="num">{subscription.subscriptionNo}</span></DialogTitle>
          <DialogDescription>{t("subscriptions.renewHint")}</DialogDescription>
        </DialogHeader>
        <div className="grid gap-4">
          <div className="grid gap-3 sm:grid-cols-2">
            <Field label={t("subscriptions.switchPlan")}>
              <NativeSelect value={planId} onChange={(e) => setPlanId(e.target.value)}>
                <option value="">{t("subscriptions.samePlan")} ({subscription.plan?.name})</option>
                {plans.data?.data.filter((p) => p.id !== subscription.planId).map((p) => <option key={p.id} value={p.id}>{p.name} · {money(p.price)}</option>)}
              </NativeSelect>
            </Field>
            <Field label={`${t("common.discount")} (${t("common.optional")})`}><Input inputMode="decimal" className="num" value={discount} onChange={(e) => setDiscount(e.target.value.trim())} placeholder="0.00" /></Field>
          </div>
          {balance.data && (
            <div className="grid grid-cols-2 gap-2 rounded-lg bg-muted/50 p-3 text-sm sm:grid-cols-4">
              <div><div className="text-xs text-muted-foreground">{t("subscriptions.price")}</div><MoneyText value={renewalAmount} /></div>
              <div><div className="text-xs text-muted-foreground">{t("common.outstanding")}</div><MoneyText value={balance.data.outstanding} colored /></div>
              <div><div className="text-xs text-muted-foreground">{t("common.credit")}</div><MoneyText value={balance.data.credit} /></div>
              <div><div className="text-xs text-muted-foreground">{t("common.total")}</div><MoneyText value={Math.max(0, renewalAmount + debt - credit)} className="text-primary" /></div>
            </div>
          )}
          <div className="rounded-lg border p-3">
            <p className="mb-2 text-sm font-medium">{t("subscriptions.payNow")}</p>
            <PaymentFields {...{ amount, setAmount, method, setMethod, reference, setReference }} />
            <p className="mt-2 text-xs text-muted-foreground">{t("subscriptions.renewWithoutPayment")}</p>
          </div>
          <BlockedNotice error={blocked} offered={amount} />
          <OverrideFields enabled={override} setEnabled={setOverride} reason={overrideReason} setReason={setOverrideReason} />
        </div>
        <DialogFooter>
          <Button variant="outline" onClick={() => onOpenChange(false)}>{t("common.cancel")}</Button>
          <Button disabled={!valid} loading={m.isPending} onClick={submit}>{t("subscriptions.renew")}</Button>
        </DialogFooter>
    </>
  );
}

export function RecordPaymentDialog(props: React.ComponentProps<typeof RecordPaymentDialogBody>) {
  return (
    <Dialog open={props.open} onOpenChange={props.onOpenChange}>
      <DialogContent wide>
        <RecordPaymentDialogBody {...props} />
      </DialogContent>
    </Dialog>
  );
}

function RecordPaymentDialogBody({ open, onOpenChange, memberId, renewSubscriptionId }: { open: boolean; onOpenChange: (v: boolean) => void; memberId?: string; renewSubscriptionId?: string }) {
  const { t } = useI18n();
  const router = useRouter();
  const [member, setMember] = React.useState(memberId ?? "");
  const [amount, setAmount] = React.useState("");
  const [method, setMethod] = React.useState("CASH");
  const [reference, setReference] = React.useState("");
  const [notes, setNotes] = React.useState("");
  const [renewId, setRenewId] = React.useState(renewSubscriptionId ?? "");
  const key = React.useRef(idempotencyKey("pay"));
  const balance = useApi<Balance>(["member", member, "debts"], member ? `/members/${member}/debts` : null, { enabled: open });
  const subs = useApi<Subscription[]>(["member", member, "subscriptions"], member ? `/members/${member}/subscriptions` : null, { enabled: open });
  const renewable = (subs.data ?? []).filter((s) => ["ACTIVE", "EXPIRED", "FROZEN"].includes(s.status));


  const m = useApiMutation<void, { payment: { id: string; transactionId: string }; renewal: { processed: boolean; reason?: string; message?: string } | null }>(
    () => ({ path: "/payments", method: "POST", idempotencyKey: key.current, body: { memberId: member, amount, method, reference: reference || undefined, notes: notes || undefined, renewSubscriptionId: renewId || undefined } }),
    {
      invalidate: [["payments"], ["members"], ["member"], ["subscriptions"], ["subscription"], ["dashboard"], ["invoices"], ["debts"]],
      success: (r) => t("payments.recorded", { id: r.payment.transactionId }),
      onSuccess: (r) => {
        if (r.renewal?.processed) toast.success(t("payments.renewalDone"));
        else if (r.renewal) toast.warning(t("payments.renewalNotDone", { reason: r.renewal.message ?? r.renewal.reason ?? "" }));
        onOpenChange(false);
        router.push(`/payments/${r.payment.id}`);
      },
    },
  );
  const valid = member && MONEY_RE.test(amount) && Number(amount) > 0;

  return (
    <>
        <DialogHeader>
          <DialogTitle>{t("payments.record")}</DialogTitle>
          <DialogDescription>{t("payments.autoAllocation")}</DialogDescription>
        </DialogHeader>
        <div className="grid gap-4">
          {!memberId && <Field label={t("common.member")}><MemberPicker value={member} onChange={(id) => setMember(id)} /></Field>}
          {balance.data && (
            <div className="rounded-lg bg-muted/50 p-3 text-sm">
              <div className="flex flex-wrap gap-x-6 gap-y-1">
                <span>{t("common.outstanding")}: <MoneyText value={balance.data.outstanding} colored /></span>
                <span>{t("common.overdue")}: <MoneyText value={balance.data.overdue} colored /></span>
                <span>{t("common.credit")}: <MoneyText value={balance.data.credit} /></span>
              </div>
              {balance.data.openInvoices.length > 0 && (
                <ul className="mt-2 space-y-0.5 text-xs text-muted-foreground">
                  {balance.data.openInvoices.map((i) => <li key={i.id} className="num">{i.invoiceNumber} · {t(`invoices.types.${i.type}`)} · <MoneyText value={i.outstanding} /></li>)}
                </ul>
              )}
              {Number(balance.data.outstanding) > 0 && <Button variant="link" size="sm" className="h-auto px-0" onClick={() => setAmount(Number(balance.data!.outstanding).toFixed(2))}>{t("common.outstanding")} → {t("common.amount")}</Button>}
            </div>
          )}
          <PaymentFields {...{ amount, setAmount, method, setMethod, reference, setReference }} />
          {renewable.length > 0 && (
            <Field label={t("payments.renewSubscription")}>
              <NativeSelect value={renewId} onChange={(e) => setRenewId(e.target.value)}>
                <option value="">{t("payments.noRenew")}</option>
                {renewable.map((s) => <option key={s.id} value={s.id}>{s.subscriptionNo} · {s.plan?.name} · {t(`status.subscription.${s.status}`)}</option>)}
              </NativeSelect>
            </Field>
          )}
          <Field label={`${t("common.notes")} (${t("common.optional")})`}><Textarea rows={2} value={notes} onChange={(e) => setNotes(e.target.value)} /></Field>
        </div>
        <DialogFooter>
          <Button variant="outline" onClick={() => onOpenChange(false)}>{t("common.cancel")}</Button>
          <Button disabled={!valid} loading={m.isPending} onClick={() => m.mutate()}>{t("payments.record")}</Button>
        </DialogFooter>
    </>
  );
}

export function MemberFormDialog(props: React.ComponentProps<typeof MemberFormDialogBody>) {
  return (
    <Dialog open={props.open} onOpenChange={props.onOpenChange}>
      <DialogContent>
        <MemberFormDialogBody {...props} />
      </DialogContent>
    </Dialog>
  );
}

function MemberFormDialogBody({ onOpenChange, member }: { open: boolean; onOpenChange: (v: boolean) => void; member?: Member }) {
  const { t } = useI18n();
  const router = useRouter();
  const [form, setForm] = React.useState({ fullName: member?.fullName ?? "", phone: member?.phone ?? "", email: member?.email ?? "", address: member?.address ?? "", note: "" });
  const [dup, setDup] = React.useState<string | null>(null);
  const set = (k: keyof typeof form) => (e: React.ChangeEvent<HTMLInputElement | HTMLTextAreaElement>) => setForm((f) => ({ ...f, [k]: e.target.value }));
  const errMsg = useErrorMessage();
  const m = useApiMutation<void, Member>(
    () => member
      ? { path: `/members/${member.id}`, method: "PATCH", body: { fullName: form.fullName, phone: form.phone, email: form.email || null, address: form.address || null } }
      : { path: "/members", method: "POST", body: { fullName: form.fullName, phone: form.phone, email: form.email || undefined, address: form.address || undefined, note: form.note || undefined } },
    {
      invalidate: [["members"], ["member"]], silentError: true, success: t("common.saved"),
      onSuccess: (r) => { onOpenChange(false); if (!member) router.push(`/members/${r.id}`); },
    },
  );
  const submit = () => m.mutate(undefined, {
    onError: (e) => {
      const ex = e.details as { fullName?: string; memberCode?: string } | undefined;
      if (e.code === "DUPLICATE_MEMBER") setDup(ex?.memberCode ? t("members.duplicate", { name: ex.fullName ?? "", code: ex.memberCode }) : t("errors.DUPLICATE_MEMBER"));
      else toast.error(errMsg(e));
    },
  });
  const valid = form.fullName.trim().length >= 2 && form.phone.trim().length >= 6;
  return (
    <>
        <DialogHeader><DialogTitle>{member ? t("members.edit") : t("members.add")}</DialogTitle></DialogHeader>
        <div className="grid gap-3">
          <Field label={t("members.fullName")}><Input value={form.fullName} onChange={set("fullName")} autoFocus /></Field>
          <div className="grid gap-3 sm:grid-cols-2">
            <Field label={t("members.phone")}><Input dir="ltr" value={form.phone} onChange={set("phone")} /></Field>
            <Field label={`${t("members.email")} (${t("common.optional")})`}><Input dir="ltr" type="email" value={form.email} onChange={set("email")} /></Field>
          </div>
          <Field label={`${t("members.address")} (${t("common.optional")})`}><Input value={form.address} onChange={set("address")} /></Field>
          {!member && <Field label={`${t("members.firstNote")} (${t("common.optional")})`}><Textarea rows={2} value={form.note} onChange={set("note")} /></Field>}
          {dup && <p className="rounded-md bg-destructive/10 p-2 text-sm text-destructive">{dup}</p>}
        </div>
        <DialogFooter>
          <Button variant="outline" onClick={() => onOpenChange(false)}>{t("common.cancel")}</Button>
          <Button disabled={!valid} loading={m.isPending} onClick={submit}>{t("common.save")}</Button>
        </DialogFooter>
    </>
  );
}

export function useCan() {
  const { can } = useAuth();
  return can;
}
export { P };
