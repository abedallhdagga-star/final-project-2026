<?php

namespace Tests\Feature\Http;

use App\Models\Member;
use App\Models\Payment;
use App\Models\Plan;
use App\Models\Subscription;
use App\Models\User;
use App\Services\MemberSearchService;
use App\Services\MemberService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * The member search page /members, against the real database driver
 * (SQLite here, PostgreSQL and MySQL in CI), so the SQL side of the
 * Arabic, case and LIKE rules is checked on all three.
 */
class MemberSearchTest extends TestCase
{
    use RefreshDatabase;

    private function admin(): User
    {
        return User::factory()->admin()->create();
    }

    private function cashier(): User
    {
        return User::factory()->cashier()->create();
    }

    private function search(array $query, ?User $user = null): TestResponse
    {
        return $this->actingAs($user ?? $this->admin())->get(route('members.index', $query));
    }

    /** @return list<int> */
    private function foundIds(TestResponse $response): array
    {
        return $response->viewData('members')->pluck('id')->all();
    }

    private function member(string $name, ?string $phone = null, array $attributes = []): Member
    {
        return Member::factory()->create(['name' => $name] + ($phone === null ? [] : ['phone' => $phone]) + $attributes);
    }

    public function test_the_page_lists_members_with_their_number_status_dues_and_latest_subscription(): void
    {
        $member = $this->member('سامر خليل', '0591112223');
        $plan = Plan::factory()->create();
        Subscription::factory()->for($member)->for($plan)->expired()->create();
        Subscription::factory()->for($member)->for($plan)->pending()->create();
        Payment::factory()->for($member)->create(['amount' => '10.10']);
        Payment::factory()->for($member)->create(['amount' => '20.25']);
        Payment::factory()->for($member)->paid()->create(['amount' => '99.00']);

        $this->search([])->assertOk()
            ->assertViewHas('members', fn ($members) => $members->total() === 1)
            ->assertSee(sprintf('#%06d', $member->id))
            ->assertSee('سامر خليل')
            ->assertSee('0591112223')
            ->assertSee('نشط')
            ->assertSee('30.35')
            ->assertSee('بانتظار الدفع') // the latest subscription, not the expired one
            ->assertSee(route('members.show', $member))
            ->assertDontSee($member->email);
    }

    public function test_full_and_partial_arabic_names_are_found(): void
    {
        $ahmad = $this->member('أحمد محمود علي');
        $this->member('سعيد ناصر');

        foreach (['أحمد محمود علي', 'أحمد', 'محمود', 'مود عل', 'علي'] as $text) {
            $this->assertSame([$ahmad->id], $this->foundIds($this->search(['q' => $text])), $text);
        }
    }

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function arabicVariants(): array
    {
        return [
            'hamza above, searched without' => ['أحمد', 'احمد'],
            'plain, searched with hamza' => ['احمد', 'أحمد'],
            'hamza below' => ['إسلام', 'اسلام'],
            'madda' => ['آمنة', 'امنه'],
            'wasla' => ['ٱبتسام', 'ابتسام'],
            'taa marbuta' => ['فاطمة', 'فاطمه'],
            'haa searched as taa marbuta' => ['طلحه', 'طلحة'],
            'alef maqsura' => ['مصطفى', 'مصطفي'],
            'yaa searched as alef maqsura' => ['مصطفي', 'مصطفى'],
            'waw hamza' => ['مؤمن', 'مومن'],
            'yaa hamza' => ['هانئ', 'هاني'],
            'stored harakat' => ['مُحَمَّد', 'محمد'],
            'searched harakat' => ['محمد', 'مُحَمَّد'],
            'stored tatweel' => ['محـــمود', 'محمود'],
            'searched tatweel' => ['محمود', 'محـمود'],
        ];
    }

    #[DataProvider('arabicVariants')]
    public function test_arabic_letter_variants_harakat_and_tatweel_match(string $stored, string $searched): void
    {
        $member = $this->member($stored.' التجريبي');
        $this->member('زيد');

        $this->assertSame([$member->id], $this->foundIds($this->search(['q' => $searched])));
    }

