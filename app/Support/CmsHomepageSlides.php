<?php

namespace App\Support;

use Illuminate\Support\Collection;

final class CmsHomepageSlides
{
    private static function image(?string $path, ?string $name): ?string
    {
        $name = ltrim(trim((string) $name), '/');
        if ($name === '' || str_contains($name, '..') || preg_match('#^[a-z]+://#i', $name)) {
            return null;
        }

        $path = trim((string) $path, '/');
        if (str_contains($path, '..') || preg_match('#^[a-z]+://#i', $path)) {
            $path = '';
        }

        $candidates = collect([
            $path !== '' ? $path . '/' . $name : null,
            $name,
            'storage/sliders/' . $name,
        ])->filter()->unique();

        foreach ($candidates as $candidate) {
            if (is_file(public_path($candidate))) {
                return $candidate;
            }
        }

        return null;
    }

    public static function variantName(string $desktopImageName, string $variant): string
    {
        $desktopImageName = basename(str_replace('\\', '/', $desktopImageName));
        $parts = pathinfo($desktopImageName);
        $filename = trim(preg_replace('/[^A-Za-z0-9._-]+/', '-', $parts['filename']), '.-_');
        $extension = isset($parts['extension']) ? '.'.$parts['extension'] : '';

        return ($filename ?: 'slider').'-'.$variant.$extension;
    }

    private static function variantUrl(?string $image, string $variant): ?string
    {
        if ($image === null) {
            return null;
        }

        $variantPath = dirname($image).'/'.self::variantName(basename($image), $variant);

        return is_file(public_path($variantPath)) ? '/'.ltrim($variantPath, './') : null;
    }

    public static function from(iterable $sliders): Collection
    {
        return collect($sliders)->map(static function ($slider) {
            $translations = collect(data_get($slider, 'translations', []));
            $currentTranslation = data_get($slider, 'translation');
            $imageTranslation = $translations->first(function ($translation) {
                return self::image(
                    data_get($translation, 'image_path'),
                    data_get($translation, 'image_name')
                ) !== null;
            });
            $image = self::image(data_get($slider, 'image_path'), data_get($slider, 'image_name'))
                ?? self::image(data_get($imageTranslation, 'image_path'), data_get($imageTranslation, 'image_name'));

            $textTranslation = $currentTranslation;
            if (blank(data_get($textTranslation, 'title')) && blank(data_get($textTranslation, 'description'))) {
                $textTranslation = $translations->first(function ($translation) {
                    return filled(data_get($translation, 'title')) || filled(data_get($translation, 'description'));
                }) ?: $currentTranslation ?: $imageTranslation;
            }

            $href = trim((string) data_get($textTranslation, 'url'));
            if ($href !== '' && !B1ContentUrl::allowed($href)) {
                $href = '';
            }

            return [
                'id' => data_get($slider, 'id'),
                'image' => $image ? '/'.$image : null,
                'tablet' => self::variantUrl($image, 'tablet'),
                'mobile' => self::variantUrl($image, 'mobile'),
                'title' => trim((string) data_get($textTranslation, 'title')),
                'description' => trim((string) data_get($textTranslation, 'description')),
                'href' => $href,
            ];
        })->filter(fn (array $slide): bool => filled($slide['image']))->values();
    }
}
