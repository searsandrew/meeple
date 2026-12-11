<?php

use App\Actions\BoardGameGeek;
use App\Actions\GameNightAttendance;
use App\Actions\GameNightSchedule;
use App\Actions\GroupPlayStats;
use App\Actions\InviteToGameNight;
use App\Actions\ManageBggCollection;
use App\Actions\ManageGameNightFood;
use App\Actions\ManageScorecardDesigns;
use App\Actions\ManageScorecards;
use App\Actions\SendGameNightReminders;
use App\Jobs\ImportBggCollection;
use App\Models\BggCollectionStatus;
use App\Models\GameNight;
use App\Models\GameNightSeries;
use App\Models\Group;
use App\Models\GroupMembership;
use App\Models\RsvpStatus;
use App\Models\User;
use App\Notifications\GameNightChanged;
use App\Notifications\GameNightInvited;
use App\Notifications\GameNightReminderDue;
use App\Notifications\WaitlistSeatOffered;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\AbstractTransport;

beforeEach(function () {
    $this->travelTo('2026-12-11 12:00:00');
    Cache::flush();
});

test('a departing member host cancels only their future nights and notifies remaining guests', function (string $departure) {
    Notification::fake();
    $membership = GroupMembership::factory()->accepted()->create();
    $group = $membership->group;
    $host = $membership->user;
    $series = GameNightSeries::factory()->create();
    $future = GameNight::factory()->count(2)->for($group)->for($host, 'host')->for($series, 'series')->sequence(
        ['scheduled_date' => '2027-01-16', 'starts_at' => '2027-01-16 18:00:00', 'ends_at' => '2027-01-16 22:00:00'],
        ['scheduled_date' => '2027-02-20', 'starts_at' => '2027-02-20 18:00:00', 'ends_at' => '2027-02-20 22:00:00'],
    )->create();
    $past = GameNight::factory()->for($group)->for($host, 'host')->create(['starts_at' => now()->subHours(4), 'ends_at' => now()->subHour()]);
    $otherHost = GameNight::factory()->for($group)->create();
    $guest = GroupMembership::factory()->for($group)->accepted()->create()->user;
    foreach ($future as $night) {
        $night->invitations()->create(['user_id' => $guest->id, 'status' => RsvpStatus::Offered, 'offer_expires_at' => now()->addHour(), 'offer_token' => 'original-offer']);
    }
    if ($departure === 'leave') {
        Livewire::actingAs($host)->test('pages::groups.show', ['group' => $group])->call('leaveGroup')->assertRedirect(route('groups.index'));
    } else {
        Livewire::actingAs($group->owner)->test('pages::groups.show', ['group' => $group])->call('removeMember', $membership->id)->assertHasNoErrors();
    }

    foreach ($future as $night) {
        expect($night->fresh()->canceled_at)->not->toBeNull();
        expect($night->fresh()->calendar_sequence)->toBe(1);
        expect($night->invitations()->sole()->status)->toBe(RsvpStatus::Expired);
    }
    expect($past->fresh()->canceled_at)->toBeNull();
    expect($otherHost->fresh()->canceled_at)->toBeNull();
    Notification::assertSentToTimes($guest, GameNightChanged::class, 1);
    Notification::assertSentTo($guest, GameNightChanged::class, fn (GameNightChanged $notice): bool => $notice->canceled && array_keys($notice->versions) === $future->modelKeys());
    Notification::assertNotSentTo($guest, WaitlistSeatOffered::class);
})->with(['leave', 'remove']);

test('waitlist processing catches expired offers even if an event ended during scheduler downtime', function () {
    Notification::fake();
    $night = GameNight::factory()->create(['starts_at' => now()->subHours(4), 'ends_at' => now()->subHour()]);
    $member = GroupMembership::factory()->for($night->group)->accepted()->create();
    $invitation = $night->invitations()->create(['user_id' => $member->user_id, 'status' => RsvpStatus::Offered, 'offer_expires_at' => now()->subHours(5), 'offer_token' => 'stale-offer']);

    $this->artisan('game-nights:process-waitlists')->assertSuccessful();

    expect($invitation->fresh()->status)->toBe(RsvpStatus::Expired);
    expect($invitation->fresh()->offer_token)->toBeNull();
    Notification::assertNothingSent();
});

