-- Sequences backing human-readable numbers.
CREATE SEQUENCE IF NOT EXISTS "member_code_seq";
CREATE SEQUENCE IF NOT EXISTS "subscription_no_seq";
CREATE SEQUENCE IF NOT EXISTS "invoice_no_seq";
CREATE SEQUENCE IF NOT EXISTS "payment_no_seq";
CREATE SEQUENCE IF NOT EXISTS "refund_no_seq";

-- CreateSchema
CREATE SCHEMA IF NOT EXISTS "public";

-- CreateEnum
CREATE TYPE "MemberStatus" AS ENUM ('ACTIVE', 'INACTIVE');

-- CreateEnum
CREATE TYPE "DurationUnit" AS ENUM ('DAY', 'WEEK', 'MONTH', 'YEAR');

-- CreateEnum
CREATE TYPE "PlanStatus" AS ENUM ('ACTIVE', 'INACTIVE', 'ARCHIVED');

-- CreateEnum
CREATE TYPE "SubscriptionStatus" AS ENUM ('PENDING', 'ACTIVE', 'FROZEN', 'EXPIRED', 'CANCELLED', 'SUSPENDED');

-- CreateEnum
CREATE TYPE "FreezeStatus" AS ENUM ('SCHEDULED', 'ACTIVE', 'COMPLETED', 'CANCELLED');

-- CreateEnum
CREATE TYPE "RenewalType" AS ENUM ('INITIAL', 'MANUAL', 'AUTOMATIC');

-- CreateEnum
CREATE TYPE "InvoiceType" AS ENUM ('SUBSCRIPTION', 'RENEWAL', 'MANUAL');

-- CreateEnum
CREATE TYPE "InvoiceStatus" AS ENUM ('ISSUED', 'PARTIALLY_PAID', 'PAID', 'VOID');

-- CreateEnum
CREATE TYPE "PaymentKind" AS ENUM ('PAYMENT', 'REVERSAL');

-- CreateEnum
CREATE TYPE "PaymentStatus" AS ENUM ('COMPLETED', 'REVERSED');

-- CreateEnum
CREATE TYPE "AllocationSource" AS ENUM ('PAYMENT', 'REFUND', 'REVERSAL', 'VOID');

-- CreateEnum
CREATE TYPE "NotificationChannel" AS ENUM ('EMAIL', 'SMS', 'WHATSAPP');

-- CreateEnum
CREATE TYPE "NotificationStatus" AS ENUM ('PENDING', 'SENT', 'FAILED', 'SKIPPED');

-- CreateTable
CREATE TABLE "roles" (
    "id" UUID NOT NULL,
    "key" VARCHAR(40) NOT NULL,
    "name" VARCHAR(80) NOT NULL,
    "description" TEXT,
    "created_at" TIMESTAMP(3) NOT NULL DEFAULT CURRENT_TIMESTAMP,
    "updated_at" TIMESTAMP(3) NOT NULL,

    CONSTRAINT "roles_pkey" PRIMARY KEY ("id")
);

-- CreateTable
CREATE TABLE "permissions" (
    "id" UUID NOT NULL,
    "key" VARCHAR(80) NOT NULL,
    "description" TEXT,

    CONSTRAINT "permissions_pkey" PRIMARY KEY ("id")
);

-- CreateTable
CREATE TABLE "role_permissions" (
    "role_id" UUID NOT NULL,
    "permission_id" UUID NOT NULL,

    CONSTRAINT "role_permissions_pkey" PRIMARY KEY ("role_id","permission_id")
);

-- CreateTable
CREATE TABLE "users" (
    "id" UUID NOT NULL,
    "email" VARCHAR(254) NOT NULL,
    "full_name" VARCHAR(120) NOT NULL,
    "password_hash" TEXT NOT NULL,
    "role_id" UUID NOT NULL,
    "is_active" BOOLEAN NOT NULL DEFAULT true,
    "locale" VARCHAR(5) NOT NULL DEFAULT 'ar',
    "last_login_at" TIMESTAMP(3),
    "created_at" TIMESTAMP(3) NOT NULL DEFAULT CURRENT_TIMESTAMP,
    "updated_at" TIMESTAMP(3) NOT NULL,

    CONSTRAINT "users_pkey" PRIMARY KEY ("id")
);

-- CreateTable
CREATE TABLE "refresh_tokens" (
    "id" UUID NOT NULL,
    "user_id" UUID NOT NULL,
    "token_hash" VARCHAR(128) NOT NULL,
    "family_id" UUID NOT NULL,
    "expires_at" TIMESTAMP(3) NOT NULL,
    "revoked_at" TIMESTAMP(3),
    "replaced_by" UUID,
    "user_agent" VARCHAR(255),
    "ip" VARCHAR(64),
    "created_at" TIMESTAMP(3) NOT NULL DEFAULT CURRENT_TIMESTAMP,

    CONSTRAINT "refresh_tokens_pkey" PRIMARY KEY ("id")
);

