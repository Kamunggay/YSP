<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

class SalesInvoice extends Model
{
    use HasUuids;

    protected $table = 'sales_invoices';

    protected $dateFormat = 'Y-m-d H:i:s.u';

    protected $guarded = [];

    public function newUniqueId(): string
    {
        return (string) Str::uuid();
    }

    protected function casts(): array
    {
        return [
            'version' => 'integer',
            'material_version' => 'integer',
            'buyer_snapshot' => 'array',
            'original_invoice_total_php' => 'decimal:2',
            'adjustments_total_php' => 'decimal:2',
            'net_invoice_due_php' => 'decimal:2',
            'is_proof_of_payment' => 'boolean',
            'authorizes_release' => 'boolean',
            'issued_by_json' => 'array',
            'issued_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }

    public function salesOrder(): BelongsTo
    {
        return $this->belongsTo(SalesOrder::class, 'so_id');
    }

    public function lines(): HasMany
    {
        return $this->hasMany(SalesInvoiceLine::class, 'si_id')->orderBy('line_number')->orderBy('id');
    }

    public function adjustments(): HasMany
    {
        return $this->hasMany(SalesInvoiceAdjustment::class, 'si_id')->orderBy('adjustment_number')->orderBy('id');
    }

    public function history(): HasMany
    {
        return $this->hasMany(SalesInvoiceHistory::class, 'si_id')->orderBy('sequence_no')->orderBy('id');
    }
}
