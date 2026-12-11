<?php

namespace Tests\Feature\Database\Concerns;

use Illuminate\Support\Facades\DB;

/**
 * For tests that roll back and re-run migrations older than 000017
 * (payment_discounts). Its down() runs first, as a real rollback would:
 *
 *  - on SQLite, check_payment_discounts_net refers to payments, and SQLite
 *    refuses to rename a rebuilt table into "payments" while a trigger on
 *    another table refers to it (migrations 000004, 000008, 000011);
 *  - on PostgreSQL, its triggers use prevent_permanent_delete() (dropped
 *    by 000005's down());
 *  - on MySQL and PostgreSQL, payment_discounts references discounts
 *    (dropped by 000016's down()).
 *
 * The table is empty here, and DatabaseMigrations' rollback at the end of
 * the test calls the same down() again, which drops only what exists.
 */
trait WithoutPaymentDiscounts
{
    protected function setUpWithoutPaymentDiscounts(): void
    {
        (require database_path('migrations/2026_12_11_000017_create_payment_discounts_table.php'))->down();

        $this->assertFalse(DB::getSchemaBuilder()->hasTable('payment_discounts'));
    }
}
