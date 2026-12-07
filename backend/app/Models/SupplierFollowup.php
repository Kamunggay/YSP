<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

class SupplierFollowup extends Model
{
    use HasUuids;

    public const KINDS = ['defective_return_claim', 'funded_cancellation_commitment'];

    public const CONTACT_STATUSES = ['supplier_contacted', 'under_review'];

    public const LINKS = ['adj_id', 'quarantine_lot_id', 'obligation_id', 'repf_id', 'po_id'];

    protected $dateFormat = 'Y-m-d H:i:s.u';

    protected $guarded = [];

    protected $attributes = ['version' => 1, 'material_version' => 1];

    protected $casts = ['version' => 'integer', 'material_version' => 'integer', 'resolution_json' => 'array'];

    public function newUniqueId(): string
    {
        return (string) Str::uuid();
    }
}
