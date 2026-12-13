"use client";
import * as React from "react";
import { Archive, Check, Package, Pencil, Plus, Power } from "lucide-react";
import { Card } from "@/components/ui/card";
import { Button } from "@/components/ui/button";
import { Input, NativeSelect, Textarea } from "@/components/ui/input";
import { Field } from "@/components/ui/label";
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from "@/components/ui/dialog";
import { EmptyState, Skeleton } from "@/components/ui/misc";
import { MoneyText, PageHeader, StatusBadge } from "@/components/shared";
import { useApi, useApiMutation } from "@/lib/hooks";
import { useI18n } from "@/lib/i18n";
import { useAuth } from "@/lib/auth";
import { P } from "@/lib/constants";
import type { Paginated } from "@/lib/api";
import type { Plan } from "@/lib/types";

export default function PlansPage() {
  const { t } = useI18n();
  const { can } = useAuth();
  const [status, setStatus] = React.useState("");
  const [editing, setEditing] = React.useState<Plan | null | undefined>(undefined);
  const [archiving, setArchiving] = React.useState<Plan | null>(null);
  const { data, isLoading } = useApi<Paginated<Plan>>(["plans", "list", status], `/plans?pageSize=100${status ? `&status=${status}` : ""}`);
  const setPlanStatus = useApiMutation<{ id: string; status: string }>(({ id, status }) => ({ path: `/plans/${id}/status`, method: "POST", body: { status } }), {
    invalidate: [["plans"]], success: t("common.saved"), onSuccess: () => setArchiving(null),
  });
  const writable = can(P.PLANS_WRITE);

  return (
    <div>
      <PageHeader
        title={t("plans.title")}
        subtitle={t("plans.subtitle")}
        actions={
          <>
            <NativeSelect className="w-40" value={status} onChange={(e) => setStatus(e.target.value)}>
              <option value="">{t("common.all")}</option>
              {["ACTIVE", "INACTIVE", "ARCHIVED"].map((s) => <option key={s} value={s}>{t(`status.plan.${s}`)}</option>)}
            </NativeSelect>
            {writable && <Button onClick={() => setEditing(null)}><Plus />{t("plans.add")}</Button>}
          </>
        }
      />
      {isLoading ? (
        <div className="grid gap-4 md:grid-cols-2 xl:grid-cols-3">{Array.from({ length: 3 }).map((_, i) => <Skeleton key={i} className="h-56" />)}</div>
      ) : !data?.data.length ? (
        <Card><EmptyState icon={Package} title={t("plans.emptyTitle")} /></Card>
      ) : (
        <div className="grid gap-4 md:grid-cols-2 xl:grid-cols-3">
          {data.data.map((p) => (
            <Card key={p.id} className="flex flex-col p-5">
              <div className="flex items-start justify-between gap-2">
                <div>
                  <h3 className="font-semibold">{p.name}</h3>
                  <p className="text-xs text-muted-foreground">{p.durationValue} {t(`plans.units.${p.durationUnit}`)}</p>
                </div>
                <StatusBadge kind="plan" status={p.status} />
              </div>
              <p className="mt-3 text-2xl font-bold"><MoneyText value={p.price} /></p>
              {p.description && <p className="mt-2 text-sm text-muted-foreground">{p.description}</p>}
              <ul className="mt-3 flex-1 space-y-1 text-sm">
                {p.features.map((f) => <li key={f} className="flex items-start gap-2"><Check className="mt-0.5 size-4 shrink-0 text-success" />{f}</li>)}
              </ul>
              <div className="mt-3 flex flex-wrap gap-x-4 gap-y-1 border-t pt-3 text-xs text-muted-foreground">
                <span>{t("plans.visitLimit")}: {p.visitLimit ?? t("plans.unlimited")}</span>
                <span>{t("plans.hourLimit")}: {p.hourLimit ?? t("plans.unlimited")}</span>
                <span>{t("plans.freezeSummary", { days: p.maxFreezeDays, count: p.maxFreezeCount })}</span>
                {p.gracePeriodDays > 0 && <span>{t("plans.grace", { n: p.gracePeriodDays })}</span>}
                {p.activeSubscriptions !== undefined && <span>{t("plans.activeSubs", { n: p.activeSubscriptions })}</span>}
              </div>
              {writable && p.status !== "ARCHIVED" && (
                <div className="mt-3 flex flex-wrap gap-2">
                  <Button size="sm" variant="outline" onClick={() => setEditing(p)}><Pencil />{t("common.edit")}</Button>
                  <Button size="sm" variant="ghost" loading={setPlanStatus.isPending && setPlanStatus.variables?.id === p.id} onClick={() => setPlanStatus.mutate({ id: p.id, status: p.status === "ACTIVE" ? "INACTIVE" : "ACTIVE" })}>
                    <Power />{p.status === "ACTIVE" ? t("plans.deactivate") : t("plans.activate")}
                  </Button>
                  <Button size="sm" variant="ghost" className="text-destructive" onClick={() => setArchiving(p)}><Archive />{t("plans.archive")}</Button>
                </div>
              )}
            </Card>
          ))}
        </div>
      )}
      <PlanDialog plan={editing} onClose={() => setEditing(undefined)} />
      <Dialog open={Boolean(archiving)} onOpenChange={(v) => !v && setArchiving(null)}>
        <DialogContent>
          <DialogHeader><DialogTitle>{t("plans.archive")} · {archiving?.name}</DialogTitle><DialogDescription>{t("plans.archiveConfirm")}</DialogDescription></DialogHeader>
          <DialogFooter>
            <Button variant="outline" onClick={() => setArchiving(null)}>{t("common.cancel")}</Button>
            <Button variant="destructive" loading={setPlanStatus.isPending} onClick={() => archiving && setPlanStatus.mutate({ id: archiving.id, status: "ARCHIVED" })}>{t("plans.archive")}</Button>
          </DialogFooter>
        </DialogContent>
      </Dialog>
    </div>
  );
}

