<?php

namespace Tests\Feature;

use App\Enums\DomainVerificationStatus;
use App\Enums\SchoolRole;
use App\Models\Platform\School;
use App\Models\Platform\SchoolDomain;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class FoundationTest extends TestCase
{
    use RefreshDatabase;

    private School $school;

    public function test_the_welcome_page_renders_through_inertia(): void
    {
        $this->get('/')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->component('welcome')
            ->where('auth.user', null)
            ->has('name'));
    }

    public function test_the_health_endpoints_respond(): void
    {
        $this->get('/up')->assertOk();
        $this->getJson('/health')->assertOk()->assertExactJson(['status' => 'ok', 'database' => 'ok']);
    }

    private function schoolHost(): string
    {
        $school = School::factory()->active()->create(['slug' => 'brightfuture']);
        SchoolDomain::factory()->for($school)->primary()->create([
            'domain' => 'brightfuture.platform.test',
            'verification_status' => DomainVerificationStatus::Verified,
        ]);

        seedAccessControl();
        $this->school = $school;

        return 'http://brightfuture.platform.test';
    }

    public function test_guests_are_redirected_to_login_from_every_workspace(): void
    {
        $this->get('/platform')->assertRedirect('/login');

        $host = $this->schoolHost();
        $this->get("{$host}/school")->assertRedirect("{$host}/login");
        $this->get("{$host}/portal")->assertRedirect("{$host}/login");
    }

    public function test_authenticated_users_can_open_each_workspace_layout(): void
    {
        $user = makePlatformUser();
        $host = $this->schoolHost();
        joinSchool($user, $this->school, SchoolRole::Headteacher);
        $this->actingAs($user);

        $this->get('/platform')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->component('platform/dashboard')
            ->where('auth.user.email', fn (string $email) => $email !== ''));
        $this->get("{$host}/school")->assertOk()->assertInertia(fn (Assert $page) => $page->component('school/dashboard'));
        $this->get("{$host}/portal")->assertOk()->assertInertia(fn (Assert $page) => $page->component('portal/home'));
    }

    public function test_workspace_routes_follow_the_naming_convention(): void
    {
        foreach (['platform.dashboard' => '/platform', 'school.dashboard' => '/school', 'portal.home' => '/portal', 'home' => '/'] as $name => $uri) {
            $this->assertSame(url($uri), route($name));
        }

        $this->assertTrue(Route::has('health'));
    }

    public function test_unknown_urls_render_the_not_found_page(): void
    {
        $this->get('/does-not-exist')->assertNotFound()->assertInertia(fn (Assert $page) => $page->component('errors/not-found'));
    }

    public function test_forbidden_requests_render_the_access_denied_page(): void
    {
        Route::middleware('web')->get('/__forbidden', fn () => abort(403));

        $this->get('/__forbidden')->assertForbidden()->assertInertia(fn (Assert $page) => $page->component('errors/access-denied'));
    }
}
