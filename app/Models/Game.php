<?php

namespace App\Models;

use Database\Factories\GameFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

#[Fillable(['bgg_id', 'name', 'year_published', 'thumbnail_url', 'min_players', 'max_players', 'playing_time'])]
class Game extends Model
{
    /** @use HasFactory<GameFactory> */
    use HasFactory;

    public function bggUrl(): string
    {
        return 'https://boardgamegeek.com/boardgame/'.$this->bgg_id;
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'bgg_id' => 'integer',
            'year_published' => 'integer',
            'min_players' => 'integer',
            'max_players' => 'integer',
            'playing_time' => 'integer',
        ];
    }
}
