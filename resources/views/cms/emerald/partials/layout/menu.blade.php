@php
    $user = auth('cms')->user();
    if ($user) {
        $emeraldWalletStatus ??= \App\Support\EmeraldWalletStatus::forUser($user);
    }
    $themeSettings = \App\Settings\ThemeSettings::from($siteSetting ?? null);
    $registrationOpen = \App\Settings\ProductSettings::from($siteSetting ?? null)->registrationOpen();
    $brand = trim((string) data_get($siteSetting, 'translation.site_title')) ?: 'Rise Open Core';
    $logo = $siteSetting?->getPublicLogo();
    $navigation = app(\App\Services\Cms\CmsNavigationService::class);
    $locale = app()->getLocale();
    $sidebar = collect($emeraldSidebar ?? $navigation->sidebar([], $locale));
    $sports = $sidebar->firstWhere('icon', 'sport');
    $casino = $sidebar->firstWhere('icon', 'casino');
    $products = collect([$casino, $sports])->filter();
    $hasCustomSidebar = $navigation->stored('sidebar') !== null;
    $customTopMenu = $navigation->stored('hero') === null ? [] : $navigation->hero($locale);
    $icons = ['home'=>'⌂', 'sport'=>'◈', 'casino'=>'♠', 'promotions'=>'✧', 'learn'=>'☷', 'info'=>'ⓘ', 'account'=>'◉'];
    $globalRailLanguages = collect($activeLanguages ?? [])->filter(fn ($language) => filled(data_get($language, 'code')));
    $globalNormalizeLanguageCode = static function ($value): string {
        $code = strtolower(str_replace('_', '-', trim((string) $value)));
        return ['ing' => 'en', 'esp' => 'es'][$code] ?? (strtok($code, '-') ?: $code);
    };
    $globalRailLocale = $globalNormalizeLanguageCode(session('currentLocale', $locale));
    $languageName = data_get($globalRailLanguages->first(fn ($language) => $globalNormalizeLanguageCode(data_get($language, 'code')) === $globalRailLocale), 'name') ?: strtoupper($globalRailLocale);
@endphp

<aside class="globalDesktopRail emeraldRail" id="global-desktop-rail" aria-label="{{ __('global.main_navigation') }}">
    <div class="globalRailHeader">
        <a class="globalRailBrand" href="{{ route('cms.front.home') }}" aria-label="{{ __('cms_public.shell.home') }}">
            @if($logo)<img src="{{ $logo }}" alt="" width="32" height="32">@else<span class="globalBrandIcon" aria-hidden="true"><span></span></span>@endif
            <span class="globalRailBrandText">{{ $brand }}</span>
        </a>
        <button class="globalRailToggle" type="button" data-global-rail-toggle aria-controls="global-desktop-rail" aria-expanded="true" aria-label="{{ __('global.collapse_navigation') }}"><span aria-hidden="true"></span></button>
    </div>
    <nav class="globalRailNav emeraldRailNav" aria-label="{{ __('global.main_navigation') }}">
        @if($products->isNotEmpty())
            <div class="emeraldProducts">
                @foreach($products as $item)
                    @php
                        $productTitle = $hasCustomSidebar ? $item['text'] : __($item === $casino ? 'emerald.casino' : 'emerald.sports_short');
                        $productSelected = $navigation->isCurrent($item['href']) || ($item === $casino && request()->routeIs('cms.front.home'));
                    @endphp
                    <a class="globalRailLink" href="{{ $item['href'] }}" target="{{ $item['target'] }}" rel="noopener noreferrer"
                       @if($productSelected) data-product-active @endif
                       @if($navigation->isCurrent($item['href'])) aria-current="page" @endif
                       aria-label="{{ $productTitle }}">
                        <span class="emeraldRailIcon" aria-hidden="true">{{ $icons[$item['icon']] }}</span>
                        <span class="globalRailLinkLabel">{{ $productTitle }}</span>
                    </a>
                @endforeach
            </div>
        @endif
        <div class="emeraldRailLinks">
            @foreach($sidebar as $item)
                @continue($item === $sports || ($item === $casino && empty($item['children'])))
                @if(!empty($item['children']))
                    <details class="globalRailDisclosure" @if($item === $casino || collect($item['children'])->contains(fn ($child) => $navigation->isCurrent($child['href']))) open @endif>
                        <summary class="globalRailLink">
                            <span class="emeraldRailIcon" aria-hidden="true">{{ $icons[$item['icon']] ?? '›' }}</span>
                            <span class="globalRailLinkLabel">{{ $item['text'] }}</span>
                        </summary>
                        <div class="globalRailSubnav">
                            @include('cms.global.partials.journey.nav-links',['items'=>$item['children']])
                        </div>
                    </details>
                @else
                    <a class="globalRailLink" href="{{ $item['href'] }}" target="{{ $item['target'] }}" rel="noopener noreferrer"
                       @if($navigation->isCurrent($item['href'])) aria-current="page" @endif aria-label="{{ $item['text'] }}">
                        <span class="emeraldRailIcon" aria-hidden="true">{{ $icons[$item['icon']] ?? '›' }}</span>
                        <span class="globalRailLinkLabel">{{ $item['text'] }}</span>
                    </a>
                @endif
            @endforeach
        </div>
    </nav>
    @if($globalRailLanguages->isNotEmpty())
        <div class="globalRailLanguageCard emeraldRailLanguage" aria-label="{{ __('cms_public.shell.language_selection') }}" data-global-active-language="{{ $globalRailLocale }}">
            <button class="globalRailLanguageTrigger globalCompactAction" type="button" data-global-popover-open="language" aria-controls="global-language-popover" aria-expanded="false"
                    aria-label="{{ __('global.choose_language') }} ({{ $languageName }})">
                <span class="emeraldLanguageName">{{ $languageName }}</span>
                <strong>{{ strtoupper($globalRailLocale) }}</strong>
                <span class="emeraldLanguageChevron" aria-hidden="true">⌄</span>
            </button>
        </div>
    @endif