-- CreateTable
CREATE TABLE "members" (
    "id" UUID NOT NULL,
    "member_code" VARCHAR(20) NOT NULL DEFAULT ('M-' || lpad(nextval('member_code_seq')::text, 6, '0')),
    "full_name" VARCHAR(120) NOT NULL,
    "phone" VARCHAR(20) NOT NULL,
    "email" VARCHAR(254),
    "address" VARCHAR(255),
    "status" "MemberStatus" NOT NULL DEFAULT 'ACTIVE',
    "registered_at" TIMESTAMP(3) NOT NULL DEFAULT CURRENT_TIMESTAMP,
    "created_by" UUID,
    "created_at" TIMESTAMP(3) NOT NULL DEFAULT CURRENT_TIMESTAMP,
    "updated_at" TIMESTAMP(3) NOT NULL,
    "deleted_at" TIMESTAMP(3),

    CONSTRAINT "members_pkey" PRIMARY KEY ("id")
);

-- CreateTable
CREATE TABLE "member_notes" (
    "id" UUID NOT NULL,
    "member_id" UUID NOT NULL,
    "author_id" UUID NOT NULL,
    "body" TEXT NOT NULL,
    "created_at" TIMESTAMP(3) NOT NULL DEFAULT CURRENT_TIMESTAMP,

    CONSTRAINT "member_notes_pkey" PRIMARY KEY ("id")
);

-- CreateTable
CREATE TABLE "subscription_plans" (
    "id" UUID NOT NULL,
    "name" VARCHAR(120) NOT NULL,
    "description" TEXT,
    "price" DECIMAL(12,2) NOT NULL,
    "duration_unit" "DurationUnit" NOT NULL,
    "duration_value" INTEGER NOT NULL,
    "features" TEXT[] DEFAULT ARRAY[]::TEXT[],
    "visit_limit" INTEGER,
    "hour_limit" INTEGER,
    "max_freeze_days" INTEGER NOT NULL DEFAULT 0,
    "max_freeze_count" INTEGER NOT NULL DEFAULT 0,
    "grace_period_days" INTEGER NOT NULL DEFAULT 0,
    "status" "PlanStatus" NOT NULL DEFAULT 'ACTIVE',
    "created_at" TIMESTAMP(3) NOT NULL DEFAULT CURRENT_TIMESTAMP,
    "updated_at" TIMESTAMP(3) NOT NULL,
    "archived_at" TIMESTAMP(3),

    CONSTRAINT "subscription_plans_pkey" PRIMARY KEY ("id")
);

-- CreateTable
CREATE TABLE "subscriptions" (
    "id" UUID NOT NULL,
    "subscription_no" VARCHAR(20) NOT NULL DEFAULT ('S-' || lpad(nextval('subscription_no_seq')::text, 6, '0')),
    "member_id" UUID NOT NULL,
    "plan_id" UUID NOT NULL,
    "status" "SubscriptionStatus" NOT NULL DEFAULT 'PENDING',
    "planned_start_date" DATE NOT NULL,
    "start_date" DATE,
    "end_date" DATE,
    "price" DECIMAL(12,2) NOT NULL,
    "discount" DECIMAL(12,2) NOT NULL DEFAULT 0,
    "duration_unit" "DurationUnit" NOT NULL,
    "duration_value" INTEGER NOT NULL,
    "max_freeze_days" INTEGER NOT NULL,
    "max_freeze_count" INTEGER NOT NULL,
    "grace_period_days" INTEGER NOT NULL,
    "frozen_days_used" INTEGER NOT NULL DEFAULT 0,
    "freeze_count" INTEGER NOT NULL DEFAULT 0,
    "auto_renew" BOOLEAN NOT NULL DEFAULT false,
    "status_reason" TEXT,
    "cancelled_at" TIMESTAMP(3),
    "suspended_at" TIMESTAMP(3),
    "created_by" UUID,
    "created_at" TIMESTAMP(3) NOT NULL DEFAULT CURRENT_TIMESTAMP,
    "updated_at" TIMESTAMP(3) NOT NULL,

    CONSTRAINT "subscriptions_pkey" PRIMARY KEY ("id")
);

-- CreateTable
CREATE TABLE "subscription_status_changes" (
    "id" UUID NOT NULL,
    "subscription_id" UUID NOT NULL,
    "from_status" "SubscriptionStatus",
    "to_status" "SubscriptionStatus" NOT NULL,
    "reason" TEXT,
    "actor_id" UUID,
    "created_at" TIMESTAMP(3) NOT NULL DEFAULT CURRENT_TIMESTAMP,

    CONSTRAINT "subscription_status_changes_pkey" PRIMARY KEY ("id")
);

-- CreateTable
CREATE TABLE "subscription_freezes" (
    "id" UUID NOT NULL,
    "subscription_id" UUID NOT NULL,
    "start_date" DATE NOT NULL,
    "end_date" DATE NOT NULL,
    "actual_end_date" DATE,
    "credited_days" INTEGER NOT NULL DEFAULT 0,
    "status" "FreezeStatus" NOT NULL DEFAULT 'SCHEDULED',
    "reason" TEXT NOT NULL,
    "override_reason" TEXT,
    "created_by" UUID,
    "resumed_by" UUID,
    "created_at" TIMESTAMP(3) NOT NULL DEFAULT CURRENT_TIMESTAMP,
    "updated_at" TIMESTAMP(3) NOT NULL,

    CONSTRAINT "subscription_freezes_pkey" PRIMARY KEY ("id")
);

