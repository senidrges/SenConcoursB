<?php

namespace App\Http\Controllers\Api;

use App\Models\TypeConcours;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;

class TypeConcoursController extends CatalogueController
{
    protected function model(): string
    {
        return TypeConcours::class;
    }

    protected function rules(Request $request, ?Model $item): array
    {
        return [
            'name' => [$item ? 'sometimes' : 'required', 'string', 'max:255'],
            'description' => ['nullable', 'string', 'max:2000'],
            'icon_name' => ['sometimes', 'string', 'max:64'],
            'icon_color' => ['sometimes', 'hex_color'],
            'is_active' => ['sometimes', 'boolean'],
            'display_order' => ['sometimes', 'integer'],
        ];
    }
}