    public function test_english_names_are_found_whatever_the_letter_case(): void
    {
        $john = $this->member('John Smith');
        $this->member('Mary Jones');

        foreach (['john', 'JOHN', 'sMiTh', 'n Sm'] as $text) {
            $this->assertSame([$john->id], $this->foundIds($this->search(['q' => $text])), $text);
        }
    }

    public function test_phone_numbers_are_found_by_any_part_ignoring_spaces_and_dashes(): void
    {
        $dashed = $this->member('أ', '059-912 3456');
        $plain = $this->member('ب', '0599123456');
        $this->member('ج', '0567000000');

        foreach (['9123', '0599123456', '912-34', '91 23', '3456'] as $text) {
            $this->assertEqualsCanonicalizing([$dashed->id, $plain->id], $this->foundIds($this->search(['q' => $text])), $text);
        }
    }

    public function test_arabic_indic_and_persian_digits_search_the_phone(): void
    {
        $member = $this->member('أ', '0599123456');
        $storedArabic = $this->member('ب', '٠٥٦٧٧٧٨٨٨٩');

        $this->assertSame([$member->id], $this->foundIds($this->search(['q' => '٩١٢٣'])));
        $this->assertSame([$member->id], $this->foundIds($this->search(['q' => '۹۱۲۳'])));
        $this->assertSame([$storedArabic->id], $this->foundIds($this->search(['q' => '7778'])));
    }

    public function test_digits_also_find_the_exact_membership_number_and_exact_matches_come_first(): void
    {
        // Every phone in this test is fixed: random factory phones could
        // contain the searched digits and make the result depend on luck.
        // The fillers' phones are made of 0, 5 and 7 only and have no run
        // of 5 zeros, so they contain none of the strings searched below.
        $fillers = Member::factory()->count(3)->sequence(
            ['phone' => '0577777771'],
            ['phone' => '0577777772'],
            ['phone' => '0577777773'],
        )->create();
        $byPhone = $this->member('ي آخر الأبجدية', '0500000001');
        $contains = $this->member('ا أول الأبجدية', '0500000002');

        // A digit search also matches a member whose id equals the digits,
        // and ids depend on the driver (PostgreSQL sequences are not reset
        // between tests). So the searched part is chosen once the ids are
        // known: one that is no member's id.
        $ids = Member::pluck('id')->all();
        $part = collect(['123', '456', '689', '864'])->first(fn (string $p) => ! in_array((int) $p, $ids, true));
        $exactPhone = '0590000'.$part;
        $this->assertNotContains((int) $exactPhone, $ids);
        $byPhone->update(['phone' => $exactPhone]);
        $contains->update(['phone' => '059'.$part.'0000']);

        // Ids followed by 5 zeros: no phone here has 5 zeros in a row, and
        // no member has that id.
        $this->assertSame([], $this->foundIds($this->search(['q' => (string) $fillers[1]->id.'00000'])));

        // The exact phone of $byPhone: first, despite its name; no other
        // phone contains it.
        $this->assertSame([$byPhone->id], $this->foundIds($this->search(['q' => $exactPhone])));

        // Both phones contain the part and neither is exact, so by name.
        $this->assertSame([$contains->id, $byPhone->id], $this->foundIds($this->search(['q' => $part])));
    }

    public function test_a_member_whose_id_equals_the_digits_is_listed_first(): void
    {
        // Only these two members exist in this test, whatever the id is.
        $target = $this->member('ي ي', '0500000000');
        $digits = str_pad((string) $target->id, 3, '0', STR_PAD_LEFT);

        // The target's phone uses a digit that is not in $digits, so it can
        // only be found by its id; $other contains $digits in its phone.
        $unused = collect(range(0, 9))->map(fn (int $d) => (string) $d)->first(fn (string $d) => ! str_contains($digits, $d));
        $target->update(['phone' => str_repeat($unused, 10)]);
        $other = $this->member('ا ا', '05'.$digits.'99999');

        $this->assertSame([$target->id, $other->id], $this->foundIds($this->search(['q' => $digits])));
    }