-- CreateTable
CREATE TABLE "renewal_history" (
    "id" UUID NOT NULL,
    "subscription_id" UUID NOT NULL,
    "invoice_id" UUID,
    "payment_id" UUID,
    "type" "RenewalType" NOT NULL,
    "previous_end_date" DATE,
    "period_start" DATE NOT NULL,
    "period_end" DATE NOT NULL,
    "amount" DECIMAL(12,2) NOT NULL,
    "override_reason" TEXT,
    "performed_by" UUID,
    "created_at" TIMESTAMP(3) NOT NULL DEFAULT CURRENT_TIMESTAMP,

    CONSTRAINT "renewal_history_pkey" PRIMARY KEY ("id")
);

-- CreateTable
CREATE TABLE "invoices" (
    "id" UUID NOT NULL,
    "invoice_number" VARCHAR(20) NOT NULL DEFAULT ('INV-' || lpad(nextval('invoice_no_seq')::text, 7, '0')),
    "member_id" UUID NOT NULL,
    "subscription_id" UUID,
    "plan_id" UUID,
    "duration_unit" "DurationUnit",
    "duration_value" INTEGER,
    "freeze_days" INTEGER,
    "freeze_count" INTEGER,
    "type" "InvoiceType" NOT NULL,
    "status" "InvoiceStatus" NOT NULL DEFAULT 'ISSUED',
    "issue_date" DATE NOT NULL,
    "due_date" DATE NOT NULL,
    "subtotal" DECIMAL(12,2) NOT NULL,
    "discount" DECIMAL(12,2) NOT NULL DEFAULT 0,
    "total" DECIMAL(12,2) NOT NULL,
    "amount_paid" DECIMAL(12,2) NOT NULL DEFAULT 0,
    "notes" TEXT,
    "void_reason" TEXT,
    "voided_at" TIMESTAMP(3),
    "voided_by" UUID,
    "created_by" UUID,
    "created_at" TIMESTAMP(3) NOT NULL DEFAULT CURRENT_TIMESTAMP,
    "updated_at" TIMESTAMP(3) NOT NULL,

    CONSTRAINT "invoices_pkey" PRIMARY KEY ("id")
);

-- CreateTable
CREATE TABLE "invoice_items" (
    "id" UUID NOT NULL,
    "invoice_id" UUID NOT NULL,
    "description" VARCHAR(255) NOT NULL,
    "quantity" INTEGER NOT NULL DEFAULT 1,
    "unit_price" DECIMAL(12,2) NOT NULL,
    "discount" DECIMAL(12,2) NOT NULL DEFAULT 0,
    "line_total" DECIMAL(12,2) NOT NULL,
    "created_at" TIMESTAMP(3) NOT NULL DEFAULT CURRENT_TIMESTAMP,

    CONSTRAINT "invoice_items_pkey" PRIMARY KEY ("id")
);

-- CreateTable
CREATE TABLE "payment_methods" (
    "id" UUID NOT NULL,
    "code" VARCHAR(40) NOT NULL,
    "name_en" VARCHAR(80) NOT NULL,
    "name_ar" VARCHAR(80) NOT NULL,
    "is_active" BOOLEAN NOT NULL DEFAULT true,
    "created_at" TIMESTAMP(3) NOT NULL DEFAULT CURRENT_TIMESTAMP,

    CONSTRAINT "payment_methods_pkey" PRIMARY KEY ("id")
);

-- CreateTable
CREATE TABLE "payments" (
    "id" UUID NOT NULL,
    "transaction_id" VARCHAR(24) NOT NULL DEFAULT ('PAY-' || lpad(nextval('payment_no_seq')::text, 8, '0')),
    "idempotency_key" VARCHAR(100),
    "kind" "PaymentKind" NOT NULL DEFAULT 'PAYMENT',
    "status" "PaymentStatus" NOT NULL DEFAULT 'COMPLETED',
    "member_id" UUID NOT NULL,
    "amount" DECIMAL(12,2) NOT NULL,
    "method_id" UUID NOT NULL,
    "paid_at" TIMESTAMP(3) NOT NULL,
    "reference" VARCHAR(120),
    "notes" TEXT,
    "reverses_payment_id" UUID,
    "recorded_by" UUID NOT NULL,
    "created_at" TIMESTAMP(3) NOT NULL DEFAULT CURRENT_TIMESTAMP,

    CONSTRAINT "payments_pkey" PRIMARY KEY ("id")
);

-- CreateTable
CREATE TABLE "payment_allocations" (
    "id" UUID NOT NULL,
    "payment_id" UUID NOT NULL,
    "invoice_id" UUID NOT NULL,
    "amount" DECIMAL(12,2) NOT NULL,
    "source" "AllocationSource" NOT NULL DEFAULT 'PAYMENT',
    "refund_id" UUID,
    "created_by" UUID,
    "created_at" TIMESTAMP(3) NOT NULL DEFAULT CURRENT_TIMESTAMP,

    CONSTRAINT "payment_allocations_pkey" PRIMARY KEY ("id")
);

-- CreateTable
CREATE TABLE "refunds" (
    "id" UUID NOT NULL,
    "refund_number" VARCHAR(20) NOT NULL DEFAULT ('REF-' || lpad(nextval('refund_no_seq')::text, 7, '0')),
    "idempotency_key" VARCHAR(100),
    "payment_id" UUID NOT NULL,
    "member_id" UUID NOT NULL,
    "amount" DECIMAL(12,2) NOT NULL,
    "method_id" UUID NOT NULL,
    "reason" TEXT NOT NULL,
    "refunded_at" TIMESTAMP(3) NOT NULL DEFAULT CURRENT_TIMESTAMP,
    "refunded_by" UUID NOT NULL,
    "created_at" TIMESTAMP(3) NOT NULL DEFAULT CURRENT_TIMESTAMP,

    CONSTRAINT "refunds_pkey" PRIMARY KEY ("id")
);

