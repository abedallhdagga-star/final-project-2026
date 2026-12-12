<?php

namespace Tests\Feature\Http;

use App\Exceptions\UnexpectedErrorHandling;
use App\Http\Controllers\DashboardController;
use App\Models\Member;
use App\Models\Payment;
use App\Models\Plan;
use App\Models\Subscription;
use App\Models\User;
use App\Services\SubscriptionService;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

/**
 * Unexpected errors must never reach staff (no exception message, SQL,
 * paths or stack trace), must be logged with useful but safe context, and
 * expected messages (validation, business rules) must still be shown.
 */
class ErrorDisclosureTest extends TestCase
{
    use RefreshDatabase;

    private const SECRET = 'SQLSTATE[HY000]: no such table secret_tbl (/var/www/app/Secret.php:42)';

    /** @var list<MessageLogged> */
    private array $logged = [];

    protected function setUp(): void
    {
        parent::setUp();

        config(['logging.default' => 'null']);
        Event::listen(MessageLogged::class, fn (MessageLogged $event) => $this->logged[] = $event);
    }

    /**
     * Every write route whose service call can blow up.
     *
     * @return array<string, array{0: string, 1: string}>
     */
    public static function failingOperations(): array
    {
        return [
            'create subscription' => ['subscriptions.store', 'createSubscription'],
            'renew' => ['subscriptions.renew', 'requestRenewal'],
            'freeze' => ['subscriptions.freeze', 'freezeSubscription'],
            'unfreeze' => ['subscriptions.unfreeze', 'unfreezeSubscription'],
            'record payment' => ['payments.pay', 'recordPayment'],
        ];
    }

    #[DataProvider('failingOperations')]
    public function test_unexpected_errors_on_forms_show_only_a_safe_arabic_message(string $route, string $method): void
    {
        foreach ([false, true] as $debug) {
            config(['app.debug' => $debug]);
            $this->logged = [];

            $this->mock(SubscriptionService::class)
                ->shouldReceive($method)
                ->andThrow(new RuntimeException(self::SECRET));

            [$url, $data, $recordKey, $recordId] = $this->requestFor($route);

            $response = $this->actingAs($admin = User::factory()->admin()->create())
                ->from('/')
                ->post($url, $data + ['password' => 'should-not-be-logged']);

            // (assertSessionHasErrors would consume the flashed errors, so the
            // message is checked on the page the user is sent back to.)
            $response->assertRedirect('/');

            $this->followRedirects($response)
                ->assertOk()
                ->assertSee('dir="rtl"', false)
                ->assertSee(UnexpectedErrorHandling::message())
                ->assertDontSee('SQLSTATE')
                ->assertDontSee('secret_tbl')
                ->assertDontSee('/var/www')
                ->assertDontSee('RuntimeException');

            $this->assertStringNotContainsString('SQLSTATE', json_encode(session()->all(), JSON_UNESCAPED_UNICODE));

            $entry = $this->singleErrorLog();
            $this->assertStringContainsString(self::SECRET, $entry->message);
            $this->assertSame($route, $entry->context['operation']);
            $this->assertSame(RuntimeException::class, $entry->context['exception_class']);
            $this->assertInstanceOf(RuntimeException::class, $entry->context['exception']);
            $this->assertSame($admin->id, $entry->context['user_id']);
            if ($recordKey) {
                $this->assertSame($recordId, $entry->context['records'][$recordKey]);
            }

            $serialized = json_encode(array_diff_key($entry->context, ['exception' => true]), JSON_UNESCAPED_UNICODE);
            $this->assertStringNotContainsString('should-not-be-logged', $serialized);
            $this->assertStringNotContainsString('_token', $serialized);
            $this->assertStringNotContainsString('idempotency_key', $serialized);
        }
    }