    public function test_hash_and_m_forms_search_only_the_membership_number(): void
    {
        $member = $this->member('رقم عضوية');
        $this->member('هاتف يحتوي الرقم', '05900'.$member->id.'00');

        foreach (['#'.$member->id, sprintf('#%06d', $member->id), 'M-'.$member->id, 'm-'.$member->id] as $text) {
            $this->assertSame([$member->id], $this->foundIds($this->search(['q' => $text])), $text);
        }

        $this->search(['q' => '#999999'])->assertOk()
            ->assertViewHas('members', fn ($members) => $members->total() === 0)
            ->assertSee('لا توجد نتائج مطابقة');
    }

    public function test_no_results_show_a_clear_message_and_a_clear_button(): void
    {
        $this->member('أحمد');

        $this->search(['q' => 'غير موجود'])->assertOk()
            ->assertViewHas('members', fn ($members) => $members->total() === 0)
            ->assertSee('لا توجد نتائج مطابقة لـ «غير موجود»')
            ->assertSee('مسح البحث')
            ->assertSee('href="'.route('members.index').'"', false);
    }

    public function test_many_similar_results_are_paginated_in_a_stable_order_without_gaps_or_repeats(): void
    {
        // 20 members with exactly the same name and 15 more matching it:
        // the order falls back to the id, so pages are stable.
        Member::factory()->count(20)->create(['name' => 'محمد']);
        Member::factory()->count(15)->sequence(fn ($s) => ['name' => 'محمد '.chr(65 + $s->index)])->create();
        $this->member('سعيد');

        $admin = $this->admin();
        $seen = [];
        foreach ([1, 2, 3] as $page) {
            $response = $this->search(['q' => 'محمد', 'page' => $page], $admin)->assertOk();
            $ids = $this->foundIds($response);
            $this->assertCount($page < 3 ? MemberSearchService::PER_PAGE : 5, $ids);
            $seen = [...$seen, ...$ids];
        }

        $this->assertCount(35, $seen);
        $this->assertSame($seen, array_values(array_unique($seen)), 'No member is repeated across pages.');
        $this->assertEqualsCanonicalizing(Member::where('name', 'like', 'محمد%')->pluck('id')->all(), $seen);

        // Same name: by id.
        $sameName = Member::where('name', 'محمد')->orderBy('id')->pluck('id')->all();
        $this->assertSame($sameName, array_values(array_intersect($seen, $sameName)));

        // A second request gives the same page.
        $this->assertSame(array_slice($seen, 15, 15), $this->foundIds($this->search(['q' => 'محمد', 'page' => 2], $admin)));
    }

    public function test_page_links_keep_the_search_and_filters_and_a_new_search_starts_on_page_one(): void
    {
        Member::factory()->count(20)->create(['name' => 'خالد', 'status' => 'inactive']);

        $response = $this->search(['q' => 'خالد', 'status' => 'inactive', 'deleted' => '1'])->assertOk();
        $next = $response->viewData('members')->nextPageUrl();

        $this->assertStringContainsString('q=', $next);
        $this->assertStringContainsString('status=inactive', $next);
        $this->assertStringContainsString('deleted=1', $next);
        $this->assertStringContainsString('page=2', $next);
        $response->assertSee('صفحة 1 من 2');

        // The search form is a GET form with no page field.
        $response->assertSee('method="GET" action="'.route('members.index').'"', false);
        $response->assertDontSee('name="page"', false);
    }

    public function test_like_wildcards_and_backslashes_are_searched_literally(): void
    {
        $percent = $this->member('خصم 50% دائم');
        $this->member('خصم 500 دائم');
        $underscore = $this->member('a_b test');
        $this->member('axb test');
        $backslash = $this->member('c\\d test');
        $this->member('cd test');
        $bang = $this->member('wow! test');
        $this->member('wow test');

        $this->assertSame([$percent->id], $this->foundIds($this->search(['q' => '50%'])));
        $this->assertSame([], $this->foundIds($this->search(['q' => '%%'])));
        $this->assertSame([$underscore->id], $this->foundIds($this->search(['q' => 'a_b'])));
        $this->assertSame([], $this->foundIds($this->search(['q' => '__'])));
        $this->assertSame([$backslash->id], $this->foundIds($this->search(['q' => 'c\\d'])));
        $this->assertSame([$bang->id], $this->foundIds($this->search(['q' => 'wow!'])));
    }

    public function test_an_empty_search_lists_everyone(): void
    {
        Member::factory()->count(3)->create();

        $this->search(['q' => '   '])->assertOk()
            ->assertViewHas('members', fn ($members) => $members->total() === 3);
    }

