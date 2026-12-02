<?php

namespace Tests\Unit;

use App\Support\EmeraldCatalogMenu;
use PHPUnit\Framework\TestCase;

final class EmeraldCatalogMenuTest extends TestCase
{
    public function test_existing_menu_labels_and_order_control_the_lobby_categories(): void
    {
        $catalog = 'http://127.0.0.1:58698/casino';
        $sidebar = [
            ['href' => '/cms/promotions', 'children' => []],
            ['href' => $catalog, 'children' => [
                ['href' => '/casino?type=table', 'text' => 'Masa'],
                ['href' => $catalog.'?type=slot', 'text' => 'Slot'],
                ['href' => 'https://other.example/casino?type=live', 'text' => 'External'],
                ['href' => 'http://127.0.0.1:12345/casino?type=live', 'text' => 'Another site'],
                ['href' => '/casino?type[]=instant', 'text' => 'Invalid'],
                ['href' => '/casino?type=slot', 'text' => 'Duplicate'],
                ['href' => '/casino#catalog-providers', 'text' => 'Providers'],
            ]],
        ];

        self::assertSame(['table' => 'Masa', 'slot' => 'Slot'], EmeraldCatalogMenu::types($sidebar, $catalog));
    }

    public function test_an_absent_catalog_group_and_an_empty_group_have_distinct_meanings(): void
    {
        $catalog = 'http://127.0.0.1:58698/casino';

        self::assertNull(EmeraldCatalogMenu::types([['href' => '/']], $catalog));
        self::assertSame([], EmeraldCatalogMenu::types([['href' => $catalog, 'children' => []]], $catalog));
    }
}