-- CreateTable
CREATE TABLE "idempotency_records" (
    "key" VARCHAR(100) NOT NULL,
    "scope" VARCHAR(60) NOT NULL,
    "request_hash" VARCHAR(64) NOT NULL,
    "user_id" UUID,
    "response" JSONB NOT NULL,
    "created_at" TIMESTAMP(3) NOT NULL DEFAULT CURRENT_TIMESTAMP,

    CONSTRAINT "idempotency_records_pkey" PRIMARY KEY ("key")
);

-- CreateTable
CREATE TABLE "audit_logs" (
    "id" UUID NOT NULL,
    "actor_id" UUID,
    "action" VARCHAR(80) NOT NULL,
    "entity_type" VARCHAR(60) NOT NULL,
    "entity_id" VARCHAR(64),
    "before" JSONB,
    "after" JSONB,
    "reason" TEXT,
    "ip" VARCHAR(64),
    "user_agent" VARCHAR(255),
    "created_at" TIMESTAMP(3) NOT NULL DEFAULT CURRENT_TIMESTAMP,

    CONSTRAINT "audit_logs_pkey" PRIMARY KEY ("id")
);

-- CreateTable
CREATE TABLE "notifications" (
    "id" UUID NOT NULL,
    "member_id" UUID,
    "channel" "NotificationChannel" NOT NULL,
    "type" VARCHAR(60) NOT NULL,
    "dedupe_key" VARCHAR(200) NOT NULL,
    "recipient" VARCHAR(254),
    "subject" VARCHAR(200),
    "body" TEXT NOT NULL,
    "status" "NotificationStatus" NOT NULL DEFAULT 'PENDING',
    "attempts" INTEGER NOT NULL DEFAULT 0,
    "last_error" TEXT,
    "sent_at" TIMESTAMP(3),
    "created_at" TIMESTAMP(3) NOT NULL DEFAULT CURRENT_TIMESTAMP,
    "updated_at" TIMESTAMP(3) NOT NULL,

    CONSTRAINT "notifications_pkey" PRIMARY KEY ("id")
);

-- CreateTable
CREATE TABLE "settings" (
    "key" VARCHAR(80) NOT NULL,
    "value" JSONB NOT NULL,
    "updated_by" UUID,
    "updated_at" TIMESTAMP(3) NOT NULL,

    CONSTRAINT "settings_pkey" PRIMARY KEY ("key")
);

-- CreateTable
CREATE TABLE "job_runs" (
    "id" UUID NOT NULL,
    "job" VARCHAR(80) NOT NULL,
    "started_at" TIMESTAMP(3) NOT NULL DEFAULT CURRENT_TIMESTAMP,
    "finished_at" TIMESTAMP(3),
    "status" VARCHAR(20) NOT NULL,
    "result" JSONB,
    "error" TEXT,

    CONSTRAINT "job_runs_pkey" PRIMARY KEY ("id")
);

-- CreateIndex
CREATE UNIQUE INDEX "roles_key_key" ON "roles"("key");

-- CreateIndex
CREATE UNIQUE INDEX "permissions_key_key" ON "permissions"("key");

-- CreateIndex
CREATE UNIQUE INDEX "users_email_key" ON "users"("email");

-- CreateIndex
CREATE UNIQUE INDEX "refresh_tokens_token_hash_key" ON "refresh_tokens"("token_hash");

-- CreateIndex
CREATE INDEX "refresh_tokens_user_id_idx" ON "refresh_tokens"("user_id");

-- CreateIndex
CREATE INDEX "refresh_tokens_family_id_idx" ON "refresh_tokens"("family_id");

-- CreateIndex
CREATE UNIQUE INDEX "members_member_code_key" ON "members"("member_code");

-- CreateIndex
CREATE INDEX "members_status_idx" ON "members"("status");

-- CreateIndex
CREATE INDEX "members_full_name_idx" ON "members"("full_name");

-- CreateIndex
CREATE INDEX "members_phone_idx" ON "members"("phone");

-- CreateIndex
CREATE INDEX "member_notes_member_id_created_at_idx" ON "member_notes"("member_id", "created_at");

-- CreateIndex
CREATE INDEX "subscription_plans_status_idx" ON "subscription_plans"("status");

-- CreateIndex
CREATE UNIQUE INDEX "subscriptions_subscription_no_key" ON "subscriptions"("subscription_no");

-- CreateIndex
CREATE INDEX "subscriptions_member_id_status_idx" ON "subscriptions"("member_id", "status");

-- CreateIndex
CREATE INDEX "subscriptions_status_end_date_idx" ON "subscriptions"("status", "end_date");

-- CreateIndex
CREATE INDEX "subscription_status_changes_subscription_id_created_at_idx" ON "subscription_status_changes"("subscription_id", "created_at");

-- CreateIndex
CREATE INDEX "subscription_freezes_subscription_id_status_idx" ON "subscription_freezes"("subscription_id", "status");

-- CreateIndex
CREATE INDEX "subscription_freezes_status_start_date_idx" ON "subscription_freezes"("status", "start_date");