    /**
     * @return array<string, array{0: array<string, string>, 1: string}>
     */
    public static function invalidSearches(): array
    {
        return [
            'one letter' => [['q' => 'أ'], 'أدخل حرفين على الأقل'],
            'one letter with harakah' => [['q' => 'بُ'], 'أدخل حرفين على الأقل'],
            'two digits' => [['q' => '12'], '3 أرقام على الأقل'],
            'too long' => [['q' => str_repeat('س', 101)], 'الحد الأقصى 100'],
            'bad status' => [['status' => 'deleted'], 'فلتر الحالة غير صالح'],
            'bad deleted flag' => [['deleted' => 'yes'], 'خيار عرض المحذوفين غير صالح'],
            'array text' => [['q' => ['x']], 'نص البحث غير صالح'],
        ];
    }

    #[DataProvider('invalidSearches')]
    public function test_invalid_searches_show_an_arabic_error_and_run_no_search(array $query, string $message): void
    {
        $this->member('أحمد');

        $this->search($query)->assertStatus(422)
            ->assertSee($message)
            ->assertViewHas('members', null);
    }

    public function test_a_100_character_search_is_accepted(): void
    {
        $this->search(['q' => str_repeat('س', 100)])->assertOk();
    }

    public function test_status_filters(): void
    {
        $active = $this->member('نشط بلا مستحقات');
        $inactive = $this->member('معطل', null, ['status' => 'inactive']);
        $withDues = $this->member('نشط عليه مستحقات');
        Payment::factory()->for($withDues)->create();
        $inactiveWithDues = $this->member('معطل عليه مستحقات', null, ['status' => 'inactive']);
        Payment::factory()->for($inactiveWithDues)->create();
        $paidOnly = $this->member('سدد كل شيء');
        Payment::factory()->for($paidOnly)->paid()->create();
        Payment::factory()->for($paidOnly)->create(['status' => 'cancelled', 'cancelled_at' => now()]);

        $this->assertEqualsCanonicalizing([$active->id, $withDues->id, $paidOnly->id], $this->foundIds($this->search(['status' => 'active'])));
        $this->assertEqualsCanonicalizing([$inactive->id, $inactiveWithDues->id], $this->foundIds($this->search(['status' => 'inactive'])));
        $this->assertEqualsCanonicalizing([$withDues->id, $inactiveWithDues->id], $this->foundIds($this->search(['status' => 'dues'])));
        $this->assertCount(5, $this->foundIds($this->search(['status' => 'all'])));

        // Filters combine with the text.
        $this->assertSame([$inactiveWithDues->id], $this->foundIds($this->search(['q' => 'معطل', 'status' => 'dues'])));

        // Inactive members are clearly marked.
        $this->search(['status' => 'inactive'])->assertSee('معطّل');
    }

    public function test_deleted_members_are_never_shown_to_cashiers(): void
    {
        $deleted = $this->member('مشترك محذوف');
        app(MemberService::class)->deleteMember($deleted);
        $cashier = $this->cashier();

        $this->search(['q' => 'محذوف'], $cashier)->assertOk()
            ->assertViewHas('members', fn ($members) => $members->total() === 0)
            ->assertDontSee('عرض المحذوفين');
        $this->search(['q' => '#'.$deleted->id], $cashier)->assertOk()
            ->assertViewHas('members', fn ($members) => $members->total() === 0);

        // Asking for them anyway is refused by the server.
        $this->search(['q' => 'محذوف', 'deleted' => '1'], $cashier)->assertForbidden();
    }

    public function test_admins_see_deleted_members_only_when_they_ask_and_marked_as_deleted(): void
    {
        $kept = $this->member('مشترك باقٍ');
        $deleted = $this->member('مشترك محذوف');
        app(MemberService::class)->deleteMember($deleted);
        $admin = $this->admin();

        $this->search(['q' => 'مشترك'], $admin)->assertOk()
            ->assertSee('عرض المحذوفين');
        $this->assertSame([$kept->id], $this->foundIds($this->search(['q' => 'مشترك'], $admin)));

        $response = $this->search(['q' => 'مشترك', 'deleted' => '1'], $admin)->assertOk();
        $this->assertEqualsCanonicalizing([$kept->id, $deleted->id], $this->foundIds($response));
        $response->assertSee('محذوف</span>', false)
            ->assertSee(route('members.show', $deleted));
    }

