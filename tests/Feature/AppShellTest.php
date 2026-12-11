<?php

use App\Models\User;

test('authenticated pages use top and mobile navigation without a sidebar', function () {
    $this->actingAs(User::factory()->create())->get(route('dashboard'))->assertOk()->assertSee('Meeple')
        ->assertSee('aria-label="Main navigation"', false)->assertSee('aria-label="Mobile navigation"', false)
        ->assertSee('Skip to content')->assertDontSee('<ui-sidebar', false)->assertDontSee('Toggle sidebar');
});

test('secondary destinations settings and logout remain available from the shell', function () {
    $this->actingAs(User::factory()->create())->get(route('dashboard'))->assertOk()->assertSee('More navigation')
        ->assertSee(route('collection.index'), false)->assertSee(route('plays.index'), false)->assertSee(route('scorecard-designs.index'), false)
        ->assertSee(route('profile.edit'), false)->assertSee(route('logout'), false)->assertSee('Account menu');
});

test('settings also use the shared shell and retain a reachable content target', function () {
    $this->actingAs(User::factory()->create())->get(route('profile.edit'))->assertOk()->assertSee('id="main-content"', false)
        ->assertSee('aria-label="Mobile navigation"', false)->assertDontSee('<ui-sidebar', false);
});