-- CreateIndex
CREATE INDEX "subscription_freezes_status_end_date_idx" ON "subscription_freezes"("status", "end_date");

-- CreateIndex
CREATE UNIQUE INDEX "renewal_history_invoice_id_key" ON "renewal_history"("invoice_id");

-- CreateIndex
CREATE INDEX "renewal_history_subscription_id_created_at_idx" ON "renewal_history"("subscription_id", "created_at");

-- CreateIndex
CREATE INDEX "renewal_history_created_at_idx" ON "renewal_history"("created_at");

-- CreateIndex
CREATE UNIQUE INDEX "invoices_invoice_number_key" ON "invoices"("invoice_number");

-- CreateIndex
CREATE INDEX "invoices_member_id_status_idx" ON "invoices"("member_id", "status");

-- CreateIndex
CREATE INDEX "invoices_status_due_date_idx" ON "invoices"("status", "due_date");

-- CreateIndex
CREATE INDEX "invoices_subscription_id_idx" ON "invoices"("subscription_id");

-- CreateIndex
CREATE INDEX "invoice_items_invoice_id_idx" ON "invoice_items"("invoice_id");

-- CreateIndex
CREATE UNIQUE INDEX "payment_methods_code_key" ON "payment_methods"("code");

-- CreateIndex
CREATE UNIQUE INDEX "payments_transaction_id_key" ON "payments"("transaction_id");

-- CreateIndex
CREATE UNIQUE INDEX "payments_idempotency_key_key" ON "payments"("idempotency_key");

-- CreateIndex
CREATE UNIQUE INDEX "payments_reverses_payment_id_key" ON "payments"("reverses_payment_id");

-- CreateIndex
CREATE INDEX "payments_member_id_paid_at_idx" ON "payments"("member_id", "paid_at");

-- CreateIndex
CREATE INDEX "payments_paid_at_idx" ON "payments"("paid_at");

-- CreateIndex
CREATE INDEX "payments_method_id_paid_at_idx" ON "payments"("method_id", "paid_at");

-- CreateIndex
CREATE INDEX "payment_allocations_payment_id_idx" ON "payment_allocations"("payment_id");

-- CreateIndex
CREATE INDEX "payment_allocations_invoice_id_idx" ON "payment_allocations"("invoice_id");

-- CreateIndex
CREATE UNIQUE INDEX "refunds_refund_number_key" ON "refunds"("refund_number");

-- CreateIndex
CREATE UNIQUE INDEX "refunds_idempotency_key_key" ON "refunds"("idempotency_key");

-- CreateIndex
CREATE INDEX "refunds_payment_id_idx" ON "refunds"("payment_id");

-- CreateIndex
CREATE INDEX "refunds_refunded_at_idx" ON "refunds"("refunded_at");

-- CreateIndex
CREATE INDEX "audit_logs_entity_type_entity_id_idx" ON "audit_logs"("entity_type", "entity_id");

-- CreateIndex
CREATE INDEX "audit_logs_actor_id_created_at_idx" ON "audit_logs"("actor_id", "created_at");

-- CreateIndex
CREATE INDEX "audit_logs_action_created_at_idx" ON "audit_logs"("action", "created_at");

-- CreateIndex
CREATE INDEX "audit_logs_created_at_idx" ON "audit_logs"("created_at");

-- CreateIndex
CREATE UNIQUE INDEX "notifications_dedupe_key_key" ON "notifications"("dedupe_key");

-- CreateIndex
CREATE INDEX "notifications_status_created_at_idx" ON "notifications"("status", "created_at");

-- CreateIndex
CREATE INDEX "notifications_member_id_idx" ON "notifications"("member_id");

-- CreateIndex
CREATE INDEX "job_runs_job_started_at_idx" ON "job_runs"("job", "started_at");

-- AddForeignKey
ALTER TABLE "role_permissions" ADD CONSTRAINT "role_permissions_role_id_fkey" FOREIGN KEY ("role_id") REFERENCES "roles"("id") ON DELETE CASCADE ON UPDATE CASCADE;

-- AddForeignKey
ALTER TABLE "role_permissions" ADD CONSTRAINT "role_permissions_permission_id_fkey" FOREIGN KEY ("permission_id") REFERENCES "permissions"("id") ON DELETE CASCADE ON UPDATE CASCADE;

-- AddForeignKey
ALTER TABLE "users" ADD CONSTRAINT "users_role_id_fkey" FOREIGN KEY ("role_id") REFERENCES "roles"("id") ON DELETE RESTRICT ON UPDATE CASCADE;

-- AddForeignKey
ALTER TABLE "refresh_tokens" ADD CONSTRAINT "refresh_tokens_user_id_fkey" FOREIGN KEY ("user_id") REFERENCES "users"("id") ON DELETE CASCADE ON UPDATE CASCADE;

-- AddForeignKey
ALTER TABLE "member_notes" ADD CONSTRAINT "member_notes_member_id_fkey" FOREIGN KEY ("member_id") REFERENCES "members"("id") ON DELETE RESTRICT ON UPDATE CASCADE;

-- AddForeignKey
ALTER TABLE "subscriptions" ADD CONSTRAINT "subscriptions_member_id_fkey" FOREIGN KEY ("member_id") REFERENCES "members"("id") ON DELETE RESTRICT ON UPDATE CASCADE;

