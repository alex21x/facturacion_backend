<?php

namespace App\Http\Requests\Restaurant;

use App\Http\Requests\Api\ApiFormRequest;

class UpsertKitchenPrinterRequest extends ApiFormRequest
{
    public function rules(): array
    {
        return [
            'branch_id' => 'required|integer|min:1',
            'name' => 'required|string|max:120',
            'kitchen_code' => 'required|string|max:40|regex:/^[A-Z0-9_-]+$/i',
            'connection_type' => 'required|string|in:NETWORK,LOCAL_AGENT',
            'host' => 'nullable|string|max:255',
            'port' => 'nullable|integer|min:1|max:65535',
            'is_enabled' => 'sometimes|boolean',
        ];
    }
}
