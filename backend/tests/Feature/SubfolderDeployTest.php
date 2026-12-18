<?php

use App\Http\Middleware\HandleInertiaRequests;
use App\Models\Offer;
use App\Models\User;
use App\Providers\AppServiceProvider;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Inertia\Testing\AssertableInertia as Assert;

// Subfolder install (https://host/ContactFoot) and the no-SSH maintenance page {APP_URL}/_deploy.

const TEST_DEPLOY_TOKEN = 'test-deploy-token-0123456789abcdef0123456789';

// The deploy page runs storage:link when public/storage is missing: point public/ at a temp folder that
// already has it, so tests never create a link in the real project.
// Its optimize:clear also deletes bootstrap/cache/packages.php + services.php and the compiled views: point those at
// the temp folder too, so tests never touch the real project's caches (with --parallel, other processes rebuilding
// packages.php at the same moment failed on Windows with "rename(...packages.php): Access is denied", B101).
const DEPLOY_CACHE_KEYS = ['APP_PACKAGES_CACHE', 'APP_SERVICES_CACHE', 'APP_CONFIG_CACHE', 'APP_ROUTES_CACHE', 'APP_EVENTS_CACHE'];

beforeEach(function () {
    $this->publicDir = sys_get_temp_dir().DIRECTORY_SEPARATOR.'cf-public-'.uniqid();
    mkdir($this->publicDir.DIRECTORY_SEPARATOR.'storage', 0777, true);
    mkdir($this->publicDir.DIRECTORY_SEPARATOR.'views');
    $this->app->usePublicPath($this->publicDir);
    foreach (DEPLOY_CACHE_KEYS as $key) {
        $_SERVER[$key] = $_ENV[$key] = $this->publicDir.DIRECTORY_SEPARATOR.strtolower($key).'.php';
    }
    config(['view.compiled' => $this->publicDir.DIRECTORY_SEPARATOR.'views']);
});

afterEach(function () {
    foreach (DEPLOY_CACHE_KEYS as $key) {
        unset($_SERVER[$key], $_ENV[$key]);
    }
    foreach ([...glob($this->publicDir.DIRECTORY_SEPARATOR.'*.php') ?: [], ...glob($this->publicDir.DIRECTORY_SEPARATOR.'views'.DIRECTORY_SEPARATOR.'*') ?: []] as $file) {
        @unlink($file);
    }
    @rmdir($this->publicDir.DIRECTORY_SEPARATOR.'views');
    @rmdir($this->publicDir.DIRECTORY_SEPARATOR.'storage');
    @rmdir($this->publicDir);
});

// ---- Base path / URL generation ---------------------------------------------------------------

test('at the domain root nothing changes: base path is empty and urls follow the request', function () {
    $this->withoutVite()->get('/')->assertOk()->assertInertia(fn (Assert $page) => $page->where('basePath', ''));
});

test('an APP_URL with a folder makes every url and the shared base path use that folder', function () {
    AppServiceProvider::useAppUrlAsRoot('https://example.test/ContactFoot');

    expect(url('/opportunities'))->toBe('https://example.test/ContactFoot/opportunities')
        ->and(route('home'))->toBe('https://example.test/ContactFoot')
        ->and(route('login'))->toBe('https://example.test/ContactFoot/login')
        // redirect('/') (e.g. after sign-out) goes to the folder, not to the domain root
        ->and(redirect('/')->getTargetUrl())->toBe('https://example.test/ContactFoot')
        ->and(app(HandleInertiaRequests::class)->share(Request::create('/'))['basePath'])->toBe('/ContactFoot');
});

test('APP_URL without a folder and without https is left alone', function () {
    $before = url('/x');
    AppServiceProvider::useAppUrlAsRoot('http://127.0.0.1:8000');
    expect(url('/x'))->toBe($before);
});

test('https APP_URL at the domain root forces https urls', function () {
    AppServiceProvider::useAppUrlAsRoot('https://example.test');
    expect(url('/x'))->toBe('https://example.test/x')
        ->and(app(HandleInertiaRequests::class)->share(Request::create('/'))['basePath'])->toBe('');
});

// ---- _deploy page ---------------------------------------------------------------------------

test('the deploy page does not exist while DEPLOY_TOKEN is empty or too short', function (string $token) {
    config(['app.deploy_token' => $token]);

    $this->get('/_deploy')->assertNotFound();
    $this->post('/_deploy/run', ['token' => $token])->assertNotFound();
})->with(['empty' => '', 'too short' => 'short-token']);