</aside>

<header class="globalTopShell emeraldHeader">
    <a class="globalMobileBrand" href="{{ route('cms.front.home') }}" aria-label="{{ $brand }}">
        @if($logo)<img src="{{ $logo }}" alt="" width="32" height="32">@else<span class="globalBrandIcon" aria-hidden="true"><span></span></span>@endif
        <strong>{{ $brand }}</strong>
    </a>
    @if($customTopMenu !== [])
        <nav class="globalTopNavigation" aria-label="{{ __('cms_public.shell.quick_navigation') }}">
            @include('cms.global.partials.journey.nav-links',['items'=>$customTopMenu])
        </nav>
    @endif
    <div class="globalTopActions" aria-label="{{ __('cms_public.shell.account_menu') }}">
        <a class="emeraldTopSearch" href="{{ request()->routeIs('cms.front.home') && ($casinoAllowed ?? false) ? '#emerald-search' : route('cms.games.index').'#catalog-search' }}" aria-label="{{ __('catalog.search') }}">
            <span class="emeraldSearchIcon" aria-hidden="true"></span>
        </a>
        <button class="globalIconAction is-mobile-menu" type="button" data-global-sheet-open="menu" aria-label="{{ __('cms_public.shell.open_menu') }}"><span class="globalNavGlyph is-more" aria-hidden="true"></span></button>
        @if($themeSettings->topbarFullscreenVisible())<button class="globalIconAction" type="button" data-global-fullscreen-toggle aria-label="{{ __('global.toggle_fullscreen') }}"><span class="globalFullscreenGlyph" aria-hidden="true"></span></button>@endif
        @if($user)
            <a class="globalWalletAction emeraldWalletAction" href="{{ route('cms.wallet.index') }}" data-wallet-state="{{ $emeraldWalletStatus->state }}">
                <span>
                    <small>{{ __('emerald.wallet_states.'.$emeraldWalletStatus->state) }}</small>
                    @if($emeraldWalletStatus->balance !== null)<strong dir="ltr">{{ $emeraldWalletStatus->balance }}</strong>@endif
                </span>
            </a>
            <a class="globalAccountAction" href="{{ route('cms.front.sessions') }}" data-global-account-open aria-label="{{ $user->username }}" aria-controls="global-account-sheet" aria-expanded="false"><span class="globalAccountAvatar" aria-hidden="true"></span><span>{{ $user->username }}</span></a>
            @if($themeSettings->topbarLogoutVisible())<a class="globalIconAction" href="{{ route('cms.logout') }}" aria-label="{{ __('cms_public.shell.logout') }}"><span class="globalLogoutGlyph" aria-hidden="true"></span></a>@endif
        @else
            <a class="globalTextAction" href="{{ route('cms.login') }}" data-global-auth-open="login">{{ __('global.log_in') }}</a>
            @if($registrationOpen)<a class="globalPrimaryAction emeraldRegisterAction" href="{{ route('cms.register') }}" data-global-auth-open="register">{{ __('cms_public.auth.register_cta') }}</a>@endif
        @endif
    </div>
</header>

<nav class="globalMobileBottomNav" data-global-mobile-dock aria-label="{{ __('cms_public.shell.mobile_quick_menu') }}">
    @foreach($sidebar->take(4) as $item)
        <a class="globalMobileNavLink @if($navigation->isCurrent($item['href'])) is-active @endif" href="{{ $item['href'] }}"
           target="{{ $item['target'] }}" rel="noopener noreferrer" @if($navigation->isCurrent($item['href'])) aria-current="page" @endif>
            <span class="emeraldDockIcon" aria-hidden="true">{{ $icons[$item['icon']] ?? '›' }}</span><span>{{ $item['text'] }}</span>
        </a>
    @endforeach
    <button class="globalMobileNavLink" type="button" data-global-sheet-open="menu" aria-label="{{ __('cms_public.shell.open_menu') }}"><span class="globalNavGlyph is-more" aria-hidden="true"></span><span>{{ __('cms_public.common.more') }}</span></button>
</nav>

@include('cms.global.partials.layout.language-popover')
