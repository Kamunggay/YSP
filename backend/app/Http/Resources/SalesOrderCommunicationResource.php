<?php

namespace App\Http\Resources;

use App\Models\SalesOrderCommunication;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin SalesOrderCommunication */
class SalesOrderCommunicationResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return self::serialize($this->resource);
    }

    public static function serialize(SalesOrderCommunication $comm): array
    {
        return [
            'id' => $comm->id,
            'chapter_id' => $comm->chapter_id,
            'so_id' => $comm->so_id,
            'channel' => $comm->channel,
            'purpose' => $comm->purpose,
            'outcome' => $comm->outcome,
            'communicated_at' => RepfResource::instant($comm->communicated_at),
            'officer' => $comm->officer_json,
            'summary' => $comm->summary,
            'next_follow_up_at' => $comm->next_follow_up_at ? RepfResource::instant($comm->next_follow_up_at) : null,
            'clears_expiry_alert' => (bool) $comm->clears_expiry_alert,
            'version' => (int) $comm->version,
            'material_version' => (int) $comm->material_version,
            'created_at' => RepfResource::instant($comm->created_at),
        ];
    }
}
