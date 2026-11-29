<?php

namespace App\Support;

use App\Models\CmsGame;
use App\Services\InternalGames\InternalGameCatalog;

final class EmeraldGameCover
{
    private const ART = [
        'dice' => 'dice',
        'european-roulette' => 'roulette',
        'european-roulette-low-limit' => 'roulette',
        'european-roulette-high-limit' => 'roulette',
        'blackjack-classic' => 'blackjack',
        'blackjack-salon' => 'salon',
        'sky-rush' => 'sky-rush',
        'orbit-x' => 'orbit',
        'big-win' => 'trophy',
        'fusion-reels' => 'fusion',
    ];

    public static function url(CmsGame $game): ?string
    {
        $uploaded = $game->uploadedThumbnailUrl();
        if ($uploaded !== null) {
            return $uploaded;
        }

        $art = self::ART[$game->slug] ?? null;

        return $art !== null && app(InternalGameCatalog::class)->supports($game)
            ? asset('cms-assets/themes/emerald/'.$art.'.webp')
            : null;
    }
}
