"use client";
import * as React from "react";
import { Download } from "lucide-react";
import { Card } from "@/components/ui/card";
import { Button } from "@/components/ui/button";
import { Input, NativeSelect } from "@/components/ui/input";
import { Field } from "@/components/ui/label";
import { Table, TBody, TD, TH, THead, TR } from "@/components/ui/table";
import { EmptyState, TableSkeleton } from "@/components/ui/misc";
import { PageHeader } from "@/components/shared";
import { useApi, useErrorMessage } from "@/lib/hooks";
import { useI18n } from "@/lib/i18n";
import { useAuth } from "@/lib/auth";
import { P } from "@/lib/constants";
import { download } from "@/lib/api";
import { addDaysStr, todayLocal, toQuery } from "@/lib/utils";
import { toast } from "sonner";

const REPORTS = ["revenue", "payment-methods", "subscriptions", "renewals", "debts", "frozen", "member-growth", "plan-popularity"] as const;
const RANGED = new Set(["revenue", "payment-methods", "subscriptions", "renewals", "member-growth", "plan-popularity"]);
const GROUPED = new Set(["revenue", "subscriptions", "renewals", "member-growth"]);
const MONEY_KEYS = new Set(["payments", "reversals", "refunds", "net", "collected", "refunded", "amount", "outstanding", "overdue", "revenue"]);
const DATE_KEYS = new Set(["period", "startDate", "endDate", "oldestDueDate"]);

type Row = Record<string, string | number | null>;

export default function ReportsPage() {
  const { t, money, date, num, locale } = useI18n();
  const { can } = useAuth();
  const errMsg = useErrorMessage();
  const [name, setName] = React.useState<(typeof REPORTS)[number]>("revenue");
  const [from, setFrom] = React.useState(addDaysStr(todayLocal(), -29));
  const [to, setTo] = React.useState(todayLocal());
  const [groupBy, setGroupBy] = React.useState("day");
  const [busy, setBusy] = React.useState<string | null>(null);
  const params = RANGED.has(name) ? { from, to, groupBy: GROUPED.has(name) ? groupBy : undefined } : {};
  const { data, isLoading, error } = useApi<{ rows: Row[]; totals?: Row; current?: Record<string, number> }>(["report", name, params], `/reports/${name}${toQuery(params)}`, { keepPrevious: true });

  const rows = data?.rows ?? [];
  const columns = rows.length ? Object.keys(rows[0]).filter((k) => !(k === "nameEn" && locale === "ar") && !(k === "nameAr" && locale === "en")) : [];
  const fmt = (k: string, v: string | number | null) => {
    if (v === null || v === undefined || v === "") return "—";
    if (MONEY_KEYS.has(k)) return money(v);
    if (DATE_KEYS.has(k) && typeof v === "string") return groupBy === "month" && k === "period" ? v.slice(0, 7) : groupBy === "year" && k === "period" ? v.slice(0, 4) : date(v);
    if (k === "status") return t(`status.freeze.${v}`);
    if (typeof v === "number") return num(v);
    return String(v);
  };
  const exportAs = async (format: "csv" | "xlsx") => {
    setBusy(format);
    try { await download(`/reports/${name}/export${toQuery({ ...params, format })}`, `${name}.${format}`); }
    catch (e) { toast.error(errMsg(e)); }
    finally { setBusy(null); }
  };

  return (
    <div>
      <PageHeader
        title={t("reports.title")}
        subtitle={t("reports.subtitle")}
        actions={can(P.REPORTS_EXPORT) && (
          <>
            <Button variant="outline" loading={busy === "csv"} onClick={() => exportAs("csv")}><Download />{t("common.exportCsv")}</Button>
            <Button variant="outline" loading={busy === "xlsx"} onClick={() => exportAs("xlsx")}><Download />{t("common.exportXlsx")}</Button>
          </>
        )}
      />
      <Card className="mb-4 p-4">
        <div className="grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
          <Field label={t("common.type")}>
            <NativeSelect value={name} onChange={(e) => setName(e.target.value as (typeof REPORTS)[number])}>
              {REPORTS.map((r) => <option key={r} value={r}>{t(`reports.types.${r}`)}</option>)}
            </NativeSelect>
          </Field>
          {RANGED.has(name) && (
            <>
              <Field label={t("common.from")}><Input type="date" value={from} max={to} onChange={(e) => setFrom(e.target.value)} /></Field>
              <Field label={t("common.to")}><Input type="date" value={to} min={from} onChange={(e) => setTo(e.target.value)} /></Field>
            </>
          )}
          {GROUPED.has(name) && (
            <Field label={t("common.groupBy")}>
              <NativeSelect value={groupBy} onChange={(e) => setGroupBy(e.target.value)}>
                {["day", "month", "year"].map((g) => <option key={g} value={g}>{t(`common.${g}`)}</option>)}
              </NativeSelect>
            </Field>
          )}
        </div>
      </Card>
      {data?.current && (
        <div className="mb-4 flex flex-wrap gap-2">
          {Object.entries(data.current).map(([s, n]) => <span key={s} className="rounded-full border bg-card px-3 py-1 text-xs">{t(`status.subscription.${s}`)}: <b className="num">{num(n)}</b></span>)}
        </div>
      )}
      <Card>
        {error ? <EmptyState title={errMsg(error)} /> : isLoading ? <TableSkeleton /> : !rows.length ? <EmptyState title={t("common.noResults")} /> : (
          <Table>
            <THead><TR>{columns.map((c) => <TH key={c}>{t(`reports.columns.${c}`)}</TH>)}</TR></THead>
            <TBody>
              {rows.map((r, i) => (
                <TR key={i}>{columns.map((c) => <TD key={c} className={typeof r[c] === "number" || MONEY_KEYS.has(c) || DATE_KEYS.has(c) ? "num whitespace-nowrap" : ""}>{fmt(c, r[c])}</TD>)}</TR>
              ))}
              {data?.totals && (
                <TR className="bg-muted/50 font-semibold">
                  {columns.map((c, i) => <TD key={c} className="num whitespace-nowrap">{i === 0 ? t("common.total") : c in data.totals! ? fmt(c, data.totals![c]) : ""}</TD>)}
                </TR>
              )}
            </TBody>
          </Table>
        )}
      </Card>
    </div>
  );
}
