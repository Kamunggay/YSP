<?php

namespace App\Http\Resources;

use App\Models\SupplierFollowup;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin SupplierFollowup */
class SupplierFollowupResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return $this->only([
            'id', 'chapter_id', 'version', 'material_version', 'kind',
            ...SupplierFollowup::LINKS, 'status', 'reason', 'prepared_by', 'last_contact',
        ]) + [
            'updated_at' => $this->updated_at->toISOString(),
            'resolution' => $this->resolution_json,
        ];
    }
}
