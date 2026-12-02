@php
    $categoryFilters = array_intersect_key($lobbyFilters, array_flip(['provider', 'q']));
    $categories = [
        ['title' => __('catalog.all_games'), 'icon' => '▦', 'params' => []],
        ['title' => __('emerald.recent'), 'icon' => '◷', 'params' => ['collection' => 'recent']],
    ];
    if ($catalogGames->isNotEmpty()) {
        $categories[] = ['title' => __('catalog.featured'), 'icon' => '✦', 'params' => ['collection' => 'featured']];
    }
    $typeIcons = ['slot'=>'✧', 'live'=>'◉', 'table'=>'♠', 'instant'=>'ϟ'];
    foreach ($lobbyCategoryTypes ?? [] as $type => $label) {
        $categories[] = ['title' => $label, 'icon' => $typeIcons[$type] ?? '◇', 'params' => ['type' => $type]];
    }
    $activeCategory = array_intersect_key($lobbyFilters, array_flip(['type', 'collection']));
@endphp
<div class="emeraldCatalogBar" id="emerald-catalog" @if($lobbyCategoryTypes === null) data-search-only @endif>
    @if($lobbyCategoryTypes !== null)
    <nav class="emeraldCategories" aria-label="{{ __('journey.categories') }}">
        @foreach($categories as $category)
            <a href="{{ route('cms.front.home', $category['params'] + $categoryFilters) }}#emerald-catalog"
               @if($category['params'] === $activeCategory) aria-current="page" @endif>
                <span aria-hidden="true">{{ $category['icon'] }}</span>
                <strong>{{ $category['title'] }}</strong>
            </a>
        @endforeach
    </nav>
    @endif
    <form class="emeraldSearch" method="get" action="{{ route('cms.front.home') }}#emerald-catalog" role="search">
        @foreach($activeCategory as $name => $value)
            <input type="hidden" name="{{ $name }}" value="{{ $value }}">
        @endforeach
        <div class="emeraldSearchField">
            <input id="emerald-search" name="q" type="search" maxlength="100" value="{{ $lobbyFilters['q'] ?? '' }}"
                   aria-label="{{ __('catalog.search') }}" placeholder="{{ __('catalog.search') }}">
            <button type="submit" aria-label="{{ __('catalog.filter') }}"><span class="emeraldSearchIcon" aria-hidden="true"></span></button>
        </div>
        <select name="provider" aria-label="{{ __('catalog.all_providers') }}">
            <option value="">{{ __('catalog.all_providers') }}</option>
            @foreach($providers as $provider)
                <option value="{{ $provider->id }}" @selected((int) ($lobbyFilters['provider'] ?? 0) === $provider->id)>{{ $provider->name }}</option>
            @endforeach
        </select>
    </form>
</div>
