@extends('cms.global.index')

@section('pageContent')
    <div class="emeraldLobby" data-emerald-lobby>
        <h1 class="emeraldSrOnly">{{ __('emerald.hero_title') }}</h1>
        @include('cms.emerald.partials.highlights')

        @if($casinoAllowed)
            @include('cms.emerald.partials.catalog-bar')

            @if($lobbyResults !== null)
                <section class="emeraldResults" aria-labelledby="emerald-results-title">
                    <header>
                        <h2 id="emerald-results-title">{{ __('journey.results', ['count' => $lobbyResults->total()]) }}</h2>
                        <a href="{{ route('cms.front.home') }}#emerald-catalog">{{ __('journey.reset') }}</a>
                    </header>
                    @if($lobbyResults->isNotEmpty())
                        <ul class="emeraldResultsGrid">
                            @foreach($lobbyResults as $game)
                                @include('cms.emerald.partials.game')
                            @endforeach
                        </ul>
                        {{ $lobbyResults->links() }}
                    @else
                        <p class="emeraldEmpty" role="status">{{ __('catalog.empty') }}</p>
                    @endif
                </section>
            @else
                @if($lobbyGames->isNotEmpty())
                    @include('cms.emerald.partials.shelf', ['shelfId' => 'all', 'title' => __('catalog.all_games'), 'icon' => '▦', 'games' => $lobbyGames->take(12), 'href' => route('cms.games.index')])
                    @php
                        $gamesByType = $lobbyGames->groupBy('game_type');
                    @endphp
                    @foreach($lobbyCategoryTypes ?? [] as $type => $label)
                        @php
                            $games = $gamesByType->get($type, collect());
                        @endphp
                        @if($games->isNotEmpty() && $games->count() !== $lobbyGames->count())
                            @include('cms.emerald.partials.shelf', ['shelfId' => $type, 'title' => $label, 'icon' => $type === 'table' ? '♠' : '✧', 'games' => $games->take(12), 'href' => route('cms.front.home', ['type' => $type]).'#emerald-catalog'])
                        @endif
                    @endforeach
                @elseif($catalogGames->isEmpty())
                    <p class="emeraldEmpty" role="status">{{ __('catalog.empty') }}</p>
                @endif
                @if($catalogGames->isNotEmpty())
                    @include('cms.emerald.partials.shelf', ['shelfId' => 'featured', 'title' => __('catalog.featured'), 'icon' => '✦', 'games' => $catalogGames, 'href' => route('cms.front.home', ['collection' => 'featured']).'#emerald-catalog'])
                @endif
            @endif
        @endif
    </div>
@endsection
