@if($globalRailLanguages->isNotEmpty())
    <div class="globalPopoverLayer is-language-origin" id="global-language-popover" data-global-language-popover data-global-popover="language" data-global-motion-state="closed" hidden>
        <button class="globalPopoverBackdrop" type="button" tabindex="-1" data-global-popover-close aria-label="{{ trans('cms_public.common.close') }}"></button>
        <section class="globalPopoverPanel globalSheetPanel is-compact is-language" role="dialog" aria-modal="false" aria-labelledby="global-language-popover-title">
            <header class="globalSheetHeader">
                <div>
                    <span class="globalEyebrow">{{ trans('cms_public.shell.language') }}</span>
                    <h2 id="global-language-popover-title">{{ trans('global.choose_language') }}</h2>
                </div>
                <button class="globalSheetClose" type="button" data-global-popover-close aria-label="{{ trans('cms_public.common.close') }}">&times;</button>
            </header>
            <nav class="globalGrid globalGrid--1" aria-label="{{ trans('cms_public.shell.languages_title') }}">
                @foreach($globalRailLanguages as $language)
                    @php($globalRailPopoverRouteCode = strtolower(trim((string) data_get($language, 'code'))))
                    @php($globalRailPopoverLanguageCode = $globalNormalizeLanguageCode($globalRailPopoverRouteCode))
                    @php($globalRailPopoverLanguageName = data_get($language, 'name') ?: strtoupper($globalRailPopoverLanguageCode))
                    <a class="globalRouteCard {{ $globalRailLocale === $globalRailPopoverLanguageCode ? 'is-active' : '' }}"
                       href="{{ route('cms.setLanguage', ['languageCode' => $globalRailPopoverRouteCode, 'redirect' => url()->full()]) }}"
                       data-global-language-code="{{ $globalRailPopoverLanguageCode }}"
                       @if($globalRailLocale === $globalRailPopoverLanguageCode) aria-current="true" @endif>
                        <span class="globalNavGlyph is-language" aria-hidden="true"></span>
                        <span><strong>{{ $globalRailPopoverLanguageName }}</strong><small>{{ strtoupper($globalRailPopoverLanguageCode) }}</small></span>
                        <b aria-hidden="true">&rarr;</b>
                    </a>
                @endforeach
            </nav>
        </section>
    </div>
@endif
