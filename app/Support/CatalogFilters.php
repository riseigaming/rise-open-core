<?php

namespace App\Support;

use App\Models\CmsGame;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

final class CatalogFilters
{
    public static function validate(Request $request, array $extra = []): array
    {
        return $request->validate([
            'q' => 'nullable|string|max:100',
            'provider' => 'nullable|integer|exists:providers,id',
            'type' => ['nullable', Rule::in(array_keys(CmsGame::TYPES))],
            'page' => 'nullable|integer|min:1|max:100000',
        ] + $extra);
    }
}
