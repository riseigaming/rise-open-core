<?php

namespace App\Support;

use App\Models\CmsGame;

final class EmeraldCatalogMenu
{
    /**
     * The existing Casino catalog menu determines which type links appear in the
     * lobby, in the same order. Null means the menu group itself is hidden.
     *
     * @return array<string, string>|null
     */
    public static function types(iterable $sidebar, string $catalogUrl): ?array
    {
        $catalog = parse_url($catalogUrl);
        foreach ($sidebar as $item) {
            $parts = self::catalogLink($item['href'], $catalog);
            if ($parts === null || isset($parts['query']) || isset($parts['fragment'])) {
                continue;
            }

            $types = [];
            foreach ($item['children'] ?? [] as $child) {
                $link = self::catalogLink($child['href'], $catalog);
                if ($link === null || isset($link['fragment'])) {
                    continue;
                }

                parse_str($link['query'] ?? '', $query);
                $type = $query['type'] ?? null;
                if (count($query) === 1 && is_string($type) && isset(CmsGame::TYPES[$type])) {
                    $types[$type] ??= $child['text'];
                }
            }

            return $types;
        }

        return null;
    }

    private static function catalogLink(string $href, array $catalog): ?array
    {
        $link = parse_url($href);
        if ($link === false || ($link['path'] ?? null) !== $catalog['path'] || isset($link['user']) || isset($link['pass'])) {
            return null;
        }

        foreach (['scheme', 'host', 'port'] as $part) {
            if (isset($link[$part]) && $link[$part] !== ($catalog[$part] ?? null)) {
                return null;
            }
        }

        return $link;
    }
}
