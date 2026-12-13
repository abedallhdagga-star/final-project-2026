"use client";
import * as React from "react";
import { en, type Dict } from "./en";
import { ar } from "./ar";

export type Locale = "ar" | "en";
const DICTS: Record<Locale, Dict> = { en, ar };

type Vars = Record<string, string | number>;

function lookup(dict: Dict, key: string): string | undefined {
  let cur: unknown = dict;
  for (const part of key.split(".")) {
    if (cur && typeof cur === "object" && part in (cur as Record<string, unknown>)) cur = (cur as Record<string, unknown>)[part];
    else return undefined;
  }
  return typeof cur === "string" ? cur : undefined;
}

interface I18nValue {
  locale: Locale;
  dir: "rtl" | "ltr";
  t: (key: string, vars?: Vars) => string;
  setLocale: (l: Locale) => void;
  money: (v: string | number | null | undefined) => string;
  date: (v: string | Date | null | undefined) => string;
  dateTime: (v: string | Date | null | undefined) => string;
  num: (v: number) => string;
  currency: string;
  setCurrency: (c: string) => void;
}

const Ctx = React.createContext<I18nValue | null>(null);

export function I18nProvider({ children }: { children: React.ReactNode }) {
  const [locale, setLocaleState] = React.useState<Locale>("ar");
  const [currency, setCurrency] = React.useState("ILS");

  React.useEffect(() => {
    const saved = (typeof window !== "undefined" && localStorage.getItem("locale")) as Locale | null;
    // Read after hydration on purpose: the server always renders Arabic, so reading localStorage during render would mismatch.
    // eslint-disable-next-line react-hooks/set-state-in-effect
    if (saved === "en" || saved === "ar") setLocaleState(saved);
  }, []);

  React.useEffect(() => {
    document.documentElement.lang = locale;
    document.documentElement.dir = locale === "ar" ? "rtl" : "ltr";
  }, [locale]);

  const value = React.useMemo<I18nValue>(() => {
    const dict = DICTS[locale];
    const intlLocale = locale === "ar" ? "ar-EG-u-nu-latn" : "en-GB";
    const t = (key: string, vars?: Vars) => {
      const raw = lookup(dict, key) ?? lookup(en, key) ?? key;
      return vars ? raw.replace(/\{(\w+)\}/g, (_, k) => String(vars[k] ?? `{${k}}`)) : raw;
    };
    const moneyFmt = new Intl.NumberFormat(intlLocale, { style: "currency", currency, minimumFractionDigits: 2, maximumFractionDigits: 2 });
    const numFmt = new Intl.NumberFormat(intlLocale);
    const dateFmt = new Intl.DateTimeFormat(intlLocale, { year: "numeric", month: "short", day: "numeric", timeZone: "UTC" });
    const dtFmt = new Intl.DateTimeFormat(intlLocale, { year: "numeric", month: "short", day: "numeric", hour: "2-digit", minute: "2-digit" });
    return {
      locale,
      dir: locale === "ar" ? "rtl" : "ltr",
      t,
      setLocale: (l) => {
        localStorage.setItem("locale", l);
        setLocaleState(l);
      },
      money: (v) => (v === null || v === undefined || v === "" ? "—" : moneyFmt.format(Number(v))),
      // Date-only values ("YYYY-MM-DD" or DATE columns at 00:00Z) are formatted in UTC so they never shift a day.
      date: (v) => (v ? dateFmt.format(typeof v === "string" && v.length === 10 ? new Date(`${v}T00:00:00Z`) : new Date(v)) : "—"),
      dateTime: (v) => (v ? dtFmt.format(new Date(v)) : "—"),
      num: (v) => numFmt.format(v),
      currency,
      setCurrency,
    };
  }, [locale, currency]);

  return <Ctx.Provider value={value}>{children}</Ctx.Provider>;
}

export function useI18n() {
  const v = React.useContext(Ctx);
  if (!v) throw new Error("useI18n must be used inside I18nProvider");
  return v;
}
