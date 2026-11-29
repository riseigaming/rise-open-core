<?php

namespace Tests\Unit;

use App\Services\Cms\CmsNavigationService;
use App\Support\CmsThemeResolver;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Application;
use PHPUnit\Framework\TestCase;

final class CmsThemeResolverTest extends TestCase
{
    private Application $app;

    protected function setUp(): void
    {
        parent::setUp();
        $this->app = require dirname(__DIR__, 2).'/bootstrap/app.php';
        $this->app->make(Kernel::class)->bootstrap();
    }

    protected function tearDown(): void
    {
        restore_error_handler();
        restore_exception_handler();
        parent::tearDown();
    }

    public function test_emerald_overrides_the_lobby_and_inherits_required_global_views(): void
    {
        $this->app->instance('cms.activeTheme', 'emerald');

        self::assertSame('cms.emerald.home', CmsThemeResolver::viewName('home'));
        self::assertSame('cms.emerald.partials.layout.menu', CmsThemeResolver::viewName('partials.layout.menu'));
        self::assertSame('cms.global.partials.layout.menu', CmsThemeResolver::viewName('partials.layout.menu', 'global'));
        self::assertSame('cms.global.auth.password-reset', CmsThemeResolver::viewName('auth.password-reset'));
        self::assertSame([], CmsThemeResolver::missingRequiredViews('emerald'));
        self::assertSame(['cms.emerald.index', 'cms.global.index'], CmsThemeResolver::frontendComposerTargets('index'));
    }

    public function test_emerald_can_only_activate_with_the_existing_local_preview_policy(): void
    {
        $this->app->instance('env', 'production');
        config(['database.default' => 'mysql', 'database.connections.mysql.host' => '127.0.0.1']);

        self::assertSame('global', CmsThemeResolver::bootPhysicalNamespace('emerald'));
        self::assertSame('global', CmsThemeResolver::bootPhysicalNamespace('unknown-theme'));

        $this->app->instance('env', 'local');
        self::assertSame('emerald', CmsThemeResolver::bootPhysicalNamespace(CmsThemeResolver::INSTALL_DEFAULT_THEME));
        self::assertSame('global', CmsThemeResolver::bootPhysicalNamespace(CmsThemeResolver::LEGACY_DEFAULT_THEME));
        self::assertSame('global', CmsThemeResolver::bootPhysicalNamespace(null));

        config(['database.connections.mysql.host' => 'remote.invalid']);
        self::assertSame('global', CmsThemeResolver::bootPhysicalNamespace('emerald'));
    }

    public function test_navigation_names_reserve_existing_global_records(): void
    {
        $navigation = new CmsNavigationService();

        self::assertSame('global_sidebar', $navigation->scopeName('sidebar', 'global'));
        self::assertSame('emerald_sidebar', $navigation->scopeName('sidebar', 'emerald'));
        self::assertSame('emerald_hero', $navigation->scopeName('hero', 'emerald'));
        self::assertNull($navigation->scopeName('sidebar', '../global'));
    }
}