const EMPTY = { name: "", description: "", price: "", durationUnit: "MONTH", durationValue: "1", features: "", visitLimit: "", hourLimit: "", maxFreezeDays: "0", maxFreezeCount: "0", gracePeriodDays: "0" };

function PlanDialog(props: React.ComponentProps<typeof PlanDialogBody>) {
  return (
    <Dialog open={props.plan !== undefined} onOpenChange={(v) => !v && props.onClose()}>
      <DialogContent wide>
        <PlanDialogBody {...props} />
      </DialogContent>
    </Dialog>
  );
}

function PlanDialogBody({ plan, onClose }: { plan: Plan | null | undefined; onClose: () => void }) {
  const { t } = useI18n();
  const [f, setF] = React.useState(() => (plan ? { name: plan.name, description: plan.description ?? "", price: plan.price, durationUnit: plan.durationUnit, durationValue: String(plan.durationValue), features: plan.features.join("\n"), visitLimit: plan.visitLimit?.toString() ?? "", hourLimit: plan.hourLimit?.toString() ?? "", maxFreezeDays: String(plan.maxFreezeDays), maxFreezeCount: String(plan.maxFreezeCount), gracePeriodDays: String(plan.gracePeriodDays) } : EMPTY));
  const set = (k: keyof typeof EMPTY) => (e: React.ChangeEvent<HTMLInputElement | HTMLTextAreaElement | HTMLSelectElement>) => setF((x) => ({ ...x, [k]: e.target.value }));
  const intOrNull = (v: string) => (v.trim() === "" ? null : Number(v));
  const body = {
    name: f.name.trim(), description: f.description.trim() || undefined, price: f.price, durationUnit: f.durationUnit, durationValue: Number(f.durationValue),
    features: f.features.split("\n").map((x) => x.trim()).filter(Boolean),
    visitLimit: plan ? intOrNull(f.visitLimit) : intOrNull(f.visitLimit) ?? undefined, hourLimit: plan ? intOrNull(f.hourLimit) : intOrNull(f.hourLimit) ?? undefined,
    maxFreezeDays: Number(f.maxFreezeDays), maxFreezeCount: Number(f.maxFreezeCount), gracePeriodDays: Number(f.gracePeriodDays),
  };
  const m = useApiMutation(() => (plan ? { path: `/plans/${plan.id}`, method: "PATCH", body } : { path: "/plans", method: "POST", body }), { invalidate: [["plans"]], success: t("common.saved"), onSuccess: onClose });
  const valid = f.name.trim().length >= 2 && /^\d{1,10}(\.\d{1,2})?$/.test(f.price) && Number(f.durationValue) >= 1;
  return (
    <>
        <DialogHeader><DialogTitle>{plan ? t("plans.edit") : t("plans.add")}</DialogTitle></DialogHeader>
        <div className="grid gap-3 sm:grid-cols-2">
          <Field label={t("plans.name")}><Input value={f.name} onChange={set("name")} /></Field>
          <Field label={t("plans.price")}><Input inputMode="decimal" className="num" value={f.price} onChange={set("price")} placeholder="0.00" /></Field>
          <Field label={t("plans.durationValue")}><Input type="number" min={1} value={f.durationValue} onChange={set("durationValue")} /></Field>
          <Field label={t("plans.durationUnit")}>
            <NativeSelect value={f.durationUnit} onChange={set("durationUnit")}>{["DAY", "WEEK", "MONTH", "YEAR"].map((u) => <option key={u} value={u}>{t(`plans.units.${u}`)}</option>)}</NativeSelect>
          </Field>
          <Field label={`${t("plans.visitLimit")} (${t("common.optional")})`}><Input type="number" min={1} value={f.visitLimit} onChange={set("visitLimit")} placeholder={t("plans.unlimited")} /></Field>
          <Field label={`${t("plans.hourLimit")} (${t("common.optional")})`}><Input type="number" min={1} value={f.hourLimit} onChange={set("hourLimit")} placeholder={t("plans.unlimited")} /></Field>
          <Field label={t("plans.maxFreezeDays")}><Input type="number" min={0} value={f.maxFreezeDays} onChange={set("maxFreezeDays")} /></Field>
          <Field label={t("plans.maxFreezeCount")}><Input type="number" min={0} value={f.maxFreezeCount} onChange={set("maxFreezeCount")} /></Field>
          <Field label={t("plans.gracePeriodDays")}><Input type="number" min={0} value={f.gracePeriodDays} onChange={set("gracePeriodDays")} /></Field>
          <Field label={`${t("common.description")} (${t("common.optional")})`}><Input value={f.description} onChange={set("description")} /></Field>
          <Field label={t("plans.features")} hint={t("plans.featuresHint")} className="sm:col-span-2"><Textarea rows={4} value={f.features} onChange={set("features")} /></Field>
        </div>
        <DialogFooter>
          <Button variant="outline" onClick={onClose}>{t("common.cancel")}</Button>
          <Button disabled={!valid} loading={m.isPending} onClick={() => m.mutate(undefined)}>{t("common.save")}</Button>
        </DialogFooter>
    </>
  );
}
