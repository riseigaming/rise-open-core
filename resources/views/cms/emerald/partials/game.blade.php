@php
    $image = \App\Support\EmeraldGameCover::url($game);
    $state = $game->launchState();
@endphp
<li data-game-id="{{ $game->id }}" data-launch-state="{{ $state }}">
    <a class="emeraldGame" href="{{ route('cms.games.detail', $game->slug) }}" data-game-type="{{ $game->game_type }}">
        @if($image)
            <img src="{{ $image }}" alt="" loading="lazy" decoding="async">
        @else
            <span class="emeraldGameInitial" aria-hidden="true">{{ mb_strtoupper(mb_substr($game->name, 0, 1)) }}</span>
        @endif
        @if(in_array($state, ['maintenance', 'unsupported'], true))
            <small class="emeraldGameState">{{ __('catalog.'.$state) }}</small>
        @endif
        <div class="emeraldGameCopy"><strong>{{ $game->name }}</strong><small>{{ $game->provider->name }}</small></div>
    </a>
</li>
