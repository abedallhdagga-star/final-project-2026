<?php

namespace Tests\Feature\Localization;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Phase E-1: the CSS rules that five pages each had a copy of now live in
 * resources/views/partials/styles.blade.php, included once in each page's
 * own <style> block before its page-only rules.
 */
class SharedStylesTest extends TestCase
{
    use RefreshDatabase;

    private const PAGES = ['dashboard', 'staff', 'reports', 'account/password', 'discounts/index'];

    public function test_the_five_pages_include_the_shared_rules_instead_of_a_copy(): void
    {
        foreach (self::PAGES as $page) {
            $view = file_get_contents(resource_path("views/{$page}.blade.php"));

            $this->assertSame(1, substr_count($view, "@include('partials.styles')"), $page);
            $this->assertStringNotContainsString('--bg: #fbfcfe;', $view, $page);
        }
    }

    public function test_each_page_renders_the_shared_rules_once_inside_its_style_block(): void
    {
        $admin = User::factory()->admin()->create();
        $shared = trim(preg_replace('/\{\{--.*?--\}\}/s', '', file_get_contents(resource_path('views/partials/styles.blade.php'))));

        foreach (['dashboard', 'staff.index', 'reports.index', 'account.password.edit', 'discounts.index'] as $route) {
            $html = $this->actingAs($admin)->get(route($route))->assertOk()->getContent();

            $this->assertSame(1, substr_count($html, $shared), $route);
            $this->assertSame(1, substr_count($html, '<style>'), $route);
            $this->assertMatchesRegularExpression('/<style>\s*'.preg_quote(substr($shared, 0, 40), '/').'/', $html, $route);
        }
    }
}
