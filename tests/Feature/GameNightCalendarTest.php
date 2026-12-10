<?php

use App\Actions\BuildGameNightCalendar;
use App\Models\GameNight;
use App\Models\GameNightInvitation;
use App\Models\GroupMembership;
use App\Models\User;
use App\Notifications\GameNightInvited;
use Livewire\Livewire;

beforeEach(function () {
    $this->travelTo('2026-12-10 12:00:00');
});

test('calendar downloads require sign in verification and group access', function () {
    $night = GameNight::factory()->create();

    $this->get(route('game-nights.calendar', $night))->assertRedirect(route('login'));
    $this->actingAs(User::factory()->unverified()->create())->get(route('game-nights.calendar', $night))->assertRedirect(route('verification.notice'));
    $this->actingAs(User::factory()->create())->get(route('game-nights.calendar', $night))->assertNotFound();
    $pending = GroupMembership::factory()->for($night->group)->create();
    $this->actingAs($pending->user)->get(route('game-nights.calendar', $night))->assertNotFound();
});

test('accepted members can download a private calendar file with correct UTC times', function () {
    $night = GameNight::factory()->create([
        'title' => 'Saturday games', 'starts_at' => '2027-03-20 23:00:00', 'ends_at' => '2027-03-21 03:00:00',
    ]);
    $member = GroupMembership::factory()->for($night->group)->accepted()->create();

    $response = $this->actingAs($member->user)->get(route('game-nights.calendar', $night));

    $response->assertOk()->assertHeader('Content-Type', 'text/calendar; charset=UTF-8')
        ->assertHeader('Content-Disposition', 'attachment; filename="game-night-'.$night->id.'.ics"');
    expect($response->getContent())->toContain("BEGIN:VCALENDAR\r\n", 'DTSTART:20270320T230000Z', 'DTEND:20270321T030000Z', 'SUMMARY:Saturday games', 'CLASS:PRIVATE', 'SEQUENCE:0');
});

test('calendar exports escape control characters and cannot inject extra events', function () {
    $night = GameNight::factory()->create([
        'title' => "Night, games; fun\\stuff\r\nBEGIN:VEVENT",
        'description' => "Bring snacks\nEND:VEVENT\r\nBEGIN:VEVENT",
        'location' => "Room A; tables, chairs\r\nATTENDEE:intruder@example.com",
    ]);

    $calendar = (new BuildGameNightCalendar)->build([$night]);
    $unfolded = str_replace("\r\n ", '', $calendar);

    expect($unfolded)->toContain('SUMMARY:Night\\, games\\; fun\\\\stuff\\nBEGIN:VEVENT')
        ->toContain('LOCATION:Room A\\; tables\\, chairs\\nATTENDEE:intruder@example.com');
    expect(substr_count($calendar, "\r\nBEGIN:VEVENT\r\n"))->toBe(1);
    expect(substr_count($calendar, "\r\nEND:VEVENT\r\n"))->toBe(1);
});

test('calendar line folding preserves UTF-8 and uses at most 75 bytes per line', function () {
    $title = str_repeat('🎲', 30).'é';
    $night = GameNight::factory()->create(['title' => $title]);

    $calendar = (new BuildGameNightCalendar)->build([$night]);

    foreach (explode("\r\n", $calendar) as $line) {
        expect(mb_strlen($line, '8bit'))->toBeLessThanOrEqual(75);
        expect(mb_check_encoding($line, 'UTF-8'))->toBeTrue();
    }
    expect(str_replace("\r\n ", '', $calendar))->toContain('SUMMARY:'.$title);
});

test('moving or canceling an occurrence preserves its calendar identity and increments its version', function () {
    $night = GameNight::factory()->create();
    $uid = $night->calendar_uid;

    Livewire::actingAs($night->host)->test('pages::game-nights.edit', ['gameNight' => $night])
        ->set('form.date', '2027-02-20')->call('save')->assertHasNoErrors();
    $night->refresh();
    expect($night->calendar_uid)->toBe($uid);
    expect($night->calendar_sequence)->toBe(1);
    Livewire::actingAs($night->host)->test('pages::game-nights.show', ['gameNight' => $night])->call('cancel')->assertHasNoErrors();

    $calendar = (new BuildGameNightCalendar)->build([$night->fresh()]);
    expect($calendar)->toContain('UID:'.$uid.'@meeple', 'SEQUENCE:2', 'STATUS:CANCELLED');
});

test('different dates have different calendar identifiers', function () {
    $first = GameNight::factory()->create();
    $second = GameNight::factory()->create();

    expect($first->calendar_uid)->not->toBe($second->calendar_uid);
});

test('invitation emails include calendar dates without reserving a seat', function () {
    $night = GameNight::factory()->create();
    $member = GroupMembership::factory()->for($night->group)->accepted()->create();
    $invitation = GameNightInvitation::factory()->for($night)->for($member->user)->create();

    $mail = (new GameNightInvited([$invitation->id]))->toMail($member->user);

    expect($mail->rawAttachments[0]['data'])->toContain('UID:'.$night->calendar_uid.'@meeple');
    $this->assertDatabaseHas('game_night_invitations', ['id' => $invitation->id, 'status' => 'invited']);
});
