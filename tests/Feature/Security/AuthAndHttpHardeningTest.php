<?php

use App\Enums\SchoolRole;
use App\Http\Middleware\SecurityHeaders;
use App\Http\Responses\PasswordResetLinkResponse;
use App\Models\User;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Http\Request;
use Illuminate\Session\TokenMismatchException;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;

/*
| Phase 15: account security and HTTP hardening that earlier phases did not test directly: session fixation, account
| enumeration through password reset, limits on the password reset forms, CSRF protection (which Laravel switches off
| while tests run, so it is exercised here with that switch removed), session cookie settings and security headers.
*/

it('gives a new session id on sign-in, so a session id planted before sign-in is worthless', function () {
    $user = User::factory()->create();

    $this->get('/login')->assertOk();
    $before = session()->getId();
    session()->put('planted', 'by someone else');

    $this->post('/login', ['email' => $user->email, 'password' => 'password'])->assertRedirect();

    $this->assertAuthenticatedAs($user);
    expect(session()->getId())->not->toBe($before);

    // Signing out throws the whole session away, including the CSRF token.
    $token = session()->token();
    $this->post('/logout')->assertRedirect();
    $this->assertGuest();
    expect(session()->token())->not->toBe($token)->and(session()->has('planted'))->toBeFalse();
});

it('answers a password reset request the same way whether or not the address has an account', function () {
    Notification::fake();
    $user = User::factory()->create(['email' => 'ama@example.test']);

    $known = $this->from('/forgot-password')->post('/forgot-password', ['email' => 'ama@example.test']);
    $unknown = $this->from('/forgot-password')->post('/forgot-password', ['email' => 'nobody@example.test']);
    // A second request for the same account within the broker's minute used to answer "Please wait before retrying".
    $again = $this->from('/forgot-password')->post('/forgot-password', ['email' => 'ama@example.test']);

    foreach ([$known, $unknown, $again] as $response) {
        $response->assertRedirect('/forgot-password')->assertSessionHasNoErrors()->assertSessionHas('status', PasswordResetLinkResponse::MESSAGE);
    }

    // The link still goes only to the real account, once.
    Notification::assertSentToTimes($user, ResetPassword::class, 1);
    Notification::assertCount(1);

    // The JSON answer is the same too.
    $this->postJson('/forgot-password', ['email' => 'nobody@example.test'])->assertOk()->assertExactJson(['message' => PasswordResetLinkResponse::MESSAGE]);
});

it('limits password reset requests and new-password submissions from one address', function () {
    Notification::fake();

    foreach (range(1, 5) as $i) {
        $this->post('/forgot-password', ['email' => "person{$i}@example.test"])->assertRedirect();
    }

    $this->post('/forgot-password', ['email' => 'person6@example.test'])->assertStatus(429);

    $user = User::factory()->create();

    foreach (range(1, 5) as $_) {
        $this->post('/reset-password', ['token' => 'guess', 'email' => $user->email, 'password' => 'NewPassword123!', 'password_confirmation' => 'NewPassword123!']);
    }

    $this->post('/reset-password', ['token' => 'guess', 'email' => $user->email, 'password' => 'NewPassword123!', 'password_confirmation' => 'NewPassword123!'])->assertStatus(429);
    expect(Password::broker()->getRepository()->recentlyCreatedToken($user))->toBeFalse();
});

it('refuses a form submission without the session\'s CSRF token (with the test-time bypass removed)', function () {
    $middleware = new class(app(), app('encrypter')) extends PreventRequestForgery
    {
        protected function runningUnitTests()
        {
            return false;
        }
    };
    $session = app('session')->driver();
    $session->start();
    $request = fn (array $data, array $headers = []) => tap(Request::create('http://brightfuture.platform.test/school/students', 'POST', $data, [], [], array_merge(['HTTP_HOST' => 'brightfuture.platform.test'], $headers)), fn ($r) => $r->setLaravelSession($session));

    expect(fn () => $middleware->handle($request(['first_name' => 'Ama']), fn () => response('stored')))->toThrow(TokenMismatchException::class)
        ->and(fn () => $middleware->handle($request(['_token' => 'forged']), fn () => response('stored')))->toThrow(TokenMismatchException::class)
        // A request from another site (a school's sibling subdomain counts as another site here) is not trusted either.
        ->and(fn () => $middleware->handle($request([], ['HTTP_SEC_FETCH_SITE' => 'same-site']), fn () => response('stored')))->toThrow(TokenMismatchException::class)
        ->and($middleware->handle($request(['_token' => $session->token()]), fn () => response('stored'))->getContent())->toBe('stored')
        ->and($middleware->handle($request([], ['HTTP_SEC_FETCH_SITE' => 'same-origin']), fn () => response('stored'))->getContent())->toBe('stored');

    // And it is part of every web route (checked route by route in RouteAuthorizationInventoryTest).
    expect(app(Kernel::class)->getMiddlewareGroups()['web'])->toContain(PreventRequestForgery::class);
});

it('keeps the session cookie away from scripts and other sites', function () {
    $config = require config_path('session.php');

    expect($config['http_only'])->toBeTrue()
        ->and($config['same_site'])->toBe('lax')
        // Host-only cookie: one school's session never reaches another school's subdomain.
        ->and(config('session.domain'))->toBeEmpty();

    $user = User::factory()->create();
    $cookie = collect($this->post('/login', ['email' => $user->email, 'password' => 'password'])->headers->getCookies())
        ->first(fn ($c) => $c->getName() === config('session.cookie'));

    expect($cookie)->not->toBeNull()->and($cookie->isHttpOnly())->toBeTrue()->and($cookie->getSameSite())->toBe('lax')->and($cookie->getDomain())->toBeEmpty();
});

it('sends the security headers on pages, errors and downloads, and HSTS only over HTTPS', function () {
    $f = peopleSchools();
    $owner = schoolManager($f['bright'], SchoolRole::Proprietor);

    $responses = [
        'sign-in page' => $this->get('/login'),
        'school page' => $this->actingAs($owner)->get(BRIGHT_SCHOOL.'/students'),
        'refused page' => $this->actingAs($owner)->get('http://admin.platform.test/platform'),
        'download' => $this->actingAs($owner)->get(BRIGHT_SCHOOL.'/students/export?format=csv'),
    ];

    foreach ($responses as $name => $response) {
        foreach (SecurityHeaders::HEADERS as $header => $value) {
            expect($response->headers->get($header))->toBe($value, "{$name}: {$header}");
        }

        expect($response->headers->has('Strict-Transport-Security'))->toBeFalse("{$name} over HTTP");
    }

    expect($responses['refused page']->status())->toBe(403);

    $secure = $this->get('https://admin.platform.test/login');
    expect($secure->headers->get('Strict-Transport-Security'))->toBe(SecurityHeaders::HSTS);
});
