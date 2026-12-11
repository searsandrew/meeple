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
}