test('a wrong deploy token is refused and runs nothing', function () {
    config(['app.deploy_token' => TEST_DEPLOY_TOKEN]);
    Artisan::call('migrate:rollback', ['--path' => 'database/migrations/2026_12_14_100005_create_reports_and_audit_log_tables.php']);
    expect(Schema::hasTable('audit_log'))->toBeFalse();

    $this->post('/_deploy/run', ['token' => 'wrong-'.TEST_DEPLOY_TOKEN])->assertForbidden();
    $this->post('/_deploy/run')->assertForbidden();
    $this->withHeader('X-Deploy-Token', strtoupper(TEST_DEPLOY_TOKEN))->post('/_deploy/run')->assertForbidden();

    expect(Schema::hasTable('audit_log'))->toBeFalse();
    Artisan::call('migrate');
});

test('the deploy form shows without the token in it', function () {
    config(['app.deploy_token' => TEST_DEPLOY_TOKEN]);

    $this->get('/_deploy')->assertOk()
        ->assertSee('Run update steps')
        ->assertSee('name="seed"', false)
        ->assertDontSee(TEST_DEPLOY_TOKEN);
});

test('the right deploy token runs the migrations and clears the caches', function () {
    config(['app.deploy_token' => TEST_DEPLOY_TOKEN]);
    Artisan::call('migrate:rollback', ['--path' => 'database/migrations/2026_12_14_100005_create_reports_and_audit_log_tables.php']);
    expect(Schema::hasTable('audit_log'))->toBeFalse();

    $this->post('/_deploy/run', ['token' => TEST_DEPLOY_TOKEN])
        ->assertOk()
        ->assertSee('Done: all steps worked.')
        ->assertSee('php artisan migrate --force')
        ->assertSee('php artisan optimize:clear')
        ->assertSee('public/storage already exists.')
        ->assertDontSee('php artisan db:seed')
        ->assertDontSee(TEST_DEPLOY_TOKEN);

    expect(Schema::hasTable('audit_log'))->toBeTrue();
});

test('the deploy token also works as a header and answers json', function () {
    config(['app.deploy_token' => TEST_DEPLOY_TOKEN]);

    $this->withHeader('X-Deploy-Token', TEST_DEPLOY_TOKEN)->postJson('/_deploy/run')
        ->assertOk()
        ->assertJsonPath('ok', true)
        ->assertJsonPath('steps.0.command', 'migrate --force');
});

test('a successful deploy run is logged at warning level, so LOG_LEVEL=warning on the server keeps it', function () {
    config(['app.deploy_token' => TEST_DEPLOY_TOKEN]);
    Log::spy();

    $this->withHeader('X-Deploy-Token', TEST_DEPLOY_TOKEN)->postJson('/_deploy/run')->assertOk();

    Log::shouldHaveReceived('warning')->with('Deploy page run', Mockery::on(fn ($ctx) => $ctx['ok'] === true))->once();
});

test('demo data is seeded only when asked and never in production', function () {
    config(['app.deploy_token' => TEST_DEPLOY_TOKEN]);

    $this->post('/_deploy/run', ['token' => TEST_DEPLOY_TOKEN])->assertOk();
    expect(User::where('email', 'test@example.com')->exists())->toBeFalse();

    app()->detectEnvironment(fn () => 'production');
    $this->post('/_deploy/run', ['token' => TEST_DEPLOY_TOKEN, 'seed' => '1'])->assertOk()->assertDontSee('php artisan db:seed')
        ->assertDontSee('demo:refresh-dates');
    expect(User::where('email', 'test@example.com')->exists())->toBeFalse();

    app()->detectEnvironment(fn () => 'staging');
    // After db:seed, the demo deadlines move ahead again (B57), with the command's output shown like the other steps.
    $this->post('/_deploy/run', ['token' => TEST_DEPLOY_TOKEN, 'seed' => '1'])->assertOk()->assertSee('php artisan db:seed --force')
        ->assertSee('php artisan demo:refresh-dates')->assertSee('Demo offers: 0 moved');
    expect(User::where('email', 'test@example.com')->exists())->toBeTrue();
    $this->travel(400)->days();
    $this->withHeader('X-Deploy-Token', TEST_DEPLOY_TOKEN)->postJson('/_deploy/run', ['seed' => '1'])->assertOk()
        ->assertJsonPath('steps.2.command', 'demo:refresh-dates')
        ->assertJsonPath('steps.2.ok', true)
        ->assertJsonPath('steps.2.output', fn (string $out) => str_contains($out, 'Demo offers: 14 moved (13 back on the board)'));
    expect(Offer::open()->count())->toBe(13);
    $this->get('/_deploy')->assertSee('demo:refresh-dates');
});

test('the deploy page is rate limited', function () {
    config(['app.deploy_token' => TEST_DEPLOY_TOKEN]);

    foreach (range(1, 5) as $_) {
        $this->post('/_deploy/run', ['token' => 'wrong'])->assertForbidden();
    }
    $this->post('/_deploy/run', ['token' => TEST_DEPLOY_TOKEN])->assertStatus(429);
});
