<?php

namespace App\Models;

enum BggCollectionStatus: string
{
    case NotImported = 'idle';
    case Queued = 'queued';
    case Waiting = 'waiting';
    case Ready = 'ready';
    case Failed = 'failed';
}
