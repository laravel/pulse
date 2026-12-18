<?php

use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Vite;
use Laravel\Pulse\Facades\Pulse;
use Laravel\Pulse\Livewire\SlowOutgoingRequests;
use Livewire\Livewire;

beforeEach(fn () => Gate::define('viewPulse', fn ($user = null) => true));

it('does not render a nonce if none is set', function () {
    $content = $this->get('/pulse')->assertOk()->getContent();

    expect($content)->not->toMatch('/<(style|script)\b[^>]*\snonce=/');
});

it('renders the nonce in all style and script tags', function () {
    Pulse::cspNonce('test-nonce');

    $content = $this->get('/pulse')->assertOk()->getContent();

    // Remove the contents of the tags, as the inlined JavaScript contains tags as well...
    $html = preg_replace('#(<(style|script)\b[^>]*>).*?</\2>#s', '$1', $content);
    preg_match_all('/<(?:style|script)\b[^>]*>/', $html, $tags);

    expect($tags[0])->toHaveCount(6)->each->toContain('nonce="test-nonce"');
    expect($html)->not->toMatch('/\s(style|on[a-z]+)="/');
});

it('prefers the Pulse nonce over the Vite nonce', function () {
    Vite::useCspNonce('vite-nonce');
    Pulse::cspNonce('test-nonce');

    $this->get('/pulse')->assertOk()->assertDontSee('vite-nonce');
});

it('escapes the nonce', function () {
    Pulse::cspNonce('"><script>');

    expect(Pulse::css())->toStartWith('<style nonce="&quot;&gt;&lt;script&gt;">');
});

it('does not use inline event handlers for favicons', function () {
    Pulse::record('slow_outgoing_request', json_encode(['GET', 'https://laravel.com']), 1234)->max()->count();
    Pulse::ingest();

    Livewire::test(SlowOutgoingRequests::class, ['lazy' => false])
        ->assertSeeHtml('unavatar.io/laravel.com')
        ->assertDontSeeHtml('onerror=');
});
