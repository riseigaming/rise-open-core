<section class="emeraldShelf" aria-labelledby="emerald-heading-{{ $shelfId }}" data-emerald-carousel>
    <header>
        <h2 id="emerald-heading-{{ $shelfId }}"><span aria-hidden="true">{{ $icon }}</span>{{ $title }}</h2>
        <a href="{{ $href }}">{{ __('emerald.view_all') }} <span aria-hidden="true">↗</span></a>
        <div class="emeraldShelfControls" data-emerald-controls hidden>
            <button type="button" data-emerald-direction="-1" aria-controls="emerald-track-{{ $shelfId }}" aria-label="{{ __('emerald.previous_games') }}">‹</button>
            <button type="button" data-emerald-direction="1" aria-controls="emerald-track-{{ $shelfId }}" aria-label="{{ __('emerald.next_games') }}">›</button>
        </div>
    </header>
    <ul class="emeraldGameTrack" id="emerald-track-{{ $shelfId }}" data-emerald-track>
        @foreach($games as $game)
            @include('cms.emerald.partials.game')
        @endforeach
    </ul>
</section>
