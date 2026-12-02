@php
    $media = 'cms-assets/themes/emerald/';
    $slides = \App\Support\CmsHomepageSlides::from($sliders)->map(fn ($slide) => $slide + [
        'label' => __('global.b1.highlights'), 'action' => __('global.explore'), 'variant' => 'highlight',
    ]);
    $promotions = $lobbyPromotions->map(fn ($promo) => [
        'label' => __('cms_public.promotions.title'), 'title' => $promo->translation->listing_title,
        'image' => filled($promo->thumbnail) ? $promo->getThumbnail() : asset($media.'trophy.webp'),
        'href' => route('cms.promotions.detail', $promo->id), 'action' => __('global.explore'), 'variant' => 'promotion',
    ]);
    $cards = $slides->concat($promotions);
@endphp
@if($cards->isNotEmpty())
<section class="emeraldHighlights" aria-label="{{ __('global.b1.highlights') }}" data-emerald-carousel>
    <ul id="emerald-banner-track" class="emeraldBannerTrack" data-emerald-track style="--emerald-banner-count: {{ min(4, $cards->count()) }}">
        @foreach($cards as $card)
            <li class="emeraldBanner" data-variant="{{ $card['variant'] }}">
                <picture>
                    @if(filled($card['mobile'] ?? null))<source media="(max-width: 560px)" srcset="{{ $card['mobile'] }}">@endif
                    @if(filled($card['tablet'] ?? null))<source media="(max-width: 900px)" srcset="{{ $card['tablet'] }}">@endif
                    <img src="{{ $card['image'] }}" alt="" loading="{{ $loop->index < 4 ? 'eager' : 'lazy' }}" decoding="async">
                </picture>
                <div class="emeraldBannerCopy">
                    <span>{{ $card['label'] }}</span>
                    @if(filled($card['title']))<h2>{{ $card['title'] }}</h2>@endif
                    @if(filled($card['description'] ?? null))<p>{{ $card['description'] }}</p>@endif
                    @if(filled($card['href']))<a class="emeraldBannerAction" href="{{ $card['href'] }}">{{ $card['action'] }} <span aria-hidden="true">↗</span></a>@endif
                </div>
            </li>
        @endforeach
    </ul>
    <div class="emeraldBannerControls" data-emerald-controls hidden>
        <button type="button" data-emerald-direction="-1" aria-controls="emerald-banner-track" aria-label="{{ __('emerald.previous_slide') }}">‹</button>
        <button type="button" data-emerald-direction="1" aria-controls="emerald-banner-track" aria-label="{{ __('emerald.next_slide') }}">›</button>
    </div>
</section>
@endif