test('queued reminders retry temporary mail failures and recheck eligibility through the database worker', function (bool $cancel, int $attempts) {
    config(['queue.default' => 'database', 'mail.default' => 'audit', 'mail.mailers.audit' => ['transport' => 'audit']]);
    $transport = new class extends AbstractTransport
    {
        public int $attempts = 0;

        public function __toString(): string
        {
            return 'audit';
        }

        protected function doSend(SentMessage $message): void
        {
            $this->attempts++;
            if ($this->attempts === 1) {
                throw new TransportException('Temporary delivery failure');
            }
        }
    };
    app('mail.manager')->extend('audit', fn () => $transport);
    $night = GameNight::factory()->create(['starts_at' => now()->addHours(20), 'ends_at' => now()->addHours(24)]);
    app(SendGameNightReminders::class)->send($night);
    $this->assertDatabaseCount('jobs', 1);

    $this->artisan('queue:work', ['connection' => 'database', '--once' => true, '--tries' => 1, '--sleep' => 0])->assertSuccessful();
    $this->assertDatabaseCount('failed_jobs', 0);
    $this->assertDatabaseCount('jobs', 1);
    if ($cancel) {
        $night->update(['canceled_at' => now()]);
    }
    $this->travel(60)->seconds();
    $this->artisan('queue:work', ['connection' => 'database', '--once' => true, '--tries' => 1, '--sleep' => 0])->assertSuccessful();

    expect($transport->attempts)->toBe($attempts);
    $this->assertDatabaseCount('jobs', 0);
    $this->assertDatabaseCount('failed_jobs', 0);
})->with(['still eligible' => [false, 2], 'canceled during retry' => [true, 1]]);

test('a complete recurring night workflow connects BGG imports RSVPs reminders food scorecards and standings', function () {
    Notification::fake();
    Queue::fake([ImportBggCollection::class]);
    Http::preventStrayRequests();
    config(['services.bgg.token' => 'audit-token']);
    Http::fake(['boardgamegeek.com/xmlapi2/collection*' => Http::sequence()
        ->push('', 202)->push('<items totalitems="1"><item objecttype="thing" objectid="295947" subtype="boardgame"><name>Cascadia</name><stats minplayers="1" maxplayers="4" playingtime="45"/><status own="1"/></item></items>')]);
    $host = User::factory()->create(['bgg_username' => 'audit-player']);
    $guest = User::factory()->create();
    $waiter = User::factory()->create();
    $bgg = app(BoardGameGeek::class);
    app(ManageBggCollection::class)->refresh($host, $bgg);
    $import = Queue::pushed(ImportBggCollection::class)->sole()->withFakeQueueInteractions();
    $import->handle($bgg);
    $import->assertReleased(30);
    $this->travel(30)->seconds();
    $import->handle($bgg);
    expect($host->fresh()->bgg_collection_status)->toBe(BggCollectionStatus::Ready);
    $game = $host->collectionGames()->sole();
    Http::assertSentCount(2);
    Queue::assertPushed(ImportBggCollection::class, 1);

    Livewire::actingAs($host)->test('pages::groups.index')->set('name', 'Audit group')->call('createGroup')->assertHasNoErrors();
    $group = Group::query()->sole();
    Livewire::test('pages::groups.show', ['group' => $group])->set('inviteEmail', $guest->email)->call('inviteMember')->assertHasNoErrors();
    $membership = $group->memberships()->sole();
    Livewire::actingAs($guest)->test('pages::groups.index')->call('acceptInvitation', $membership->id)->assertHasNoErrors();
    GroupMembership::factory()->for($group)->for($waiter)->accepted()->create();
    $data = ['title' => 'Monthly audit night', 'description' => '', 'location' => 'Original room', 'games' => '', 'gameIds' => [$game->id], 'capacity' => 2,
        'date' => '2027-01-16', 'startTime' => '18:00', 'endTime' => '22:00', 'endsNextDay' => false, 'timezone' => 'America/Chicago', 'frequency' => 'monthly', 'repeatUntil' => '2027-03-20'];
    $schedule = app(GameNightSchedule::class);
    $first = $schedule->create($group, $host, $data);
    $events = GameNight::query()->orderBy('scheduled_date')->get();
    expect($events)->toHaveCount(3);
    app(InviteToGameNight::class)->send($first, $host, 'group', 'series');
    Notification::assertSentTo($guest, GameNightInvited::class, fn ($notice) => count($notice->invitationIds) === 3);
    $schedule->update($events[1], $host, array_replace($data, ['date' => '2027-02-20', 'location' => 'Exception room']), 'single');
    $schedule->update($first, $host, array_replace($data, ['location' => 'New regular room']), 'future');
    expect($events[1]->fresh()->location)->toBe('Exception room');
    expect($events[2]->fresh()->location)->toBe('New regular room');
    $schedule->cancel($events[2], $host, 'single');
    $this->actingAs($guest)->get(route('game-nights.calendar', $first))->assertOk()->assertSee('Cascadia')->assertSee('UID:'.$first->calendar_uid.'@meeple');

    $attendance = app(GameNightAttendance::class);
    expect($attendance->respond($first, $guest, 'attend'))->toBe(RsvpStatus::Going);
    expect($attendance->respond($first, $waiter, 'attend'))->toBe(RsvpStatus::Waitlisted);
    app(ManageGameNightFood::class)->create($first, $guest, 'Snacks', '', true);
    $this->travelTo('2027-01-16 04:00:00');
    $this->artisan('game-nights:send-reminders')->assertSuccessful();
    $guestReminder = Notification::sent($guest, GameNightReminderDue::class)->sole();
    $attendance->respond($first, $guest, 'decline');
    expect($first->foodItems()->sole()->claimed_by_id)->toBeNull();
    expect($first->invitations()->where('user_id', $waiter->id)->sole()->status)->toBe(RsvpStatus::Offered);
    $attendance->respond($first, $waiter, 'accept');
    $this->artisan('game-nights:send-reminders')->assertSuccessful();
    expect($guestReminder->shouldSend($guest, 'mail'))->toBeFalse();
    Notification::assertSentToTimes($host, GameNightReminderDue::class, 1);
    Notification::assertSentToTimes($waiter, GameNightReminderDue::class, 1);

    $design = app(ManageScorecardDesigns::class)->save($guest, ['name' => 'Reusable scoring', 'gameName' => 'Cascadia', 'version' => 2,
        'categories' => ['Wildlife', 'Habitat bonus'], 'rules' => [
            ['type' => 'points', 'inputs' => ['Wildlife points'], 'factor' => '1', 'divisor' => 1, 'thresholds' => [], 'squares' => false],
            ['type' => 'count', 'inputs' => ['Bonuses'], 'factor' => '2', 'divisor' => 1, 'thresholds' => [], 'squares' => false],
        ], 'direction' => 'highest', 'tieLabel' => '', 'tieDirection' => 'highest'], '', true);
    $this->travelTo('2027-01-17 01:00:00');
    $cards = app(ManageScorecards::class);
    $card = $cards->create($first, $host, 'saved:'.$design->id, [$host->id, $waiter->id], '2027-01-16T19:00', $game->id);
    foreach ($card->entries as $entry) {
        $cards->submit($card, $entry->user, $entry->id, $entry->user_id === $host->id ? ['50', '2'] : ['45', '3'], null, $entry->revision);
    }
    $play = $cards->finalize($card->fresh(), $host, $card->fresh()->revision);
    expect($play->participants->where('is_winner', true)->sole()->user_id)->toBe($host->id);
    expect($play->game_id)->toBe($game->id);
    $cards->reopen($card->fresh(), $host, $card->fresh()->revision);
    $entry = $card->entries()->where('user_id', $waiter->id)->sole();
    $cards->submit($card->fresh(), $waiter, $entry->id, ['60', '3'], null, $entry->revision);
    $corrected = $cards->finalize($card->fresh(), $host, $card->fresh()->revision);
    expect($corrected->id)->toBe($play->id);
    expect($corrected->participants->where('is_winner', true)->sole()->user_id)->toBe($waiter->id);
    $stats = app(GroupPlayStats::class)->summarize($group, $host, ['game' => '', 'player' => '', 'from' => '', 'to' => '']);
    expect($stats['totals']['plays'])->toBe(1);
    expect($stats['players'][$waiter->id]['wins'])->toBe(1);
    expect($stats['players'][$host->id]['wins'])->toBe(0);
    $this->actingAs(User::factory()->create())->get(route('scorecards.show', $card))->assertNotFound();
});

