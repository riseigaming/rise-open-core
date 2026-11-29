@php
    $selectedPlacement = $selectedPlacement ?? \App\Models\CmsSlider::PLACEMENT_HOME;
    $placementLabels = $placementLabels ?? [
        \App\Models\CmsSlider::PLACEMENT_HOME => __('admin.navigation.dashboard'),
    ];
@endphp

<div class="mb-3">
    <nav class="nav nav-pills mb-2" aria-label="{{ __('emerald.theme_content') }}">
        @foreach(\App\Support\CmsThemeResolver::supportedThemes() as $theme)
            <a class="nav-link @if($theme['key'] === $selectedThemeScope) active @endif"
               @if($theme['key'] === $selectedThemeScope) aria-current="page" @endif
               href="{{ route($selectedPlacement === 'archive' ? 'cms.admin.sliders.archive' : 'cms.admin.sliders.index', ['theme' => $theme['key']]) }}">{{ $theme['label'] }}</a>
        @endforeach
    </nav>
    <ul class="nav nav-tabs">
        @foreach($placementLabels as $placementKey => $placementLabel)
            <li class="nav-item">
                <a class="nav-link {{ $selectedPlacement === $placementKey ? 'active' : '' }}"
                   href="{{ route('cms.admin.sliders.index', ['placement' => $placementKey, 'theme' => $selectedThemeScope]) }}">
                    {{ __('admin_extra.2d9faadc2657', ['value1' => $placementLabel]) }}
                </a>
            </li>
        @endforeach
        <li class="nav-item">
            <a class="nav-link {{ $selectedPlacement === 'archive' ? 'active' : '' }}"
               href="{{ route('cms.admin.sliders.archive', ['theme' => $selectedThemeScope]) }}">
                {{ __('admin.copy.archive') }}
            </a>
        </li>
    </ul>
</div>
