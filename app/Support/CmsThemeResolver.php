<?php

namespace App\Support;

use Illuminate\Support\Facades\View;

final class CmsThemeResolver
{
    public const LEGACY_DEFAULT_THEME = 'global';
    public const NEUTRAL_DEFAULT_THEME = 'global';
    public const FALLBACK_THEME = 'global';

    public const EMERALD_THEME = 'emerald';
    public const INSTALL_DEFAULT_THEME = self::EMERALD_THEME;

    private const SUPPORTED_THEMES = [
        'global' => [
            'key' => 'global', 'label' => 'Global', 'physical_namespace' => 'global',
            'status' => 'candidate', 'capability_profile' => 'global',
            'activation_ready' => false, 'preview_image' => null, 'inherits_global' => false,
            'theme_color' => '#0b1017', 'stylesheets' => [], 'scripts' => [],
        ],
        self::EMERALD_THEME => [
            'key' => self::EMERALD_THEME, 'label' => 'Emerald', 'physical_namespace' => self::EMERALD_THEME,
            'status' => 'candidate', 'capability_profile' => 'global',
            'activation_ready' => false, 'preview_image' => 'cms-assets/themes/emerald/portal.webp',
            'inherits_global' => true, 'theme_color' => '#081d20',
            'stylesheets' => ['cms-assets/themes/emerald/emerald.css'],
            'scripts' => ['cms-assets/themes/emerald/lobby.js'],
        ],
    ];
    private const REQUIRED_LOGICAL_VIEWS = ['index', 'home', 'promotions', 'promotion-detail', 'sessions', 'information', 'auth.layout', 'auth.edit-password', 'auth.password-forgot', 'auth.password-reset', 'partials.layout.menu', 'partials.layout.footer', 'partials.layout.auth-sheet', 'partials.layout.account-sheet', 'partials.layout.utility-sheets', 'partials.layout.hero-slider', 'content.terms-conditions', 'content.privacy-policy', 'content.betting-rules', 'content.responsible-gaming', 'content.cookie', 'content.provably-fair'];

    public static function normalize(?string $theme): string
    {
        $theme = trim((string) $theme);

        return $theme !== '' ? $theme : self::NEUTRAL_DEFAULT_THEME;
    }

    public static function physicalNamespace(?string $theme): string
    {
        return self::requireDefinition($theme)['physical_namespace'];
    }

    public static function supportedThemeKeys(): array
    {
        return array_keys(self::SUPPORTED_THEMES);
    }

    public static function supportedThemes(): array
    {
        return array_values(self::SUPPORTED_THEMES);
    }

    public static function themeDefinition(?string $theme): ?array
    {
        $normalizedTheme = strtolower(self::normalize($theme));

        if ($normalizedTheme === self::LEGACY_DEFAULT_THEME) {
            $normalizedTheme = self::NEUTRAL_DEFAULT_THEME;
        }

        return self::SUPPORTED_THEMES[$normalizedTheme] ?? null;
    }

    private static function requireDefinition(?string $theme): array
    {
        return self::themeDefinition($theme)
            ?? throw new \InvalidArgumentException('Unknown B1 theme.');
    }

    public static function capabilityProfile(?string $theme): ?string
    {
        $definition = self::themeDefinition($theme);

        return is_array($definition) && filled($definition['capability_profile'] ?? null)
            ? (string) $definition['capability_profile']
            : null;
    }

    public static function isActivationReady(?string $theme): bool
    {
        return (bool) (self::themeDefinition($theme)['activation_ready'] ?? false);
    }

    public static function assertActivationReady(?string $theme): void
    {
        $definition = self::themeDefinition($theme);

        if (! is_array($definition)) {
            throw new \InvalidArgumentException('Theme is not declared in the supported theme registry.');
        }

        if ($definition['key'] !== self::NEUTRAL_DEFAULT_THEME
            && ! self::isActivationReady($theme) && ! self::isLocalDevelopmentPreviewAllowed($theme)) {
            throw new \InvalidArgumentException('Theme has not passed the production launch-readiness gate.');
        }
    }

    public static function isLocalDevelopmentPreviewAllowed(?string $theme): bool
    {
        $connection = (string) config('database.default');
        $host = (string) config("database.connections.{$connection}.host");

        return self::themeDefinition($theme) !== null
            && app()->environment('local')
            && in_array($host, ['127.0.0.1', 'localhost', '::1'], true);
    }

    public static function supportedThemePublicKey(?string $theme): string
    {
        return self::requireDefinition($theme)['key'];
    }

    public static function resolveExistingPhysicalNamespace(?string $theme): string
    {
        $namespace = self::physicalNamespace($theme);
        self::viewName('index', $namespace);

        return $namespace;
    }

    public static function bootPhysicalNamespace(?string $theme): string
    {
        try {
            self::assertActivationReady($theme);

            return self::resolveExistingPhysicalNamespace($theme);
        } catch (\InvalidArgumentException $exception) {
            return self::resolveExistingPhysicalNamespace(self::FALLBACK_THEME);
        }
    }

    public static function activePhysicalNamespace(): string
    {
        return app()->bound('cms.activeTheme') ? app('cms.activeTheme') : self::NEUTRAL_DEFAULT_THEME;
    }

    public static function themeViewName(string $viewPath, ?string $theme = null): string
    {
        return 'cms.'.self::physicalNamespace($theme).".$viewPath";
    }

    public static function frontendComposerTargets(string $viewPath, ?string $theme = null): array
    {
        $physicalNamespace = $theme === null ? self::activePhysicalNamespace() : self::physicalNamespace($theme);

        return array_values(array_unique([
            self::themeViewName($viewPath, $physicalNamespace),
            self::themeViewName($viewPath, self::LEGACY_DEFAULT_THEME),
        ]));
    }

    public static function viewName(string $viewPath, ?string $theme = null): string
    {
        $theme ??= self::activePhysicalNamespace();
        $name = self::themeViewName($viewPath, $theme);
        if (View::exists($name)) {
            return $name;
        }

        if (self::themeDefinition($theme)['inherits_global']) {
            $name = self::themeViewName($viewPath, self::FALLBACK_THEME);
            if (View::exists($name)) {
                return $name;
            }
        }

        throw new \RuntimeException('Required CMS view is missing: '.$viewPath);
    }

    public static function requiredLogicalViews(): array
    {
        return self::REQUIRED_LOGICAL_VIEWS;
    }

    public static function missingRequiredViews(?string $theme): array
    {
        $physicalNamespace = self::physicalNamespace($theme);

        return array_values(array_filter(self::REQUIRED_LOGICAL_VIEWS, function (string $viewPath) use ($physicalNamespace): bool {
            try {
                self::viewName($viewPath, $physicalNamespace);

                return false;
            } catch (\RuntimeException $exception) {
                return true;
            }
        }));
    }

    public static function hasRequiredViews(?string $theme): bool
    {
        return self::missingRequiredViews($theme) === [];
    }
}
