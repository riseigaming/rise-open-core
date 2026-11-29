@php
    $globalHeroScope = 'home';
    $globalHeroFallbackHref = route('cms.promotions');

    $globalHeroSlides = \App\Support\CmsHomepageSlides::from($sliders ?? []);
@endphp

<section class="globalFeatureHero is-{{ $globalHeroScope }}"
         data-global-hero-slider
         data-global-slider-scope="{{ $globalHeroScope }}"
         aria-label="{{ trans('global.b1.highlights') }}">
    @forelse($globalHeroSlides as $index => $slide)
        <article class="globalFeatureSlide {{ $index === 0 ? 'is-active' : '' }}"
                 data-global-slide
                 data-global-slide-index="{{ $index }}"
                 @if($index !== 0) hidden @endif>
            <img src="{{ $slide['image'] }}" alt="" loading="{{ $index === 0 ? 'eager' : 'lazy' }}" decoding="async">
            @if(filled($slide['title']) || filled($slide['description']) || filled($slide['href']))
                <div class="globalFeatureSlideCopy">
                    @if(filled($slide['title']))
                        <h2>{{ $slide['title'] }}</h2>
                    @endif
                    @if(filled($slide['description']))
                        <p>{{ $slide['description'] }}</p>
                    @endif
                    @if(filled($slide['href']))
                        <a class="globalPrimaryAction" href="{{ $slide['href'] }}">{{ trans('global.explore') }}</a>
                    @endif
                </div>
            @endif
        </article>
    @empty
        <div class="globalFeatureHeroEmpty">
            <span class="globalEyebrow">{{ trans('global.one_account_clear_access') }}</span>
            <h2>{{ trans('global.b1.home_title') }}</h2>
            <p>{{ trans('global.b1.home_description') }}</p>
            <a class="globalSecondaryAction" href="{{ $globalHeroFallbackHref }}">{{ trans('global.view_current_offers') }}</a>
        </div>
    @endforelse

    @if($globalHeroSlides->count() > 1)
        <div class="globalFeatureHeroControls" aria-label="Slider controls">
            <button type="button" data-global-slider-previous aria-label="Previous slide">&larr;</button>
            <span data-global-slider-status aria-live="polite">1 / {{ $globalHeroSlides->count() }}</span>
            <button type="button" data-global-slider-next aria-label="Next slide">&rarr;</button>
        </div>
    @endif
</section>
