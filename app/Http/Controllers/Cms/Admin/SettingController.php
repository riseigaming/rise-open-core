<?php

namespace App\Http\Controllers\Cms\Admin;

use App\Helper\LogoUploadHelper;
use App\Http\Controllers\Controller;
use App\Models\CmsLanguage;
use App\Models\CmsSiteSetting;
use App\Models\CmsSiteSettingTranslation;
use App\Models\CmsThemeSetting;
use App\Support\CmsThemeResolver;
use App\Support\CmsThemeSettingOverlay;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class SettingController extends Controller
{

    public function siteSettings(Request $request)
    {
        $input = $request->validate(['content_theme' => ['sometimes', Rule::in(CmsThemeResolver::supportedThemeKeys())]]);
        $activeTheme = CmsThemeResolver::activePhysicalNamespace();
        $contentTheme = $input['content_theme'] ?? $activeTheme;
        $languages = CmsLanguage::query()->where('status', 1)->get()->toArray();
        $setting = CmsSiteSetting::with('translations')->firstOrFail();
        $contentSetting = app(CmsThemeSettingOverlay::class)->apply(clone $setting, $contentTheme);
        return view('cms.admin.settings.site-settings', [
            'languages' => $languages, 'setting' => $contentSetting,
            'transData' => $contentSetting->translations->keyBy('cms_language_id')->toArray(),
            'contentTheme' => $contentTheme, 'activeTheme' => $activeTheme,
            'themes' => CmsThemeResolver::supportedThemes(),
        ]);
    }

    public function updateSiteSettings(Request $request)
    {
        $allowed = ['_token', 'active_theme', 'active_theme_change_intent', 'content_theme', 'logo',
            'register_status', 'account_mail_status', 'homepage_hero_auth_mode', 'mobile_nav_type',
            'topbar_fullscreen_status', 'topbar_logout_status', 'langContent', 'accent_preset'];
        if (array_diff(array_keys($request->all()), $allowed) !== []) {
            return response()->json(['status' => 422, 'message' => 'Unsupported B1 settings field.'], 422);
        }
        $input = $request->validate([
            'active_theme' => ['sometimes', Rule::in(CmsThemeResolver::supportedThemeKeys())],
            'content_theme' => ['sometimes', Rule::in(CmsThemeResolver::supportedThemeKeys())],
            'active_theme_change_intent' => 'sometimes|boolean', 'register_status' => 'sometimes|boolean',
            'account_mail_status' => 'sometimes|in:active,passive',
            'homepage_hero_auth_mode' => 'sometimes|in:login,register', 'mobile_nav_type' => 'sometimes|in:type_1,type_2',
            'topbar_fullscreen_status' => 'sometimes|in:active,passive', 'topbar_logout_status' => 'sometimes|in:active,passive',
            'accent_preset' => ['sometimes', 'required', Rule::in(CmsThemeSetting::ACCENT_PRESETS)],
            'logo' => 'sometimes|file|max:5120', 'langContent' => 'sometimes|array',
            'langContent.*' => 'array:cms_language_id,site_title,site_description',
            'langContent.*.cms_language_id' => 'required|integer|distinct|exists:cms_languages,id',
            'langContent.*.site_title' => 'sometimes|nullable|string|max:255',
            'langContent.*.site_description' => 'sometimes|nullable|string|max:65535',
        ]);
        $activeTheme = CmsThemeResolver::activePhysicalNamespace();
        $newTheme = $input['active_theme'] ?? null;
        $contentTheme = $input['content_theme'] ?? $activeTheme;
        $logo = null;
        try {
            if ($newTheme !== null && $newTheme !== $activeTheme && empty($input['active_theme_change_intent'])) {
                throw new \InvalidArgumentException(__('emerald.confirm_switch'));
            }
            if ($newTheme !== null && !empty($input['active_theme_change_intent'])) {
                CmsThemeResolver::assertActivationReady($newTheme);
            }
            if ($request->hasFile('logo')) {
                $logo = LogoUploadHelper::upload($request->file('logo'), $contentTheme . '-' . Str::uuid(), 'settings/logos', 256, 131);
            }
            \Illuminate\Support\Facades\DB::transaction(function () use ($input, $logo, $newTheme, $contentTheme): void {
                $setting = CmsSiteSetting::query()->lockForUpdate()->firstOrFail();
                $data = array_intersect_key($input, array_flip(['register_status', 'account_mail_status',
                    'homepage_hero_auth_mode', 'mobile_nav_type', 'topbar_fullscreen_status', 'topbar_logout_status']));
                if ($newTheme !== null && !empty($input['active_theme_change_intent'])) {
                    $data['active_theme'] = $newTheme;
                }
                if ($logo !== null && $contentTheme === CmsThemeResolver::NEUTRAL_DEFAULT_THEME) {
                    $data['logo'] = $logo;
                }
                if ($data !== []) {
                    $setting->fill($data)->save();
                }
                if ($logo === null && !isset($input['accent_preset']) && empty($input['langContent'])) {
                    return;
                }
                $theme = CmsThemeSetting::query()->firstOrNew(['theme_key' => $contentTheme]);
                if ($logo !== null) $theme->logo = $logo;
                if (isset($input['accent_preset'])) {
                    $theme->accent_preset = $input['accent_preset'];
                }
                $translations = $theme->translations ?? [];
                foreach ($input['langContent'] ?? [] as $content) {
                    $languageId = (int) $content['cms_language_id'];
                    $values = array_intersect_key($content, array_flip(['site_title', 'site_description']));
                    if ($contentTheme === CmsThemeResolver::NEUTRAL_DEFAULT_THEME) {
                        CmsSiteSettingTranslation::query()->updateOrCreate([
                            'cms_setting_id' => $setting->id, 'cms_language_id' => $languageId,
                        ], $values);
                    }
                    $translations[(string) $languageId] = array_merge($translations[(string) $languageId] ?? [], $values);
                }
                $theme->translations = $translations;
                $theme->save();
            });
            foreach (['siteSetting', 'cms_front_home:site_setting', 'cms_theme_setting:'.$contentTheme] as $key) cache()->forget($key);
            $fresh = CmsSiteSetting::with('translation')->firstOrFail();
            $resolved = CmsThemeResolver::bootPhysicalNamespace($fresh->active_theme);
            app()->instance('cms.activeTheme', $resolved);
            $fresh = app(CmsThemeSettingOverlay::class)->apply($fresh, $resolved);
            app()->instance('cms.siteSetting', $fresh);
            \Illuminate\Support\Facades\View::share('siteSetting', $fresh);
            return response()->json(['status' => 200, 'message' => __('admin.b1.settings_saved')]);
        } catch (\InvalidArgumentException $error) {
            return response()->json(['status' => 422, 'message' => $error->getMessage()], 422);
        } catch (\Throwable $error) {
            \Illuminate\Support\Facades\Log::error('B1 settings persistence failed.', ['exception_class' => get_class($error)]);
            return response()->json(['status' => 500, 'message' => __('admin.copy.unexpected_error')], 500);
        }
    }

}
