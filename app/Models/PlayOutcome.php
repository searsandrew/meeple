<?php

namespace App\Models;

enum PlayOutcome: string
{
    case Competitive = 'competitive';
    case CooperativeWin = 'cooperative-win';
    case CooperativeLoss = 'cooperative-loss';

    public function label(): string
    {
        return match ($this) {
            self::Competitive => __('Competitive'),
            self::CooperativeWin => __('Cooperative win'),
            self::CooperativeLoss => __('Cooperative loss'),
        };
    }
}
