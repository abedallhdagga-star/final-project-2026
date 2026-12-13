/** Every permission key in the system. Roles are seeded from ROLE_PERMISSIONS. */
export const Permissions = {
  DASHBOARD_READ: 'dashboard.read',
  MEMBERS_READ: 'members.read',
  MEMBERS_WRITE: 'members.write',
  MEMBERS_STATUS: 'members.status',
  MEMBERS_NOTES: 'members.notes',
  PLANS_READ: 'plans.read',
  PLANS_WRITE: 'plans.write',
  SUBSCRIPTIONS_READ: 'subscriptions.read',
  SUBSCRIPTIONS_WRITE: 'subscriptions.write',
  SUBSCRIPTIONS_FREEZE: 'subscriptions.freeze',
  SUBSCRIPTIONS_CANCEL: 'subscriptions.cancel',
  SUBSCRIPTIONS_SUSPEND: 'subscriptions.suspend',
  SUBSCRIPTIONS_RESTORE: 'subscriptions.restore',
  SUBSCRIPTIONS_OVERRIDE: 'subscriptions.override',
  INVOICES_READ: 'invoices.read',
  INVOICES_WRITE: 'invoices.write',
  INVOICES_VOID: 'invoices.void',
  PAYMENTS_READ: 'payments.read',
  PAYMENTS_WRITE: 'payments.write',
  PAYMENTS_REFUND: 'payments.refund',
  PAYMENTS_REVERSE: 'payments.reverse',
  REPORTS_READ: 'reports.read',
  REPORTS_EXPORT: 'reports.export',
  SETTINGS_READ: 'settings.read',
  SETTINGS_WRITE: 'settings.write',
  USERS_READ: 'users.read',
  USERS_WRITE: 'users.write',
  AUDIT_READ: 'audit.read',
  NOTIFICATIONS_READ: 'notifications.read',
} as const;

export type PermissionKey = (typeof Permissions)[keyof typeof Permissions];
export const ALL_PERMISSIONS = Object.values(Permissions) as PermissionKey[];

export const RoleKeys = {
  SUPER_ADMIN: 'SUPER_ADMIN',
  MANAGER: 'MANAGER',
  ACCOUNTANT: 'ACCOUNTANT',
  RECEPTIONIST: 'RECEPTIONIST',
} as const;
export type RoleKey = (typeof RoleKeys)[keyof typeof RoleKeys];

const P = Permissions;

export const ROLE_PERMISSIONS: Record<RoleKey, PermissionKey[]> = {
  SUPER_ADMIN: ALL_PERMISSIONS,
  MANAGER: ALL_PERMISSIONS.filter((p) => p !== P.USERS_WRITE && p !== P.SETTINGS_WRITE),
  ACCOUNTANT: [
    P.DASHBOARD_READ, P.MEMBERS_READ, P.PLANS_READ, P.SUBSCRIPTIONS_READ,
    P.INVOICES_READ, P.INVOICES_WRITE, P.INVOICES_VOID,
    P.PAYMENTS_READ, P.PAYMENTS_WRITE, P.PAYMENTS_REFUND, P.PAYMENTS_REVERSE,
    P.REPORTS_READ, P.REPORTS_EXPORT, P.AUDIT_READ, P.SETTINGS_READ, P.NOTIFICATIONS_READ,
  ],
  RECEPTIONIST: [
    P.DASHBOARD_READ, P.MEMBERS_READ, P.MEMBERS_WRITE, P.MEMBERS_NOTES,
    P.PLANS_READ, P.SUBSCRIPTIONS_READ, P.SUBSCRIPTIONS_WRITE, P.SUBSCRIPTIONS_FREEZE,
    P.INVOICES_READ, P.PAYMENTS_READ, P.PAYMENTS_WRITE,
  ],
};

export const ROLE_LABELS: Record<RoleKey, string> = {
  SUPER_ADMIN: 'Super Admin',
  MANAGER: 'Manager',
  ACCOUNTANT: 'Accountant',
  RECEPTIONIST: 'Receptionist',
};
