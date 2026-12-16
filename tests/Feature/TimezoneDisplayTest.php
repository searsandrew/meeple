<?php

use App\Models\GameNight;
use App\Models\Group;
use Livewire\Livewire;

test('event times carry the timezone abbreviation appropriate to daylight saving time', function (string $date, string $time) {
    $night = GameNight::factory()->create(['starts_at' => $date.' 18:00:00', 'ends_at' => $date.' 22:00:00', 'timezone' => 'America/Chicago']);

    $this->actingAs($night->host)->get(route('game-nights.show', $night))->assertOk()->assertSee($time);
})->with(['winter' => ['2027-01-16', '12:00 PM CST'], 'summer' => ['2027-07-17', '1:00 PM CDT']]);

test('calendar events and agenda times include the selected timezone rather than a bare clock time', function () {
    $this->travelTo('2027-01-01 12:00:00');
    $night = GameNight::factory()->create(['starts_at' => '2027-01-16 18:00:00', 'ends_at' => '2027-01-16 22:00:00', 'timezone' => 'America/Chicago']);

    Livewire::actingAs($night->host)->test('pages::game-nights.index')->assertSee('12:00 PM CST')
        ->set('calendarTimezone', 'America/New_York')->assertSee('1:00 PM EST');
});

test('time input labels update when an event timezone is selected', function () {
    $group = Group::factory()->create();

    Livewire::actingAs($group->owner)->test('pages::game-nights.create', ['group' => $group])
        ->set('form.timezone', 'America/New_York')->assertSee('Start time (America/New_York)')->assertSee('End time (America/New_York)');
});
