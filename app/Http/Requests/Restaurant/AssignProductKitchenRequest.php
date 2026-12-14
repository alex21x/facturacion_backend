<?php

namespace App\Http\Requests\Restaurant;

use App\Http\Requests\Api\ApiFormRequest;

class AssignProductKitchenRequest extends ApiFormRequest
{
    public function rules(): array
    {
        return [
            'product_id' => 'required|integer|min:1',
            'printer_id' => 'required|integer|min:1',
            'kitchen_code' => 'required|string|max:40|regex:/^[A-Z0-9_-]+$/i',
        ];
    }
}
