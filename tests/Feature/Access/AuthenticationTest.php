<?php

use App\Models\User;
use Illuminate\Support\Facades\RateLimiter;

it('lets an active account sign in and records the login time', function () {
    $user = User::factory()->create();

    $this->post('/login', ['email' => $user->email, 'password' => 'password'])->assertRedirect();

    $this->assertAuthenticatedAs($user);
    expect($user->fresh()->last_login_at)->not->toBeNull();
});

it('rejects wrong credentials without saying whether the account exists', function () {
    $user = User::factory()->create();

    $this->from('/login')->post('/login', ['email' => $user->email, 'password' => 'wrong'])->assertSessionHasErrors('email');
    $wrongPassword = session('errors')->first('email');

    $this->from('/login')->post('/login', ['email' => 'nobody@example.test', 'password' => 'wrong'])->assertSessionHasErrors('email');

    expect(session('errors')->first('email'))->toBe($wrongPassword);
    $this->assertGuest();
});

it('denies sign in to a suspended global account, even with the right password', function () {
    $user = User::factory()->suspended()->create();

    $this->from('/login')->post('/login', ['email' => $user->email, 'password' => 'password'])->assertSessionHasErrors('email');

    $this->assertGuest();
});

it('signs out an account that is suspended during a session', function () {
    seedAccessControl();
    $user = makePlatformUser();
    $this->actingAs($user)->get('/platform')->assertOk();

    $user->forceFill(['status' => 'suspended'])->save();

    $this->actingAs($user->fresh())->get('/platform')->assertRedirectContains('/login');
    $this->assertGuest();
});

it('logs out and invalidates the session', function () {
    $user = User::factory()->create();
    $this->actingAs($user);
    $token = session()->getId();

    $this->post('/logout')->assertRedirect();

    $this->assertGuest();
    expect(session()->getId())->not->toBe($token);
});

it('throttles repeated failed sign-ins', function () {
    $user = User::factory()->create();
    RateLimiter::clear(strtolower($user->email).'|127.0.0.1');

    foreach (range(1, 5) as $_) {
        $this->post('/login', ['email' => $user->email, 'password' => 'wrong']);
    }

    $this->post('/login', ['email' => $user->email, 'password' => 'password'])->assertStatus(429);
    $this->assertGuest();
});

it('keeps password reset working', function () {
    Notification::fake();
    $user = User::factory()->create();

    $this->post('/forgot-password', ['email' => $user->email])->assertSessionHas('status');

    Notification::assertSentTo($user, Illuminate\Auth\Notifications\ResetPassword::class);
});