    public function test_the_search_text_is_escaped_in_the_page(): void
    {
        $this->search(['q' => '<script>alert(1)</script>'])->assertOk()
            ->assertDontSee('<script>alert(1)</script>', false)
            ->assertSee('&lt;script&gt;alert(1)&lt;/script&gt;', false);

        $this->search(['q' => '"><img src=x onerror=alert(1)>'])->assertOk()
            ->assertDontSee('"><img src=x onerror=alert(1)>', false);
    }

    public function test_sql_in_the_search_text_is_only_data(): void
    {
        $member = $this->member("O'Brien");

        $this->assertSame([$member->id], $this->foundIds($this->search(['q' => "o'bri"])));
        $this->assertSame([], $this->foundIds($this->search(['q' => "' OR 1=1 --"])));
        $this->assertSame(1, Member::count());
    }

    public function test_the_search_text_is_not_logged(): void
    {
        Log::spy();

        $this->search(['q' => '0599123456']);
        $this->search(['q' => 'أحمد']);

        Log::shouldNotHaveReceived('info');
        Log::shouldNotHaveReceived('debug');
        Log::shouldNotHaveReceived('warning');
        Log::shouldNotHaveReceived('error');
    }

    public function test_query_count_does_not_grow_with_the_number_of_members(): void
    {
        $admin = $this->admin();
        $plan = Plan::factory()->create();
        $seed = function (int $count) use ($plan): void {
            Member::factory()->count($count)->create(['name' => 'متكرر'])->each(function (Member $member) use ($plan) {
                $subscription = Subscription::factory()->for($member)->for($plan)->create();
                Payment::factory()->for($member)->for($subscription)->create();
                Payment::factory()->for($member)->for($subscription)->paid()->create();
            });
        };
        $count = fn (array $query): int => $this->countQueries(fn () => $this->actingAs($admin)->get(route('members.index', $query))->assertOk());

        $seed(2);
        $few = [$count([]), $count(['q' => 'متكرر', 'status' => 'dues'])];
        $seed(40);
        $many = [$count([]), $count(['q' => 'متكرر', 'status' => 'dues'])];

        $this->assertSame($few, $many);
        $this->assertLessThanOrEqual(6, max($many), 'Session, user, COUNT and one SELECT.');
    }

    public function test_guests_are_sent_to_login(): void
    {
        $this->get(route('members.index'))->assertRedirect(route('login'));
        $this->get(route('members.index', ['q' => 'أحمد']))->assertRedirect(route('login'));
    }

    public function test_deactivated_accounts_are_signed_out(): void
    {
        $this->actingAs(User::factory()->cashier()->inactive()->create())
            ->get(route('members.index'))
            ->assertRedirect(route('login'));
    }

    public function test_accounts_that_must_change_their_password_are_sent_to_do_it(): void
    {
        $user = User::factory()->cashier()->create();
        $user->forceFill(['must_change_password' => true])->save();

        $this->actingAs($user)->get(route('members.index'))
            ->assertRedirect(route('account.password.edit'));
    }

    public function test_cashiers_and_admins_can_search(): void
    {
        $member = $this->member('مشترك');

        $this->assertSame([$member->id], $this->foundIds($this->search(['q' => 'مشترك'], $this->cashier())));
        $this->assertSame([$member->id], $this->foundIds($this->search(['q' => 'مشترك'], $this->admin())));
    }

    /**
     * Records the dashboard link and keeps the dashboard's own query
     * budget (DashboardTest checks the count itself).
     */
    public function test_the_dashboard_links_to_the_search_page(): void
    {
        $this->actingAs($this->cashier())->get('/')->assertOk()
            ->assertSee(route('members.index'))
            ->assertSee('البحث عن المشتركين');
    }

    private function countQueries(callable $request): int
    {
        DB::flushQueryLog();
        DB::enableQueryLog();
        try {
            $request();

            return count(DB::getQueryLog());
        } finally {
            DB::disableQueryLog();
            DB::flushQueryLog();
        }
    }
}
