<?php

namespace App\Models;

enum RsvpStatus: string
{
    case Invited = 'invited';
    case Going = 'going';
    case Declined = 'declined';
    case Waitlisted = 'waitlisted';
    case Offered = 'offered';
    case Expired = 'expired';
    case Revoked = 'revoked';

    public function label(): string
    {
        return match ($this) {
            self::Invited => __('Invited'),
            self::Going => __('Going'),
            self::Declined => __('Not going'),
            self::Waitlisted => __('Waitlisted'),
            self::Offered => __('Seat offered'),
            self::Expired => __('Offer expired'),
            self::Revoked => __('Invitation revoked'),
        };
    }
}
