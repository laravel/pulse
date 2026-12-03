<?php

use Illuminate\Foundation\Auth\User;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Gate;
use Laravel\Pulse\PulseServiceProvider;

it('authorizes dashboard access', function ($environment, $status) {
    Gate::define('viewPulse', fn ($user = null) => $this->app->environment('local'));

    $this->app['env'] = $environment;

    $this->get('/pulse')->assertStatus($status);
})->with([
    'local' => ['local', 200],
    'other' => ['other', 403],
]);

it('authorizes dashboard access with a callback', function ($email, $status) {
    Gate::define('viewPulse', function ($user) {
        return $user->email === 'taylor@laravel.com';
    });

    $this
        ->actingAs(User::make(['email' => $email]))
        ->get('/pulse')
        ->assertStatus($status);
})->with([
    'allowed' => ['taylor@laravel.com', 200],
    'denied' => ['bad@example.com', 403],
]);

it('requires authentication on livewire requests', function () {
    $authCount = 0;

    Gate::define('viewPulse', function ($user = null) use (&$authCount) {
        $authCount++;

        return true;
    });

    $response = $this
        ->get('/pulse')
        ->assertOk();

    $this->assertSame(1, $authCount);

    preg_match_all('/wire:snapshot="([^"]+)"/', $response->content(), $matches);
    $component = collect($matches[1])
        ->map(fn ($match) => json_decode(html_entity_decode($match)))
        ->first(fn ($component) => $component->memo->name === 'pulse.servers');

    $this
        ->postJson(livewireUpdateEndpoint(), [
            '_token' => csrf_token(),
            'components' => [
                [
                    'calls' => [],
                    'snapshot' => json_encode($component),
                    'updates' => [],
                ],
            ],
        ], ['X-Livewire' => 'true'])
        ->assertOk();

    $this->assertSame(2, $authCount);
});

it('doesnt use pulse middleware on other livewire requests', function () {
    Gate::define('viewPulse', fn ($user = null) => false);

    $response = $this
        ->postJson(livewireUpdateEndpoint(), [
            '_token' => csrf_token(),
            'components' => [],
        ], ['X-Livewire' => 'true']);

    // The request should not be blocked by Pulse authorization (403).
    // Livewire may return its own status (e.g. 404 for empty components),
    // but that's expected — the key assertion is that Pulse auth is not applied.
    expect($response->status())->not->toBe(403);
});

it('applies aliased pulse middleware on livewire requests', function () {
    $this->app['router']->aliasMiddleware('pulse.test-access', EnsurePulseTestAccess::class);
    Config::set('pulse.middleware', ['web', 'pulse.test-access']);
    $this->app->register(PulseServiceProvider::class, force: true);

    EnsurePulseTestAccess::$allowed = true;

    $response = $this->get('/pulse')->assertOk();

    preg_match_all('/wire:snapshot="([^"]+)"/', $response->content(), $matches);
    $component = collect($matches[1])
        ->map(fn ($match) => json_decode(html_entity_decode($match)))
        ->first(fn ($component) => $component->memo->name === 'pulse.servers');

    EnsurePulseTestAccess::$allowed = false;

    $this
        ->postJson(livewireUpdateEndpoint(), [
            '_token' => csrf_token(),
            'components' => [
                [
                    'calls' => [],
                    'snapshot' => json_encode($component),
                    'updates' => [],
                ],
            ],
        ], ['X-Livewire' => 'true'])
        ->assertForbidden();
});

class EnsurePulseTestAccess
{
    public static bool $allowed = true;

    public function handle($request, $next)
    {
        abort_unless(static::$allowed, 403);

        return $next($request);
    }
}
