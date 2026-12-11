<?php

namespace Tests\Feature\Database;

use App\Models\Payment;
use App\Models\Refund;
use App\Models\User;
use App\Services\CashClosingService;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * The database itself (CHECK constraint cash_closing_items_kind_link_check,
 * migration 000013) makes every closing item link exactly the operation its
 * kind names. Rows are written with plain SQL, never through Eloquent, so the
 * model's own guard can't be what refuses them. Runs on SQLite, PostgreSQL
 * and MySQL 8.4 (CI).
 */
class CashClosingItemCheckTest extends TestCase
{
    use RefreshDatabase;

    private const CHECK = 'cash_closing_items_kind_link_check';

    private int $closingId;

    private int $paymentId;

    private int $refundId;

    private int $sparePaymentId;

    protected function setUp(): void
    {
        parent::setUp();

        config(['app.cash_closing_start_date' => '2026-12-01']);
        $this->travelTo(Carbon::parse('2026-12-10 10:00:00'));
        $admin = User::factory()->admin()->create();

        // A real closing (with nothing in it), then a payment and a refund
        // that no closing has counted yet.
        $this->closingId = app(CashClosingService::class)->close($admin, $admin, '2026-12-10', '0')->id;
        $payment = Payment::factory()->paid()->create(['amount' => '50.00', 'paid_by' => $admin->id]);
        $this->paymentId = $payment->id;
        $this->refundId = Refund::factory()->for($payment)->create([
            'amount' => '10.00', 'refunded_by' => $admin->id, 'refunded_from_user_id' => $admin->id, 'refund_method' => 'cash',
        ])->id;
        $this->sparePaymentId = Payment::factory()->paid()->create(['paid_by' => $admin->id])->id;
    }

    public static function invalidLinks(): array
    {
        return [
            'payment item without a payment' => ['payment', false, false],
            'payment item linking a refund only' => ['payment', false, true],
            'payment item linking both' => ['payment', true, true],
            'refund item without a refund' => ['refund', false, false],
            'refund item linking a payment only' => ['refund', true, false],
            'refund item linking both' => ['refund', true, true],
        ];
    }

    #[DataProvider('invalidLinks')]
    public function test_the_database_refuses_an_item_whose_links_do_not_match_its_kind(string $kind, bool $withPayment, bool $withRefund): void
    {
        $this->assertRefusedByCheck(fn () => DB::insert(
            'INSERT INTO cash_closing_items (cash_closing_id, kind, payment_id, refund_id, method, amount, occurred_at, is_late) VALUES (?, ?, ?, ?, ?, ?, ?, ?)',
            [$this->closingId, $kind, $withPayment ? $this->paymentId : null, $withRefund ? $this->refundId : null, 'cash', '10.00', '2026-12-10 08:00:00', false],
        ));

        $this->assertSame(0, DB::table('cash_closing_items')->count());
    }

    public function test_valid_items_are_accepted_and_cannot_be_changed_into_invalid_ones_with_sql(): void
    {
        DB::insert(
            'INSERT INTO cash_closing_items (cash_closing_id, kind, payment_id, refund_id, method, amount, occurred_at, is_late) VALUES (?, ?, ?, ?, ?, ?, ?, ?)',
            [$this->closingId, 'payment', $this->paymentId, null, 'cash', '50.00', '2026-12-10 08:00:00', false],
        );
        DB::insert(
            'INSERT INTO cash_closing_items (cash_closing_id, kind, payment_id, refund_id, method, amount, occurred_at, is_late) VALUES (?, ?, ?, ?, ?, ?, ?, ?)',
            [$this->closingId, 'refund', null, $this->refundId, 'cash', '10.00', '2026-12-10 09:00:00', false],
        );
        $this->assertSame(2, DB::table('cash_closing_items')->count());

        // Plain SQL updates can't break the rule either.
        $this->assertRefusedByCheck(fn () => DB::update("UPDATE cash_closing_items SET kind = 'refund' WHERE payment_id = ?", [$this->paymentId]));
        $this->assertRefusedByCheck(fn () => DB::update('UPDATE cash_closing_items SET payment_id = NULL WHERE payment_id = ?', [$this->paymentId]));
        $this->assertRefusedByCheck(fn () => DB::update('UPDATE cash_closing_items SET payment_id = ? WHERE refund_id = ?', [$this->sparePaymentId, $this->refundId]));

        $this->assertSame(
            [['payment', $this->paymentId, null], ['refund', null, $this->refundId]],
            DB::table('cash_closing_items')->orderBy('id')->get()
                ->map(fn ($row) => [$row->kind, $row->payment_id === null ? null : (int) $row->payment_id, $row->refund_id === null ? null : (int) $row->refund_id])
                ->all(),
        );
    }

    private function assertRefusedByCheck(callable $statement): void
    {
        try {
            // Inside a transaction, so PostgreSQL keeps the test's own
            // transaction usable after the refusal.
            DB::transaction($statement);
            $this->fail('The database accepted a closing item whose links do not match its kind.');
        } catch (QueryException $e) {
            $this->assertStringContainsString(self::CHECK, $e->getMessage());
        }
    }
}
