<?php

namespace Tests\Feature\CashClosing;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The navigation links to the cash closing pages read «إغلاق صندوقي» (own
 * drawer) and «سجل إغلاقات الصندوق» (closings log) on every page whose
 * navigation shows them, with the same routes and abilities as before.
 */
class CashClosingNavLabelsTest extends TestCase
{
    use RefreshDatabase;

    private const OWN_LINK_AR = '>إغلاق صندوقي</a>';

    private const LOG_LINK_AR = '>سجل إغلاقات الصندوق</a>';

    protected function setUp(): void
    {
        parent::setUp();

        config(['app.cash_closing_start_date' => '2026-12-01']);
    }

    private function ownLink(): string
    {
        return 'href="'.route('cash-closing.own').'"';
    }

    private function logLink(): string
    {
        return 'href="'.route('cash-closings.index').'"';
    }

    public function test_the_admin_sees_both_new_labels_on_every_page_with_the_navigation(): void
    {
        $admin = User::factory()->admin()->create();

        foreach (['dashboard', 'reports.index', 'cash-closing.own', 'cash-closings.index'] as $page) {
            $this->actingAs($admin)->get(route($page))->assertOk()
                ->assertSee($this->ownLink().self::OWN_LINK_AR, false)
                ->assertSee($this->logLink().self::LOG_LINK_AR, false)
                ->assertDontSee('">إغلاق الصندوق</a>', false)
                ->assertDontSee('">إغلاقات الصندوق</a>', false);
        }
    }

    public function test_the_cashier_sees_only_the_own_drawer_link_with_its_new_label(): void
    {
        $cashier = User::factory()->cashier()->create();

        foreach (['dashboard', 'cash-closing.own'] as $page) {
            $this->actingAs($cashier)->get(route($page))->assertOk()
                ->assertSee($this->ownLink().self::OWN_LINK_AR, false)
                ->assertDontSee($this->logLink(), false)
                ->assertDontSee('سجل إغلاقات الصندوق')
                ->assertDontSee('">إغلاق الصندوق</a>', false);
        }
    }

    public function test_the_labels_come_from_the_translation_files_in_both_languages(): void
    {
        $this->assertSame('إغلاق صندوقي', trans('common.nav.my_cash_closing', [], 'ar'));
        $this->assertSame('سجل إغلاقات الصندوق', trans('common.nav.cash_closings_log', [], 'ar'));
        $this->assertSame('My cash closing', trans('common.nav.my_cash_closing', [], 'en'));
        $this->assertSame('Cash closings log', trans('common.nav.cash_closings_log', [], 'en'));

        $this->actingAs(User::factory()->admin()->create())->withSession(['locale' => 'en'])
            ->get(route('dashboard'))->assertOk()
            ->assertSee($this->ownLink().'>My cash closing</a>', false)
            ->assertSee($this->logLink().'>Cash closings log</a>', false);
    }
}
