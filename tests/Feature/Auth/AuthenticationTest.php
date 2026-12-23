<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class AuthenticationTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_login_page_renders(): void
    {
        $this->get('/login')->assertOk()->assertInertia(fn (Assert $page) => $page->component('auth/login'));
    }

    public function test_users_can_log_in_and_land_on_the_platform_dashboard(): void
    {
        $user = User::factory()->create();

        $this->post('/login', ['email' => $user->email, 'password' => 'password'])->assertRedirect('/platform');
        $this->assertAuthenticatedAs($user);
    }

    public function test_invalid_credentials_are_rejected(): void
    {
        $user = User::factory()->create();

        $this->from('/login')->post('/login', ['email' => $user->email, 'password' => 'wrong-password'])
            ->assertRedirect('/login')
            ->assertSessionHasErrors('email');
        $this->assertGuest();
    }

    public function test_users_can_log_out(): void
    {
        $this->actingAs(User::factory()->create())->post('/logout');

        $this->assertGuest();
    }

    public function test_only_school_registration_is_public(): void
    {
        // Fortify's account registration stays off; /register is the Phase 8 school registration, which creates
        // nothing until the emailed confirmation link is opened.
        $this->get('/register')->assertOk()->assertInertia(fn (Assert $page) => $page->component('register/index'));
        $this->post('/register', ['email' => 'someone@example.test', 'password' => 'a-strong-password', 'password_confirmation' => 'a-strong-password'])
            ->assertSessionHasErrors('name');
        $this->assertDatabaseMissing('users', ['email' => 'someone@example.test']);
    }

    public function test_password_reset_links_can_be_requested_and_used(): void
    {
        Notification::fake();
        $user = User::factory()->create();

        $this->post('/forgot-password', ['email' => $user->email])->assertSessionHas('status');
        Notification::assertSentTo($user, ResetPassword::class);

        $token = Password::createToken($user);
        $this->get("/reset-password/{$token}?email={$user->email}")
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('auth/reset-password')->where('token', $token));

        $this->post('/reset-password', [
            'token' => $token,
            'email' => $user->email,
            'password' => 'a-new-password',
            'password_confirmation' => 'a-new-password',
        ])->assertRedirect('/login');

        $this->assertTrue(Hash::check('a-new-password', $user->fresh()->password));
    }

    public function test_a_login_on_a_school_domain_lands_on_the_school_dashboard(): void
    {
        $school = \App\Models\Platform\School::factory()->active()->create();
        \App\Models\Platform\SchoolDomain::factory()->for($school)->primary()->create([
            'domain' => 'brightfuture.platform.test',
            'verification_status' => \App\Enums\DomainVerificationStatus::Verified,
        ]);
        $user = User::factory()->create();

        $this->post('http://brightfuture.platform.test/login', ['email' => $user->email, 'password' => 'password'])
            ->assertRedirect('/school');
    }
}
