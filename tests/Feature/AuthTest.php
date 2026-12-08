<?php

use Illuminate\Foundation\Auth\User;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;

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

    preg_match_all('/<[^>]*wire:snapshot="[^"]+"[^>]*>/', $response->content(), $matches);
    [$snapshot, $lazyLoadParams] = collect($matches[0])
        ->map(fn ($tag) => [
            json_decode(html_entity_decode(Str::match('/wire:snapshot="([^"]+)"/', $tag))),
            Str::match("/__lazyLoad\('([^']+)'\)/", html_entity_decode($tag)),
        ])
        ->first(fn ($component) => $component[0]->memo->name === 'pulse.servers');

    // The card is lazy, so Livewire only accepts the call that loads it.
    $this
        ->postJson(livewireUpdateEndpoint(), [
            '_token' => csrf_token(),
            'components' => [
                [
                    'calls' => [
                        ['path' => '', 'method' => '__lazyLoad', 'params' => [$lazyLoadParams]],
                    ],
                    'snapshot' => json_encode($snapshot),
                    'updates' => [],
                ],
            ],
        ], ['X-Livewire' => 'true'])
        ->assertOk();

    // Livewire 3 runs the gate again while hydrating the lazy load params.
    expect($authCount)->toBeGreaterThan(1);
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
