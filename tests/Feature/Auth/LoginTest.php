<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class LoginTest extends TestCase
{
    use RefreshDatabase;

    public function test_staff_can_log_in_and_reach_the_dashboard(): void
    {
        $user = User::factory()->create(['email' => 'cashier@example.com']);

        $this->post(route('login.store'), ['email' => 'cashier@example.com', 'password' => 'password'])
            ->assertRedirect(route('dashboard'));

        $this->assertAuthenticatedAs($user);
        $this->get('/')->assertOk()->assertSee('كاشير');
    }

    public function test_wrong_password_is_rejected_with_a_generic_message(): void
    {
        User::factory()->create(['email' => 'cashier@example.com']);

        $this->from(route('login'))
            ->post(route('login.store'), ['email' => 'cashier@example.com', 'password' => 'wrong-password'])
            ->assertRedirect(route('login'))
            ->assertSessionHasErrors(['email' => 'البريد الإلكتروني أو كلمة المرور غير صحيحة.']);

        // Unknown email gets exactly the same message (no account enumeration).
        $this->from(route('login'))
            ->post(route('login.store'), ['email' => 'nobody@example.com', 'password' => 'whatever'])
            ->assertSessionHasErrors(['email' => 'البريد الإلكتروني أو كلمة المرور غير صحيحة.']);

        $this->assertGuest();
    }

    public function test_login_is_throttled_after_five_failed_attempts(): void
    {
        User::factory()->create(['email' => 'cashier@example.com']);

        for ($i = 0; $i < 5; $i++) {
            $this->post(route('login.store'), ['email' => 'cashier@example.com', 'password' => 'wrong']);
        }

        // Even the correct password is refused while locked out.
        $this->post(route('login.store'), ['email' => 'cashier@example.com', 'password' => 'password'])
            ->assertSessionHasErrors('email');
        $this->assertStringContainsString('محاولات دخول كثيرة', session('errors')->first('email'));
        $this->assertGuest();
    }

    public function test_logout_ends_the_session(): void
    {
        $this->actingAs(User::factory()->create())
            ->post(route('logout'))
            ->assertRedirect(route('login'));

        $this->assertGuest();
        $this->get('/')->assertRedirect(route('login'));
    }

    public function test_logged_in_user_visiting_login_is_sent_to_dashboard(): void
    {
        $this->actingAs(User::factory()->create())
            ->get(route('login'))
            ->assertRedirect(route('dashboard'));
    }
}
