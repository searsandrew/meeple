<?php

namespace App\Actions;

use App\Models\GameNight;

class BuildGameNightCalendar
{
    /** @param iterable<GameNight> $gameNights */
    public function build(iterable $gameNights): string
    {
        $lines = ['BEGIN:VCALENDAR', 'VERSION:2.0', 'PRODID:-//Meeple//Game Nights//EN', 'CALSCALE:GREGORIAN', 'METHOD:PUBLISH'];
        foreach ($gameNights as $event) {
            $description = implode("\n\n", array_filter([
                $event->description,
                $event->gameNames() ? __('Games: :games', ['games' => $event->gameNames()]) : null,
                __('Hosted by :host', ['host' => $event->host->name]),
                __('Event timezone: :timezone', ['timezone' => $event->timezone]),
                __('RSVP and event details: :url', ['url' => route('game-nights.show', $event)]),
            ]));
            array_push($lines,
                'BEGIN:VEVENT',
                'UID:'.$event->calendar_uid.'@meeple',
                'SEQUENCE:'.$event->calendar_sequence,
                'DTSTAMP:'.now()->utc()->format('Ymd\THis\Z'),
                'LAST-MODIFIED:'.$event->updated_at->utc()->format('Ymd\THis\Z'),
                'DTSTART:'.$event->starts_at->utc()->format('Ymd\THis\Z'),
                'DTEND:'.$event->ends_at->utc()->format('Ymd\THis\Z'),
                'SUMMARY:'.$this->escape($event->title),
                'LOCATION:'.$this->escape($event->location),
                'DESCRIPTION:'.$this->escape($description),
                'URL:'.route('game-nights.show', $event),
                'CLASS:PRIVATE',
                'STATUS:'.($event->canceled_at ? 'CANCELLED' : 'CONFIRMED'),
                'END:VEVENT',
            );
        }
        $lines[] = 'END:VCALENDAR';

        return implode("\r\n", array_map($this->fold(...), $lines))."\r\n";
    }

    private function escape(string $text): string
    {
        $text = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $text) ?? '';

        return strtr($text, ['\\' => '\\\\', "\r\n" => '\n', "\r" => '\n', "\n" => '\n', ',' => '\,', ';' => '\;']);
    }

    private function fold(string $line): string
    {
        $parts = [];
        $limit = 75;
        while (mb_strlen($line, '8bit') > $limit) {
            $part = mb_strcut($line, 0, $limit, 'UTF-8');
            $parts[] = $part;
            $line = mb_strcut($line, mb_strlen($part, '8bit'), null, 'UTF-8');
            $limit = 74;
        }
        $parts[] = $line;

        return implode("\r\n ", $parts);
    }
}
