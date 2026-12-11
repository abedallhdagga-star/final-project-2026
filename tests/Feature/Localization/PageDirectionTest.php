<?php

namespace Tests\Feature\Localization;

use App\Models\Member;
use App\Models\Payment;
use App\Models\Refund;
use App\Models\User;
use App\Services\CashClosingService;
use Database\Seeders\WorkspaceSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Phase E-1: every page layout (14 files) takes lang and dir from the
 * current language instead of a fixed lang="ar" dir="rtl". Only the page
 * attributes follow the language for now; the text is still Arabic.
 */
class PageDirectionTest extends TestCase
{
    use RefreshDatabase;

    public static function languages(): array
    {
        return [
            'Arabic (default)' => [null, '<html lang="ar" dir="rtl">'],
            'Arabic (session)' => ['ar', '<html lang="ar" dir="rtl">'],
            'English (session)' => ['en', '<html lang="en" dir="ltr">'],
        ];
    }

    #[DataProvider('languages')]
    public function test_every_page_layout_has_the_language_and_direction(?string $locale, string $html): void
    {
        config(['app.cash_closing_start_date' => '2026-12-01']);
        $this->travelTo(Carbon::parse('2026-12-10 10:00:00'));
        $this->seed(WorkspaceSeeder::class);
        $admin = User::factory()->admin()->create();
        $cashier = User::factory()->cashier()->create();
        $payment = Payment::where('status', 'paid')->firstOrFail();
        $refund = Refund::factory()->create(['payment_id' => $payment->id, 'amount' => 1, 'refunded_by' => $admin->id]);
        $closing = app(CashClosingService::class)->close($cashier, $cashier, '2026-12-09', '0.00');
        $member = Member::firstOrFail();

        $pages = [
            'login' => [null, route('login'), 200],
            'dashboard' => [$admin, route('dashboard'), 200],
            'account password' => [$admin, route('account.password.edit'), 200],
            'staff' => [$admin, route('staff.index'), 200],
            'reports' => [$admin, route('reports.index'), 200],
            'discounts' => [$admin, route('discounts.index'), 200],
            'members search' => [$admin, route('members.index'), 200],
            'member details' => [$admin, route('members.show', $member), 200],
            'subscription alerts' => [$admin, route('subscription-alerts.index'), 200],
            'own cash closing' => [$cashier, route('cash-closing.own'), 200],
            'cash closings' => [$admin, route('cash-closings.index'), 200],
            'cash closing details' => [$admin, route('cash-closings.show', $closing), 200],
            'payment receipt' => [$admin, route('receipts.payment', $payment), 200],
            'thermal payment receipt' => [$admin, route('receipts.payment', [$payment, 'format' => 'thermal']), 200],
            'refund receipt' => [$admin, route('receipts.refund', $refund), 200],
            'error page (403)' => [$cashier, route('staff.index'), 403],
            'error page (404)' => [$admin, route('members.show', 999999), 404],
        ];

        foreach ($pages as $name => [$user, $url, $status]) {
            $this->app['auth']->forgetGuards();
            if ($user) {
                $this->actingAs($user);
            }
            $response = $this->withSession($locale === null ? [] : ['locale' => $locale])->get($url);

            $response->assertStatus($status);
            $this->assertStringContainsString($html, $response->getContent(), $name);
            $this->assertSame(1, substr_count($response->getContent(), '<html '), $name);
        }
    }

    public function test_no_view_has_a_fixed_language_or_direction_on_the_page(): void
    {
        $views = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(resource_path('views'), \FilesystemIterator::SKIP_DOTS));
        $layouts = 0;

        foreach ($views as $file) {
            if (! str_ends_with($file->getFilename(), '.blade.php') || $file->getFilename() === 'welcome.blade.php') {
                continue;
            }
            $content = file_get_contents($file->getPathname());
            if (str_contains($content, '<html')) {
                $layouts++;
                $this->assertStringContainsString('<html lang="{{ app()->getLocale() }}" dir="{{ Locale::dir() }}">', $content, $file->getPathname());
            }
        }

        $this->assertSame(14, $layouts);
    }
}
