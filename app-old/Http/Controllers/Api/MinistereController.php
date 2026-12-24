<?php

namespace App\Http\Controllers\Api;

use App\Models\Ministere;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;

class MinistereController extends CatalogueController
{
    protected function model(): string
    {
        return Ministere::class;
    }

    protected function rules(Request $request, ?Model $item): array
    {
        return [
            'name' => [$item ? 'sometimes' : 'required', 'string', 'max:255'],
            'description' => ['nullable', 'string', 'max:2000'],
            'is_active' => ['sometimes', 'boolean'],
            'display_order' => ['sometimes', 'integer'],
        ];
    }
}
