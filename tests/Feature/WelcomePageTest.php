<?php

use App\Models\User;
use Laravel\Fortify\Features;

test('visitors can discover the app and sign up from the public welcome page', function () {
    $this->get(route('home'))->assertOk()->assertSee('More game nights.')->assertSee('Less planning.')
        ->assertSee('Everything around the table.')->assertSee(route('register'), false)->assertSee(route('login'), false)
        ->assertSee(asset('images/welcome/dashboard.jpg'), false)->assertSee(asset('images/welcome/game-night.jpg'), false);
});

test('signed in visitors get dashboard links on the public page', function () {
    $this->actingAs(User::factory()->create())->get(route('home'))->assertOk()->assertSee('Open your dashboard')
        ->assertSee(route('dashboard'), false)->assertDontSee('Bring your table together');
});

test('welcome page does not offer sign up when registration is disabled', function () {
    config(['fortify.features' => array_values(array_diff(config('fortify.features'), [Features::registration()]))]);

    $this->get(route('home'))->assertOk()->assertSee('Log in to Meeple')->assertDontSee('Sign up')->assertDontSee(route('register'), false);
});
