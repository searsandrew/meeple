<?php

namespace App\Models;

enum SupportRequestStatus: string
{
    case New = 'new';
    case Resolved = 'resolved';
    case Dismissed = 'dismissed';

    public function label(): string
    {
        return match ($this) {
            self::New => __('New'),
            self::Resolved => __('Resolved'),
            self::Dismissed => __('Dismissed'),
        };
    }
}
