"use client";
import * as React from "react";
import { KeyRound, Pencil, Plus } from "lucide-react";
import { Card, CardContent, CardHeader, CardTitle } from "@/components/ui/card";
import { Button } from "@/components/ui/button";
import { Input, NativeSelect } from "@/components/ui/input";
import { Field } from "@/components/ui/label";
import { Switch } from "@/components/ui/switch";
import { Badge } from "@/components/ui/badge";
import { Dialog, DialogContent, DialogFooter, DialogHeader, DialogTitle } from "@/components/ui/dialog";
import { Table, TBody, TD, TH, THead, TR } from "@/components/ui/table";
import { TableSkeleton } from "@/components/ui/misc";
import { PageHeader } from "@/components/shared";
import { useApi, useApiMutation } from "@/lib/hooks";
import { useI18n } from "@/lib/i18n";
import { useAuth } from "@/lib/auth";
import { P } from "@/lib/constants";

interface User { id: string; email: string; fullName: string; isActive: boolean; locale: string; lastLoginAt: string | null; createdAt: string; role: { key: string; name: string } }
interface Role { key: string; name: string; description: string | null; permissions: string[] }
const ROLES = ["SUPER_ADMIN", "MANAGER", "ACCOUNTANT", "RECEPTIONIST"];
const strong = (p: string) => p.length >= 10 && /[A-Za-z]/.test(p) && /\d/.test(p);

export default function UsersPage() {
  const { t, dateTime } = useI18n();
  const { can, user: me } = useAuth();
  const users = useApi<User[]>(["users"], "/users");
  const roles = useApi<Role[]>(["roles"], "/roles");
  const [editing, setEditing] = React.useState<User | null | undefined>(undefined);
  const [resetting, setResetting] = React.useState<User | null>(null);
  const writable = can(P.USERS_WRITE);
  return (
    <div>
      <PageHeader title={t("users.title")} subtitle={t("users.subtitle")} actions={writable && <Button onClick={() => setEditing(null)}><Plus />{t("users.add")}</Button>} />
      <Card>
        {users.isLoading ? <TableSkeleton /> : (
          <Table>
            <THead><TR><TH>{t("members.fullName")}</TH><TH>{t("members.email")}</TH><TH>{t("users.role")}</TH><TH>{t("common.status")}</TH><TH>{t("users.lastLogin")}</TH><TH /></TR></THead>
            <TBody>
              {users.data?.map((u) => (
                <TR key={u.id}>
                  <TD className="font-medium">{u.fullName}{u.id === me?.id && <Badge variant="info" className="ms-2">{t("common.profile")}</Badge>}</TD>
                  <TD dir="ltr" className="text-start">{u.email}</TD>
                  <TD>{t(`users.roles.${u.role.key}`)}</TD>
                  <TD>{u.isActive ? <Badge variant="success">{t("users.active")}</Badge> : <Badge variant="secondary">{t("users.disabled")}</Badge>}</TD>
                  <TD className="num text-xs">{u.lastLoginAt ? dateTime(u.lastLoginAt) : "—"}</TD>
                  <TD className="text-end">
                    {writable && (
                      <div className="flex justify-end gap-1">
                        <Button size="sm" variant="ghost" onClick={() => setEditing(u)}><Pencil />{t("common.edit")}</Button>
                        <Button size="sm" variant="ghost" onClick={() => setResetting(u)}><KeyRound />{t("users.resetPassword")}</Button>
                      </div>
                    )}
                  </TD>
                </TR>
              ))}
            </TBody>
          </Table>
        )}
      </Card>
      <Card className="mt-6">
        <CardHeader><CardTitle>{t("users.permissions")}</CardTitle></CardHeader>
        <CardContent className="grid gap-4 md:grid-cols-2">
          {roles.data?.map((r) => (
            <div key={r.key} className="rounded-lg border p-3">
              <p className="font-semibold">{t(`users.roles.${r.key}`)}</p>
              <div className="mt-2 flex flex-wrap gap-1">{r.permissions.map((p) => <code key={p} className="rounded bg-muted px-1.5 py-0.5 text-[11px]" dir="ltr">{p}</code>)}</div>
            </div>
          ))}
        </CardContent>
      </Card>
      <UserDialog user={editing} onClose={() => setEditing(undefined)} />
      <ResetDialog user={resetting} onClose={() => setResetting(null)} />
    </div>
  );
}