-- AddForeignKey
ALTER TABLE "subscriptions" ADD CONSTRAINT "subscriptions_plan_id_fkey" FOREIGN KEY ("plan_id") REFERENCES "subscription_plans"("id") ON DELETE RESTRICT ON UPDATE CASCADE;

-- AddForeignKey
ALTER TABLE "subscription_status_changes" ADD CONSTRAINT "subscription_status_changes_subscription_id_fkey" FOREIGN KEY ("subscription_id") REFERENCES "subscriptions"("id") ON DELETE RESTRICT ON UPDATE CASCADE;

-- AddForeignKey
ALTER TABLE "subscription_freezes" ADD CONSTRAINT "subscription_freezes_subscription_id_fkey" FOREIGN KEY ("subscription_id") REFERENCES "subscriptions"("id") ON DELETE RESTRICT ON UPDATE CASCADE;

-- AddForeignKey
ALTER TABLE "renewal_history" ADD CONSTRAINT "renewal_history_subscription_id_fkey" FOREIGN KEY ("subscription_id") REFERENCES "subscriptions"("id") ON DELETE RESTRICT ON UPDATE CASCADE;

-- AddForeignKey
ALTER TABLE "renewal_history" ADD CONSTRAINT "renewal_history_invoice_id_fkey" FOREIGN KEY ("invoice_id") REFERENCES "invoices"("id") ON DELETE RESTRICT ON UPDATE CASCADE;

-- AddForeignKey
ALTER TABLE "invoices" ADD CONSTRAINT "invoices_member_id_fkey" FOREIGN KEY ("member_id") REFERENCES "members"("id") ON DELETE RESTRICT ON UPDATE CASCADE;

-- AddForeignKey
ALTER TABLE "invoices" ADD CONSTRAINT "invoices_subscription_id_fkey" FOREIGN KEY ("subscription_id") REFERENCES "subscriptions"("id") ON DELETE RESTRICT ON UPDATE CASCADE;

-- AddForeignKey
ALTER TABLE "invoice_items" ADD CONSTRAINT "invoice_items_invoice_id_fkey" FOREIGN KEY ("invoice_id") REFERENCES "invoices"("id") ON DELETE RESTRICT ON UPDATE CASCADE;

-- AddForeignKey
ALTER TABLE "payments" ADD CONSTRAINT "payments_member_id_fkey" FOREIGN KEY ("member_id") REFERENCES "members"("id") ON DELETE RESTRICT ON UPDATE CASCADE;

-- AddForeignKey
ALTER TABLE "payments" ADD CONSTRAINT "payments_method_id_fkey" FOREIGN KEY ("method_id") REFERENCES "payment_methods"("id") ON DELETE RESTRICT ON UPDATE CASCADE;

-- AddForeignKey
ALTER TABLE "payments" ADD CONSTRAINT "payments_reverses_payment_id_fkey" FOREIGN KEY ("reverses_payment_id") REFERENCES "payments"("id") ON DELETE RESTRICT ON UPDATE CASCADE;

-- AddForeignKey
ALTER TABLE "payment_allocations" ADD CONSTRAINT "payment_allocations_payment_id_fkey" FOREIGN KEY ("payment_id") REFERENCES "payments"("id") ON DELETE RESTRICT ON UPDATE CASCADE;

-- AddForeignKey
ALTER TABLE "payment_allocations" ADD CONSTRAINT "payment_allocations_invoice_id_fkey" FOREIGN KEY ("invoice_id") REFERENCES "invoices"("id") ON DELETE RESTRICT ON UPDATE CASCADE;

-- AddForeignKey
ALTER TABLE "payment_allocations" ADD CONSTRAINT "payment_allocations_refund_id_fkey" FOREIGN KEY ("refund_id") REFERENCES "refunds"("id") ON DELETE RESTRICT ON UPDATE CASCADE;

-- AddForeignKey
ALTER TABLE "refunds" ADD CONSTRAINT "refunds_payment_id_fkey" FOREIGN KEY ("payment_id") REFERENCES "payments"("id") ON DELETE RESTRICT ON UPDATE CASCADE;

-- AddForeignKey
ALTER TABLE "refunds" ADD CONSTRAINT "refunds_member_id_fkey" FOREIGN KEY ("member_id") REFERENCES "members"("id") ON DELETE RESTRICT ON UPDATE CASCADE;

-- AddForeignKey
ALTER TABLE "refunds" ADD CONSTRAINT "refunds_method_id_fkey" FOREIGN KEY ("method_id") REFERENCES "payment_methods"("id") ON DELETE RESTRICT ON UPDATE CASCADE;

-- AddForeignKey
ALTER TABLE "notifications" ADD CONSTRAINT "notifications_member_id_fkey" FOREIGN KEY ("member_id") REFERENCES "members"("id") ON DELETE RESTRICT ON UPDATE CASCADE;

-- CreateTable
CREATE TABLE "job_locks" (
    "name" VARCHAR(80) NOT NULL,
    "owner" VARCHAR(80) NOT NULL,
    "locked_until" TIMESTAMP(3) NOT NULL,

    CONSTRAINT "job_locks_pkey" PRIMARY KEY ("name")
);

-- ═══════════════════════ Integrity rules the ORM cannot express ═══════════════════════

CREATE EXTENSION IF NOT EXISTS btree_gist;