    public function test_unexpected_database_error_on_a_page_shows_the_generic_500_page(): void
    {
        config(['app.debug' => false]);

        $this->mock(DashboardController::class)
            ->shouldReceive('index')
            ->andThrow(new QueryException('sqlite', 'select * from secret_tbl where phone = ?', ['0599000000'], new RuntimeException(self::SECRET)));

        $this->actingAs(User::factory()->cashier()->create())
            ->get('/')
            ->assertStatus(500)
            ->assertSee('حدث خطأ غير متوقع')
            ->assertSee('dir="rtl"', false)
            ->assertDontSee('SQLSTATE')
            ->assertDontSee('secret_tbl')
            ->assertDontSee('0599000000');

        $entry = $this->singleErrorLog();
        $this->assertSame('dashboard', $entry->context['operation']);
        $this->assertSame(QueryException::class, $entry->context['exception_class']);
    }

    public function test_business_rule_messages_are_still_shown_and_not_logged_as_errors(): void
    {
        $member = Member::factory()->create();
        Payment::factory()->for($member)->create(['status' => 'unpaid', 'amount' => 30]);

        $this->actingAs(User::factory()->cashier()->create())
            ->from('/')
            ->post(route('subscriptions.store'), ['member_id' => $member->id, 'plan_id' => Plan::factory()->create()->id])
            ->assertSessionHasErrors(['error' => 'لا يمكن إنشاء اشتراك جديد لوجود مستحقات مالية سابقة بقيمة: 30']);

        $this->assertSame([], $this->errorLogs());
    }

    public function test_validation_messages_are_still_shown_and_not_logged(): void
    {
        $this->actingAs(User::factory()->admin()->create())
            ->from('/')
            ->post(route('members.store'), ['name' => '', 'phone' => ''])
            ->assertSessionHasErrors(['name', 'phone']);

        $this->assertSame([], $this->errorLogs());
    }

    public function test_forbidden_and_missing_records_keep_their_own_pages(): void
    {
        $subscription = Subscription::factory()->create(['status' => 'active']);
        $cashier = User::factory()->cashier()->create();

        $this->actingAs($cashier)->post(route('subscriptions.freeze', $subscription))->assertForbidden();
        $this->actingAs($cashier)->post(route('payments.pay', 999999), ['payment_method' => 'cash'])->assertNotFound();
        $this->post(route('logout'))->assertRedirect(route('login'));

        $this->assertSame([], $this->errorLogs());
    }

    public function test_no_controller_shows_exception_messages(): void
    {
        foreach (glob(app_path('Http/Controllers/{,*/}*.php'), GLOB_BRACE) as $file) {
            $code = file_get_contents($file);

            $this->assertStringNotContainsString('getMessage(', $code, "$file shows an exception message");
            $this->assertStringNotContainsString('catch (Throwable', $code, "$file swallows all exceptions");
            $this->assertStringNotContainsString('getTrace', $code, "$file exposes a stack trace");
        }
    }

    /**
     * @return array{0: string, 1: array<string, mixed>, 2: ?string, 3: ?int}
     */
    private function requestFor(string $route): array
    {
        $subscription = Subscription::factory()->create(['status' => 'active']);
        $payment = Payment::factory()->create(['status' => 'unpaid']);

        return match ($route) {
            'subscriptions.store' => [route($route), [
                'member_id' => $subscription->member_id,
                'plan_id' => $subscription->plan_id,
                'idempotency_key' => (string) Str::uuid(),
            ], null, null],
            'payments.pay' => [route($route, $payment), ['payment_method' => 'cash'], 'payment', $payment->id],
            default => [route($route, $subscription), ['idempotency_key' => (string) Str::uuid()], 'subscription', $subscription->id],
        };
    }

    /**
     * @return list<MessageLogged>
     */
    private function errorLogs(): array
    {
        return array_values(array_filter($this->logged, fn (MessageLogged $e) => $e->level === 'error'));
    }

    private function singleErrorLog(): MessageLogged
    {
        $errors = $this->errorLogs();
        $this->assertCount(1, $errors);

        return $errors[0];
    }
}
