<?php

namespace App\Models;

enum BggCollectionStatus: string
{
    case NotImported = 'idle';
    case Queued = 'queued';
    case Processing = 'processing';
    case Waiting = 'waiting';
    case Ready = 'ready';
    case Failed = 'failed';

    public function label(): string
    {
        return match ($this) {
            self::NotImported => __('Not imported'),
            self::Queued => __('Queued'),
            self::Processing => __('Importing'),
            self::Waiting => __('Waiting on BGG'),
            self::Ready => __('Ready'),
            self::Failed => __('Failed'),
        };
    }
}