-- Duplicate prevention for live (non-deleted) members.
CREATE UNIQUE INDEX "members_phone_live_key" ON "members" ("phone") WHERE "deleted_at" IS NULL;
CREATE UNIQUE INDEX "members_email_live_key" ON "members" (lower("email")) WHERE "deleted_at" IS NULL AND "email" IS NOT NULL;

-- At most one open (unpaid) renewal invoice per subscription: blocks duplicate renewals.
CREATE UNIQUE INDEX "invoices_one_open_renewal_per_subscription" ON "invoices" ("subscription_id")
  WHERE "type" = 'RENEWAL' AND "status" IN ('ISSUED', 'PARTIALLY_PAID');

-- Freeze periods of one subscription can never overlap.
ALTER TABLE "subscription_freezes" ADD CONSTRAINT "subscription_freezes_no_overlap"
  EXCLUDE USING gist ("subscription_id" WITH =, daterange("start_date", COALESCE("actual_end_date", "end_date"), '[]') WITH &&)
  WHERE ("status" <> 'CANCELLED');

-- Value checks.
ALTER TABLE "subscription_plans" ADD CONSTRAINT "plans_values_check" CHECK (
  "price" >= 0 AND "duration_value" > 0 AND "max_freeze_days" >= 0 AND "max_freeze_count" >= 0
  AND "grace_period_days" >= 0 AND ("visit_limit" IS NULL OR "visit_limit" > 0) AND ("hour_limit" IS NULL OR "hour_limit" > 0));
ALTER TABLE "subscriptions" ADD CONSTRAINT "subscriptions_values_check" CHECK (
  "price" >= 0 AND "discount" >= 0 AND "discount" <= "price" AND "frozen_days_used" >= 0 AND "freeze_count" >= 0
  AND ("end_date" IS NULL OR "start_date" IS NULL OR "end_date" >= "start_date"));
ALTER TABLE "subscription_freezes" ADD CONSTRAINT "freezes_values_check" CHECK (
  "end_date" >= "start_date" AND "credited_days" >= 0 AND ("actual_end_date" IS NULL OR "actual_end_date" >= "start_date"));
ALTER TABLE "invoices" ADD CONSTRAINT "invoices_amounts_check" CHECK (
  "subtotal" >= 0 AND "discount" >= 0 AND "total" = "subtotal" - "discount" AND "total" >= 0
  AND "amount_paid" >= 0 AND "amount_paid" <= "total");
ALTER TABLE "invoice_items" ADD CONSTRAINT "invoice_items_amounts_check" CHECK (
  "quantity" > 0 AND "unit_price" >= 0 AND "discount" >= 0 AND "line_total" = "unit_price" * "quantity" - "discount" AND "line_total" >= 0);
ALTER TABLE "payments" ADD CONSTRAINT "payments_amount_sign_check" CHECK (
  ("kind" = 'PAYMENT' AND "amount" > 0 AND "reverses_payment_id" IS NULL)
  OR ("kind" = 'REVERSAL' AND "amount" < 0 AND "reverses_payment_id" IS NOT NULL));
ALTER TABLE "payment_allocations" ADD CONSTRAINT "allocations_sign_check" CHECK (
  ("source" = 'PAYMENT' AND "amount" > 0) OR ("source" <> 'PAYMENT' AND "amount" < 0));
ALTER TABLE "refunds" ADD CONSTRAINT "refunds_amount_check" CHECK ("amount" > 0);

-- ── Immutable financial history ──
CREATE OR REPLACE FUNCTION forbid_change() RETURNS trigger AS $$
BEGIN
  RAISE EXCEPTION 'Rows of % are permanent and cannot be %d', TG_TABLE_NAME, lower(TG_OP)
    USING ERRCODE = 'P0001';
END $$ LANGUAGE plpgsql;

CREATE TRIGGER "payment_allocations_immutable" BEFORE UPDATE OR DELETE ON "payment_allocations" FOR EACH ROW EXECUTE FUNCTION forbid_change();
CREATE TRIGGER "refunds_immutable" BEFORE UPDATE OR DELETE ON "refunds" FOR EACH ROW EXECUTE FUNCTION forbid_change();
CREATE TRIGGER "renewal_history_immutable" BEFORE UPDATE OR DELETE ON "renewal_history" FOR EACH ROW EXECUTE FUNCTION forbid_change();
CREATE TRIGGER "audit_logs_immutable" BEFORE UPDATE OR DELETE ON "audit_logs" FOR EACH ROW EXECUTE FUNCTION forbid_change();
CREATE TRIGGER "status_changes_immutable" BEFORE UPDATE OR DELETE ON "subscription_status_changes" FOR EACH ROW EXECUTE FUNCTION forbid_change();
CREATE TRIGGER "invoice_items_immutable" BEFORE UPDATE OR DELETE ON "invoice_items" FOR EACH ROW EXECUTE FUNCTION forbid_change();
CREATE TRIGGER "payments_no_delete" BEFORE DELETE ON "payments" FOR EACH ROW EXECUTE FUNCTION forbid_change();
CREATE TRIGGER "invoices_no_delete" BEFORE DELETE ON "invoices" FOR EACH ROW EXECUTE FUNCTION forbid_change();
CREATE TRIGGER "subscriptions_no_delete" BEFORE DELETE ON "subscriptions" FOR EACH ROW EXECUTE FUNCTION forbid_change();
CREATE TRIGGER "members_no_delete" BEFORE DELETE ON "members" FOR EACH ROW EXECUTE FUNCTION forbid_change();

