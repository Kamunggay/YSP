<?php

namespace App\Http\Resources;

use App\Models\Buyer;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin Buyer */
class BuyerResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return self::serialize($this->resource);
    }

    public static function serialize(Buyer $buyer): array
    {
        return [
            'id' => $buyer->id,
            'chapter_id' => $buyer->chapter_id,
            'status' => $buyer->status ?? 'active',
            'buyer_type' => $buyer->buyer_type ?? 'external',
            'display_name' => $buyer->display_name ?? $buyer->name,
            'organization_name' => $buyer->organization_name,
            'contact_person' => $buyer->contact_person,
            'phone' => $buyer->phone,
            'email' => $buyer->email,
            'address' => $buyer->address,
            'member_reference' => $buyer->member_reference,
            'notes' => $buyer->notes,
            'login_account_supported' => false,
            'snapshot_on_downstream_records' => true,
            'version' => (int) ($buyer->version ?? 1),
            'material_version' => (int) ($buyer->material_version ?? 1),
            'created_by' => self::actor($buyer->creator, $buyer->created_by),
            'updated_by' => self::actor($buyer->updater ?? $buyer->creator, $buyer->updated_by ?? $buyer->created_by),
            'created_at' => RepfResource::instant($buyer->created_at),
            'updated_at' => RepfResource::instant($buyer->updated_at),
        ];
    }

    public static function actor(?User $user, ?string $fallbackId): array
    {
        if ($user) {
            return RepfResource::actor($user);
        }

        return [
            'user_id' => (string) $fallbackId,
            'display_name' => 'Officer',
        ];
    }

    public static function snapshot(Buyer $buyer): array
    {
        return [
            'buyer_id' => $buyer->id,
            'buyer_material_version' => (int) ($buyer->material_version ?? 1),
            'buyer_type' => $buyer->buyer_type ?? 'external',
            'display_name' => $buyer->display_name ?? $buyer->name,
            'organization_name' => $buyer->organization_name,
            'contact_person' => $buyer->contact_person,
            'phone' => $buyer->phone,
            'email' => $buyer->email,
            'address' => $buyer->address,
            'member_reference' => $buyer->member_reference,
            'login_account_supported' => false,
        ];
    }
}