function UserDialog(props: React.ComponentProps<typeof UserDialogBody>) {
  return (
    <Dialog open={props.user !== undefined} onOpenChange={(v) => !v && props.onClose()}>
      <DialogContent>
        <UserDialogBody {...props} />
      </DialogContent>
    </Dialog>
  );
}

function UserDialogBody({ user, onClose }: { user: User | null | undefined; onClose: () => void }) {
  const { t } = useI18n();
  const [f, setF] = React.useState(() => (user ? { email: user.email, fullName: user.fullName, role: user.role.key, password: "", isActive: user.isActive, locale: user.locale } : { email: "", fullName: "", role: "RECEPTIONIST", password: "", isActive: true, locale: "ar" }));
  const m = useApiMutation(() => user
    ? { path: `/users/${user.id}`, method: "PATCH", body: { fullName: f.fullName, role: f.role, isActive: f.isActive, locale: f.locale } }
    : { path: "/users", method: "POST", body: { email: f.email, fullName: f.fullName, role: f.role, password: f.password, locale: f.locale } },
  { invalidate: [["users"]], success: t("common.saved"), onSuccess: onClose });
  const valid = f.fullName.trim().length >= 2 && (user || (/.+@.+\..+/.test(f.email) && strong(f.password)));
  return (
    <>
        <DialogHeader><DialogTitle>{user ? t("common.edit") : t("users.add")}</DialogTitle></DialogHeader>
        <div className="grid gap-3">
          <Field label={t("members.email")}><Input dir="ltr" type="email" disabled={Boolean(user)} value={f.email} onChange={(e) => setF({ ...f, email: e.target.value })} /></Field>
          <Field label={t("members.fullName")}><Input value={f.fullName} onChange={(e) => setF({ ...f, fullName: e.target.value })} /></Field>
          <div className="grid gap-3 sm:grid-cols-2">
            <Field label={t("users.role")}><NativeSelect value={f.role} onChange={(e) => setF({ ...f, role: e.target.value })}>{ROLES.map((r) => <option key={r} value={r}>{t(`users.roles.${r}`)}</option>)}</NativeSelect></Field>
            <Field label={t("common.language")}><NativeSelect value={f.locale} onChange={(e) => setF({ ...f, locale: e.target.value })}><option value="ar">العربية</option><option value="en">English</option></NativeSelect></Field>
          </div>
          {!user && <Field label={t("auth.password")} hint={t("users.passwordHint")}><Input type="password" autoComplete="new-password" value={f.password} onChange={(e) => setF({ ...f, password: e.target.value })} /></Field>}
          {user && <label className="flex items-center gap-2 text-sm"><Switch checked={f.isActive} onCheckedChange={(v) => setF({ ...f, isActive: v })} />{t("users.active")}</label>}
        </div>
        <DialogFooter>
          <Button variant="outline" onClick={onClose}>{t("common.cancel")}</Button>
          <Button disabled={!valid} loading={m.isPending} onClick={() => m.mutate(undefined)}>{t("common.save")}</Button>
        </DialogFooter>
    </>
  );
}

function ResetDialog(props: React.ComponentProps<typeof ResetDialogBody>) {
  return (
    <Dialog open={Boolean(props.user)} onOpenChange={(v) => !v && props.onClose()}>
      <DialogContent>
        <ResetDialogBody {...props} />
      </DialogContent>
    </Dialog>
  );
}

function ResetDialogBody({ user, onClose }: { user: User | null; onClose: () => void }) {
  const { t } = useI18n();
  const [password, setPassword] = React.useState("");
  const m = useApiMutation(() => ({ path: `/users/${user!.id}/reset-password`, method: "POST", body: { password } }), { success: t("common.saved"), onSuccess: onClose });
  return (
    <>
        <DialogHeader><DialogTitle>{t("users.resetPassword")} · {user?.fullName}</DialogTitle></DialogHeader>
        <Field label={t("users.newPassword")} hint={t("users.passwordHint")}><Input type="password" autoComplete="new-password" value={password} onChange={(e) => setPassword(e.target.value)} /></Field>
        <DialogFooter>
          <Button variant="outline" onClick={onClose}>{t("common.cancel")}</Button>
          <Button disabled={!strong(password)} loading={m.isPending} onClick={() => m.mutate(undefined)}>{t("common.save")}</Button>
        </DialogFooter>
    </>
  );
}
