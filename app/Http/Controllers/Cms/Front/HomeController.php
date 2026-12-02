<?php

namespace App\Http\Controllers\Cms\Front;

use App\Http\Controllers\Controller;
use App\Models\CmsPromotion;
use App\Models\CmsSlider;
use App\Services\Games\CatalogReadService;
use App\Services\Cms\CmsNavigationService;
use App\Services\Restrictions\ProductCountryRestrictionGuard;
use App\Support\CatalogFilters;
use App\Support\CmsHomepageDiagnostics;
use App\Support\CmsThemeSliderSelector;
use App\Support\CmsThemeResolver;
use App\Support\EmeraldCatalogMenu;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

class HomeController extends Controller
{
    private const HOME_CACHE_SECONDS = 300;

    public function index(Request $request, CatalogReadService $catalog, ProductCountryRestrictionGuard $countries)
    {
        $data = $this->defaultHomeViewData();
        $data['homepageReadFailures'] = [];
        $data['sliderReadState'] = 'ready';
        $data['sliders'] = $this->readHomepageModule('slider_query', function () use (&$data) {
            $selector = app(CmsThemeSliderSelector::class);
            $suffix = $selector->cacheKeySuffix();
            $key = 'cms_front_home:sliders:' . $this->currentHomeLocaleCacheKey() . ':theme:' . $suffix;
            $cached = Cache::get($key);
            if ($cached !== null) {
                $valid = $cached instanceof Collection && $cached->every(fn ($slider) => $slider instanceof CmsSlider
                    && (int) $slider->status === 1 && $slider->placement === CmsSlider::PLACEMENT_HOME
                    && ($suffix === 'legacy' || $slider->theme_key === $suffix));
                // A stale cached active flag must never resurrect a now-inactive slide.
                if (!$valid || $cached->pluck('id')->all() !== $selector->activeIdsForPlacement(CmsSlider::PLACEMENT_HOME)) {
                    $reason = 'slider_cache_invalid';
                    if ($cached instanceof Collection && $cached->contains(fn ($slider) => $slider instanceof CmsSlider
                        && $suffix !== 'legacy' && $slider->theme_key !== $suffix)) {
                        $reason = 'theme_scope_mismatch';
                    }
                    $data['homepageReadFailures'][] = app(CmsHomepageDiagnostics::class)->report('slider_query', $reason);
                    Cache::forget($key);
                    $cached = null;
                }
            }
            $sliders = $cached ?? $selector->forPlacement(CmsSlider::PLACEMENT_HOME);
            if ($cached === null) {
                Cache::put($key, $sliders, self::HOME_CACHE_SECONDS);
            }
            if ($sliders->isEmpty()) {
                $data['sliderReadState'] = 'no_active_home_sliders';
                $data['homepageReadFailures'][] = app(CmsHomepageDiagnostics::class)->report('slider_query', 'no_active_home_sliders');
            }

            return $sliders;
        }, collect(), $data['homepageReadFailures']);
        if (collect($data['homepageReadFailures'])->contains('reason_code', 'slider_query_failed')) {
            $data['sliderReadState'] = 'slider_query_failed';
        }

        $emerald = CmsThemeResolver::activePhysicalNamespace() === CmsThemeResolver::EMERALD_THEME;
        $promotions = CmsPromotion::query()->with('translation')->publiclyVisible();
        if ($emerald) {
            $data['lobbyPromotions'] = $promotions->where('show_on_homepage_top', true)->orderBy('rank')->orderBy('id')->limit(8)->get();
            $data += $this->emeraldCatalog($request, $catalog, $countries);
        } else {
            $data['topThreePromotions'] = $promotions->orderBy('rank')->orderBy('id')->limit(3)->get();
            $data['catalogGames'] = $catalog->items('home_special_games', auth('cms')->user())->take(8);
        }

        return response(frontView('home', $data))->header('Cache-Control','private, no-store');
    }

    private function emeraldCatalog(Request $request, CatalogReadService $catalog, ProductCountryRestrictionGuard $countries): array
    {
        if (!$countries->decide($request, 'casino')->allowed) {
            return ['casinoAllowed' => false];
        }

        $input = CatalogFilters::validate($request, ['collection' => 'nullable|in:featured,recent']);
        $filters = array_filter($input, static fn ($value) => $value !== null && $value !== '');
        $criteria = array_intersect_key($filters, array_flip(['q', 'provider', 'type']));
        $user = auth('cms')->user();
        $sidebar = app(CmsNavigationService::class)->sidebar([], app()->getLocale());
        $allGames = $catalog->items('casino_all_games', $user);
        $featured = $catalog->items('home_special_games', $user);
        $results = null;

        if ($filters !== []) {
            $surface = ($filters['collection'] ?? null) === 'featured' ? 'home_special_games' : 'casino_all_games';
            $games = $criteria === []
                ? ($surface === 'home_special_games' ? $featured : $allGames)
                : $catalog->items($surface, $user, $criteria);
            if (($filters['collection'] ?? null) === 'recent') {
                $games = $games->sortBy([['created_at', 'desc'], ['id', 'desc']]);
            }
            $page = (int) ($filters['page'] ?? 1);
            $results = new LengthAwarePaginator($games->forPage($page, 24)->values(), $games->count(), 24, $page, [
                'path' => $request->url(),
                'query' => array_diff_key($filters, ['page' => true]),
                'fragment' => 'emerald-catalog',
            ]);
        }

        return [
            'casinoAllowed' => true,
            'emeraldSidebar' => $sidebar,
            'lobbyCategoryTypes' => EmeraldCatalogMenu::types($sidebar, route('cms.games.index')),
            'lobbyGames' => $allGames,
            'catalogGames' => $featured->take(12),
            'providers' => $allGames->concat($featured)->pluck('provider')->unique('id')->sortBy('name'),
            'lobbyFilters' => $filters,
            'lobbyResults' => $results,
        ];
    }

    private function readHomepageModule(string $stage, callable $read, $default, array &$failures)
    {
        try {
            return $read();
        } catch (\Throwable $error) {
            $failures[] = app(CmsHomepageDiagnostics::class)->report($stage,
                $stage === 'slider_query' ? 'slider_query_failed' : 'homepage_module_read_failed', $error);
            return $default;
        }
    }

    private function defaultHomeViewData(): array
    {
        return ['login' => false, 'sliders' => collect(), 'topThreePromotions' => collect()];
    }

    /**
     * The payment-method rail is a logged-in, zero-balance prompt only. Use the
     * canonical wallet projection so linked accounts resolve to the same balance
     * displayed elsewhere in the frontend; fail closed if it cannot be read.
     */

    private function currentHomeLocaleCacheKey(): string
    {
        $locale = Str::lower((string) (session('currentLocale') ?: app()->getLocale() ?: config('app.locale', 'en')));

        return preg_replace('/[^a-z0-9_-]/', '', $locale) ?: 'en';
    }

}
