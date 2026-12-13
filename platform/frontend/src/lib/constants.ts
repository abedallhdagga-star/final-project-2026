export const P = {
  DASHBOARD_READ: "dashboard.read", MEMBERS_READ: "members.read", MEMBERS_WRITE: "members.write", MEMBERS_STATUS: "members.status",
  MEMBERS_NOTES: "members.notes", PLANS_READ: "plans.read", PLANS_WRITE: "plans.write", SUBSCRIPTIONS_READ: "subscriptions.read",
  SUBSCRIPTIONS_WRITE: "subscriptions.write", SUBSCRIPTIONS_FREEZE: "subscriptions.freeze", SUBSCRIPTIONS_CANCEL: "subscriptions.cancel",
  SUBSCRIPTIONS_SUSPEND: "subscriptions.suspend", SUBSCRIPTIONS_RESTORE: "subscriptions.restore", SUBSCRIPTIONS_OVERRIDE: "subscriptions.override",
  INVOICES_READ: "invoices.read", INVOICES_WRITE: "invoices.write", INVOICES_VOID: "invoices.void", PAYMENTS_READ: "payments.read",
  PAYMENTS_WRITE: "payments.write", PAYMENTS_REFUND: "payments.refund", PAYMENTS_REVERSE: "payments.reverse", REPORTS_READ: "reports.read",
  REPORTS_EXPORT: "reports.export", SETTINGS_READ: "settings.read", SETTINGS_WRITE: "settings.write", USERS_READ: "users.read",
  USERS_WRITE: "users.write", AUDIT_READ: "audit.read", NOTIFICATIONS_READ: "notifications.read",
} as const;
