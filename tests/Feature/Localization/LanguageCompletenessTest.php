<?php

namespace Tests\Feature\Localization;

use App\Models\Member;
use App\Models\Payment;
use App\Models\Plan;
use App\Models\Subscription;
use App\Models\User;
use FilesystemIterator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use Tests\TestCase;

/**
 * Phase E-9 (final audit): no interface text is left hard-coded in Arabic,
 * both languages use the same placeholders, and the language changes
 * neither the number of queries nor what an account may open.
 */
class LanguageCompletenessTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Arabic text that may stay in the code, with the reason. Anything else
     * in Arabic belongs in lang/ar and lang/en.
     *
     * @var array<string, list<string>> file => allowed Arabic strings
     */
    private const ALLOWED_IN_APP = [
        // The letters that Arabic name search folds (data, not interface text).
        'app/Support/SearchText.php' => ['أ', 'إ', 'آ', 'ٱ', 'ا', 'ة', 'ه', 'ى', 'ي', 'ؤ', 'و', 'ئ'],
        // Each language's own name on the language switch.
        'app/Support/Locale.php' => ['العربية'],
        // Stored on the invoice when it is issued; stored text is never translated.
        'app/Services/SubscriptionService.php' => ['رسوم اشتراك: ', 'تجديد اشتراك: '],
        // Receipts, currency and time zone names: phase E-8, skipped by the owner's decision.
        'app/Support/Currency.php' => ['شيكل'],
        'app/Support/BusinessDay.php' => ['فلسطين', 'القاهرة'],
        'app/Http/Controllers/ReportController.php' => ['نقداً', 'بطاقة', 'تحويل بنكي', 'بدون طريقة دفع'],
    ];

    /** Views that keep their Arabic text (receipts: phase E-8, skipped). */
    private const ALLOWED_VIEW_DIRS = ['resources/views/receipts/'];

    private const ARABIC = '/\p{Arabic}/u';

    /** @return iterable<string> relative paths of the files under $dir ending with $suffix */
    private function files(string $dir, string $suffix): iterable
    {
        $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(base_path($dir), FilesystemIterator::SKIP_DOTS));
        foreach ($it as $file) {
            if (str_ends_with($file->getPathname(), $suffix)) {
                yield str_replace(base_path().DIRECTORY_SEPARATOR, '', $file->getPathname());
            }
        }
    }

    public function test_no_arabic_interface_text_is_left_in_the_php_code(): void
    {
        $found = [];
        foreach ($this->files('app', '.php') as $path) {
            foreach (token_get_all(file_get_contents(base_path($path))) as $token) {
                // Comments are not interface text; only string literals count.
                if (! is_array($token) || ! in_array($token[0], [T_CONSTANT_ENCAPSED_STRING, T_ENCAPSED_AND_WHITESPACE], true)) {
                    continue;
                }
                if (! preg_match(self::ARABIC, $token[1])) {
                    continue;
                }
                $value = trim($token[1], '\'"');
                if (! in_array($value, self::ALLOWED_IN_APP[$path] ?? [], true)) {
                    $found[] = "{$path}:{$token[2]} {$value}";
                }
            }
        }

        $this->assertSame([], $found, 'Arabic text in app/ must move to lang/ar and lang/en.');
    }

    public function test_no_arabic_interface_text_is_left_in_the_views(): void
    {
        $found = [];
        foreach ($this->files('resources/views', '.blade.php') as $path) {
            if (str_starts_with($path, self::ALLOWED_VIEW_DIRS[0])) {
                continue;
            }
            // Blade comments are not rendered.
            $source = preg_replace('/\{\{--.*?--\}\}/s', '', file_get_contents(base_path($path)));
            foreach (explode("\n", $source) as $i => $line) {
                if (preg_match(self::ARABIC, $line)) {
                    $found[] = $path.':'.($i + 1).' '.trim($line);
                }
            }
        }

        $this->assertSame([], $found, 'Arabic text in views must move to lang/ar and lang/en.');
    }

    public function test_the_allow_list_has_no_stale_entries(): void
    {
        foreach (self::ALLOWED_IN_APP as $path => $values) {
            $this->assertFileExists(base_path($path));
            $source = file_get_contents(base_path($path));
            foreach ($values as $value) {
                $this->assertStringContainsString($value, $source, $path);
            }
        }
    }

    public function test_both_languages_use_the_same_placeholders(): void
    {
        $flatten = function (array $items, string $prefix = '') use (&$flatten): array {
            $out = [];
            foreach ($items as $key => $value) {
                $out += is_array($value) ? $flatten($value, "{$prefix}{$key}.") : ["{$prefix}{$key}" => $value];
            }

            return $out;
        };
        $placeholders = function (string $text): array {
            preg_match_all('/:[a-z_]+/', $text, $m);
            $names = array_values(array_unique($m[0]));
            sort($names);

            return $names;
        };

        $checked = 0;
        foreach (glob(lang_path('ar').'/*.php') as $file) {
            $name = basename($file);
            $ar = $flatten(require $file);
            $en = $flatten(require lang_path('en/'.$name));
            foreach ($ar as $key => $text) {
                $this->assertSame($placeholders($text), $placeholders($en[$key] ?? ''), "{$name}: {$key}");
                $this->assertNotSame('', trim($text), "ar {$name}: {$key}");
                $this->assertNotSame('', trim($en[$key] ?? ''), "en {$name}: {$key}");
                $checked++;
            }
        }
        $this->assertGreaterThan(500, $checked);
    }

    public function test_an_unsupported_language_is_refused_in_the_current_language(): void
    {
        $user = User::factory()->cashier()->create();

        $this->actingAs($user)->post(route('locale.update'), ['locale' => 'fr'])
            ->assertSessionHasErrors(['locale' => 'اللغة المحددة غير مدعومة.']);

        $user->forceFill(['locale' => 'en'])->save();
        $this->actingAs($user->fresh())->post(route('locale.update'), ['locale' => 'fr'])
            ->assertSessionHasErrors(['locale' => 'The selected language is not supported.']);
        $this->assertSame('en', $user->fresh()->locale);
    }

    /** Some data on every page, so a translated label in a loop would show up as extra queries. */
    private function seedData(): Member
    {
        $plan = Plan::factory()->create(['name' => 'Gold plan']);
        $members = Member::factory()->count(3)->create();
        foreach ($members as $member) {
            $subscription = Subscription::factory()->create(['member_id' => $member->id, 'plan_id' => $plan->id]);
            Payment::factory()->paid('cash')->create(['member_id' => $member->id, 'subscription_id' => $subscription->id, 'paid_at' => now()->subDay()]);
            Payment::factory()->create(['member_id' => $member->id]);
        }

        return $members->first();
    }

    private function queriesFor(User $user, string $locale, string $url): int
    {
        $user->forceFill(['locale' => $locale])->save();
        $user = $user->fresh();
        $this->flushSession();
        $this->actingAs($user);

        $count = 0;
        DB::listen(function () use (&$count) {
            $count++;
        });
        $html = $this->get($url)->assertOk()->getContent();
        $this->assertStringContainsString('<html lang="'.$locale.'"', $html);

        return $count;
    }

    public function test_english_pages_run_the_same_number_of_queries_as_arabic(): void
    {
        $member = $this->seedData();
        $admin = User::factory()->admin()->create();

        foreach (['/', '/members', '/members?q=059', '/members/'.$member->id, '/reports', '/subscription-alerts', '/staff', '/discounts', '/cash-closings'] as $url) {
            $ar = $this->queriesFor($admin, 'ar', $url);
            $en = $this->queriesFor($admin, 'en', $url);
            $this->assertSame($ar, $en, $url);
        }
    }

    public static function languages(): array
    {
        return ['Arabic' => ['ar'], 'English' => ['en']];
    }

    #[DataProvider('languages')]
    public function test_the_language_does_not_change_what_an_account_may_open(string $locale): void
    {
        $cashier = User::factory()->cashier()->create();
        $cashier->forceFill(['locale' => $locale])->save();
        $this->actingAs($cashier->fresh());

        foreach (['/', '/members', '/subscription-alerts', '/cash-closing', '/account/password'] as $url) {
            $this->get($url)->assertOk();
        }
        foreach (['/reports', '/reports/export', '/staff', '/discounts', '/cash-closings'] as $url) {
            $this->get($url)->assertForbidden();
        }
        $this->post('/plans', ['name' => 'X', 'price' => 10, 'duration_days' => 30, 'max_freeze_days' => 0])->assertForbidden();

        $admin = User::factory()->admin()->create();
        $admin->forceFill(['locale' => $locale])->save();
        $this->flushSession();
        $this->actingAs($admin->fresh());
        foreach (['/', '/reports', '/staff', '/discounts', '/cash-closings'] as $url) {
            $this->get($url)->assertOk();
        }
    }
}
