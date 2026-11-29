<?php

namespace App\Support;

use App\Models\CmsSiteSetting;
use App\Models\CmsSiteSettingTranslation;
use App\Models\CmsThemeSetting;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Facades\Schema;

class CmsThemeSettingOverlay
{
    public function apply(?CmsSiteSetting $setting, ?string $theme = null): ?CmsSiteSetting
    {
        if (! $setting) {
            return null;
        }

        $themeKey = CmsThemeResolver::supportedThemePublicKey($theme
            ?? CmsThemeResolver::bootPhysicalNamespace($setting->getAttribute('active_theme')));
        if (! $this->themeSettingsTableAvailable()) {
            return $setting;
        }

        $themeSetting = CmsThemeSetting::query()->where('theme_key', $themeKey)->first();
        if (! $themeSetting) {
            return $setting;
        }

        $setting->setAttribute('accent_preset', CmsThemeSetting::normalizeAccentPreset($themeSetting->accent_preset));
        $this->applyLogo($setting, $themeSetting);
        $this->applyCurrentTranslation($setting, $themeSetting);
        $this->applyLoadedTranslations($setting, $themeSetting);

        return $setting;
    }

    private function applyLogo(CmsSiteSetting $setting, CmsThemeSetting $themeSetting): void
    {
        $logo = trim((string) $themeSetting->getAttribute('logo'));
        if ($logo !== '') {
            $setting->setAttribute('logo', $logo);
            $setting->setAttribute('theme_scoped_logo_applied', true);
        }
    }

    private function applyCurrentTranslation(CmsSiteSetting $setting, CmsThemeSetting $themeSetting): void
    {
        if (! $setting->relationLoaded('translation')) {
            return;
        }

        $translation = $setting->getRelation('translation');
        $languageId = (int) ($translation?->cms_language_id ?? session('currentLanguageId', 1));
        $overrides = $themeSetting->translationForLanguageId($languageId);
        if ($translation === null && $overrides === []) {
            return;
        }

        $setting->setRelation('translation', $this->translatedCopy(
            $translation ?? $this->newTranslation($setting, $languageId),
            $overrides
        ));
    }

    private function applyLoadedTranslations(CmsSiteSetting $setting, CmsThemeSetting $themeSetting): void
    {
        if (! $setting->relationLoaded('translations')) {
            return;
        }

        $translations = $setting->getRelation('translations');
        if (! $translations instanceof EloquentCollection) {
            return;
        }

        $translations = $translations->keyBy('cms_language_id');
        foreach (array_keys($themeSetting->translations ?? []) as $languageId) {
            $translations[$languageId] ??= $this->newTranslation($setting, (int) $languageId);
        }

        $setting->setRelation('translations', $translations->map(fn (CmsSiteSettingTranslation $translation) =>
            $this->translatedCopy($translation, $themeSetting->translationForLanguageId((int) $translation->cms_language_id))
        )->values());
    }

    private function newTranslation(CmsSiteSetting $setting, int $languageId): CmsSiteSettingTranslation
    {
        return new CmsSiteSettingTranslation([
            'cms_setting_id' => $setting->getKey(),
            'cms_language_id' => $languageId,
        ]);
    }

    private function translatedCopy(CmsSiteSettingTranslation $translation, array $overrides): CmsSiteSettingTranslation
    {
        $copy = $translation->replicate();
        $copy->exists = $translation->exists;
        $copy->setAttribute($translation->getKeyName(), $translation->getKey());

        foreach (['site_title', 'site_description'] as $attribute) {
            $value = trim((string) ($overrides[$attribute] ?? ''));
            if ($value !== '') {
                $copy->setAttribute($attribute, $value);
            }
        }

        return $copy;
    }

    private function themeSettingsTableAvailable(): bool
    {
        try {
            return Schema::hasTable('cms_theme_settings');
        } catch (\Throwable $exception) {
            return false;
        }
    }
}