test('membership reconciliation is idempotent and leaves a current hosts nights active', function () {
    Notification::fake();
    $member = GroupMembership::factory()->accepted()->create();
    $night = GameNight::factory()->for($member->group)->for($member->user, 'host')->create();
    $otherGroup = GameNight::factory()->for($member->user, 'host')->create();
    $attendance = app(GameNightAttendance::class);
    $attendance->reconcileMember($member->group, $member->user);
    expect($night->fresh()->canceled_at)->toBeNull();
    $member->delete();
    $attendance->reconcileMember($member->group, $member->user);
    $attendance->reconcileMember($member->group, $member->user);

    expect($night->fresh()->calendar_sequence)->toBe(1);
    expect($otherGroup->fresh()->canceled_at)->toBeNull();
    Notification::assertNothingSent();
});

test('failed membership transitions roll back cancellations and discard their queued email', function () {
    config(['queue.default' => 'database']);
    $member = GroupMembership::factory()->accepted()->create();
    $night = GameNight::factory()->for($member->group)->for($member->user, 'host')->create();
    $guest = GroupMembership::factory()->for($member->group)->accepted()->create();
    $night->invitations()->create(['user_id' => $guest->user_id, 'status' => RsvpStatus::Going]);

    expect(fn () => DB::transaction(function () use ($member): void {
        $member->delete();
        app(GameNightAttendance::class)->reconcileMember($member->group, $member->user);
        throw new RuntimeException('Abort transition');
    }))->toThrow(RuntimeException::class, 'Abort transition');

    $this->assertModelExists($member);
    expect($night->fresh()->canceled_at)->toBeNull();
    expect($night->fresh()->calendar_sequence)->toBe(0);
    $this->assertDatabaseCount('jobs', 0);
});
