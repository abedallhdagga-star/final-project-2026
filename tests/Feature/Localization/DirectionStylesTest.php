<?php

namespace Tests\Feature\Localization;

use App\Models\Member;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

/**
 * Phase E-2: layout CSS uses logical properties, so it follows the page
 * direction; phone, membership number and email cells isolate their LTR
 * value with <bdi dir="ltr"> instead of forcing the cell; stored names and
 * notes are isolated with <bdi>; name and notes fields are dir="auto".
 */
class DirectionStylesTest extends TestCase
{
    use RefreshDatabase;

    /** @return array<string, string> view path => contents */
    private function views(): array
    {
        $views = [];
        foreach (File::allFiles(resource_path('views')) as $file) {
            if ($file->getFilename() !== 'welcome.blade.php') {
                $views[$file->getRelativePathname()] = $file->getContents();
            }
        }

        return $views;
    }

    public function test_no_view_forces_a_physical_side_for_layout(): void
    {
        foreach ($this->views() as $path => $view) {
            $this->assertStringNotContainsString('margin-left', $view, $path);
            $this->assertStringNotContainsString('padding-left', $view, $path);
            $this->assertStringNotContainsString('style="text-align', $view, $path);
            $this->assertStringNotContainsString('style="direction', $view, $path);
            $this->assertDoesNotMatchRegularExpression('/<td dir="ltr"/', $view, $path);
        }
    }

    public function test_table_cells_start_at_the_page_start_side(): void
    {
        foreach (['partials/styles.blade.php', 'cash-closing/partials/styles.blade.php'] as $path) {
            $css = file_get_contents(resource_path("views/{$path}"));

            $this->assertStringContainsString('th, td { padding: 12px 14px; border-bottom: 1px solid var(--border); text-align: start;', $css, $path);
            $this->assertStringContainsString('.row-edit { display: inline-block; margin-inline-end: 4px;', $css, $path);
            $this->assertStringContainsString('.inline-form { display: inline-block; margin-inline-end: 4px; }', $css, $path);
            $this->assertStringContainsString('input[dir="auto"], textarea[dir="auto"] { direction: inherit; unicode-bidi: plaintext; }', $css, $path);
        }

        $receipt = file_get_contents(resource_path('views/receipts/layout.blade.php'));
        $this->assertStringContainsString('.receipt th, .receipt td { text-align: start;', $receipt);
        $this->assertStringContainsString('width: 42%; padding-inline-end: 8px; }', $receipt);
    }

    public function test_number_columns_are_left_in_arabic_and_right_in_english(): void
    {
        foreach (['reports.blade.php', 'cash-closing/partials/styles.blade.php'] as $path) {
            $css = file_get_contents(resource_path("views/{$path}"));

            $this->assertStringContainsString('td.num, th.num { text-align: left; direction: ltr; font-variant-numeric: tabular-nums; }', $css, $path);
            $this->assertStringContainsString('[dir="ltr"] td.num, [dir="ltr"] th.num { text-align: right; }', $css, $path);
        }
    }

    public function test_phone_number_and_email_cells_isolate_an_ltr_value(): void
    {
        $views = $this->views();
        $cells = [
            'members/index.blade.php' => 2,
            'members/show.blade.php' => 3,
            'subscription-alerts/index.blade.php' => 4,
            'staff.blade.php' => 1,
            'dashboard.blade.php' => 1,
        ];

        foreach ($cells as $path => $count) {
            $this->assertSame($count, substr_count($views[$path], '<td><bdi dir="ltr">{{'), $path);
        }
    }

    public function test_pages_render_isolated_data_and_auto_direction_fields(): void
    {
        $admin = User::factory()->admin()->create(['name' => 'Admin (EN)']);
        $member = Member::factory()->create(['name' => 'John Smith', 'phone' => '+970 599 000 111', 'email' => 'john@example.test']);

        $this->actingAs($admin)->get(route('members.index', ['q' => 'John']))->assertOk()
            ->assertSee('<td><bdi dir="ltr">'.$member->membershipNumber().'</bdi></td>', false)
            ->assertSee('<td><bdi dir="ltr">+970 599 000 111</bdi></td>', false)
            ->assertSee('<bdi>John Smith</bdi>', false)
            ->assertSee('<span><bdi>Admin (EN)</bdi></span>', false)
            ->assertSee('name="q" dir="auto"', false);

        $this->actingAs($admin)->get(route('members.show', $member))->assertOk()
            ->assertSee('<td><bdi dir="ltr">john@example.test</bdi></td>', false);

        $this->actingAs($admin)->get(route('dashboard'))->assertOk()
            ->assertSee('<input type="text" name="name" dir="auto"', false)
            ->assertSee('<textarea name="description" dir="auto"', false);
    }

    public function test_the_arabic_page_keeps_its_direction(): void
    {
        $admin = User::factory()->admin()->create();

        $this->actingAs($admin)->get(route('dashboard'))->assertOk()
            ->assertSee('<html lang="ar" dir="rtl">', false);
    }
}