-- A payment row may only change from COMPLETED to REVERSED; nothing else ever changes.
CREATE OR REPLACE FUNCTION payments_guard_update() RETURNS trigger AS $$
BEGIN
  IF NEW.status = 'REVERSED' AND OLD.status = 'COMPLETED'
     AND (NEW.amount, NEW.member_id, NEW.method_id, NEW.paid_at, NEW.kind, NEW.transaction_id)
         IS NOT DISTINCT FROM (OLD.amount, OLD.member_id, OLD.method_id, OLD.paid_at, OLD.kind, OLD.transaction_id) THEN
    RETURN NEW;
  END IF;
  RAISE EXCEPTION 'Payments are immutable; use a reversal entry' USING ERRCODE = 'P0001';
END $$ LANGUAGE plpgsql;
CREATE TRIGGER "payments_guard_update" BEFORE UPDATE ON "payments" FOR EACH ROW EXECUTE FUNCTION payments_guard_update();

-- An invoice's money can never change after issue (only its paid cache, status and void fields).
CREATE OR REPLACE FUNCTION invoices_guard_update() RETURNS trigger AS $$
BEGIN
  IF (NEW.subtotal, NEW.discount, NEW.total, NEW.member_id, NEW.type)
     IS DISTINCT FROM (OLD.subtotal, OLD.discount, OLD.total, OLD.member_id, OLD.type) THEN
    RAISE EXCEPTION 'Invoice amounts are immutable' USING ERRCODE = 'P0001';
  END IF;
  IF OLD.status = 'VOID' AND NEW.status <> 'VOID' THEN
    RAISE EXCEPTION 'A void invoice cannot be reopened' USING ERRCODE = 'P0001';
  END IF;
  RETURN NEW;
END $$ LANGUAGE plpgsql;
CREATE TRIGGER "invoices_guard_update" BEFORE UPDATE ON "invoices" FOR EACH ROW EXECUTE FUNCTION invoices_guard_update();

-- ── Ledger consistency, checked at COMMIT (deferred constraint triggers) ──
-- invoices.amount_paid must always equal the sum of its allocation rows.
CREATE OR REPLACE FUNCTION check_invoice_ledger() RETURNS trigger AS $$
DECLARE
  inv_id uuid;
  cached numeric; ledger numeric;
BEGIN
  IF TG_TABLE_NAME = 'invoices' THEN inv_id := NEW.id; ELSE inv_id := NEW.invoice_id; END IF;
  SELECT amount_paid INTO cached FROM invoices WHERE id = inv_id;
  SELECT COALESCE(SUM(amount), 0) INTO ledger FROM payment_allocations WHERE invoice_id = inv_id;
  IF cached IS DISTINCT FROM ledger THEN
    RAISE EXCEPTION 'Invoice % paid amount % does not match its allocations %', inv_id, cached, ledger USING ERRCODE = 'P0001';
  END IF;
  RETURN NULL;
END $$ LANGUAGE plpgsql;
CREATE CONSTRAINT TRIGGER "allocations_match_invoice" AFTER INSERT ON "payment_allocations"
  DEFERRABLE INITIALLY DEFERRED FOR EACH ROW EXECUTE FUNCTION check_invoice_ledger();
CREATE CONSTRAINT TRIGGER "invoice_matches_allocations" AFTER INSERT OR UPDATE ON "invoices"
  DEFERRABLE INITIALLY DEFERRED FOR EACH ROW EXECUTE FUNCTION check_invoice_ledger();

-- A payment can never be allocated + refunded beyond its amount, and never below zero.
CREATE OR REPLACE FUNCTION check_payment_ledger() RETURNS trigger AS $$
DECLARE
  p_amount numeric; p_kind text; allocated numeric; refunded numeric;
BEGIN
  SELECT amount, kind INTO p_amount, p_kind FROM payments WHERE id = NEW.payment_id;
  IF p_kind <> 'PAYMENT' THEN
    RAISE EXCEPTION 'Only PAYMENT rows can carry allocations or refunds' USING ERRCODE = 'P0001';
  END IF;
  SELECT COALESCE(SUM(amount), 0) INTO allocated FROM payment_allocations WHERE payment_id = NEW.payment_id;
  SELECT COALESCE(SUM(amount), 0) INTO refunded FROM refunds WHERE payment_id = NEW.payment_id;
  IF allocated < 0 OR allocated + refunded > p_amount THEN
    RAISE EXCEPTION 'Payment % over-allocated (allocated %, refunded %, amount %)', NEW.payment_id, allocated, refunded, p_amount USING ERRCODE = 'P0001';
  END IF;
  RETURN NULL;
END $$ LANGUAGE plpgsql;
CREATE CONSTRAINT TRIGGER "allocations_within_payment" AFTER INSERT ON "payment_allocations"
  DEFERRABLE INITIALLY DEFERRED FOR EACH ROW EXECUTE FUNCTION check_payment_ledger();
CREATE CONSTRAINT TRIGGER "refunds_within_payment" AFTER INSERT ON "refunds"
  DEFERRABLE INITIALLY DEFERRED FOR EACH ROW EXECUTE FUNCTION check_payment_ledger();
