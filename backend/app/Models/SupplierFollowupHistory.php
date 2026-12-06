<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder;

/** @property CarbonImmutable $recorded_at */
final class SupplierFollowupHistory extends Model
{
    use HasUuids;

    public $timestamps = false;

    protected $guarded = [];

    protected $dateFormat = 'Y-m-d H:i:s.u';

    protected $casts = ['recorded_at' => 'immutable_datetime', 'snapshot_json' => 'array'];

    protected function newBaseQueryBuilder(): Builder
    {
        return new AppendOnlyHistoryQuery($this->getConnection(), 'Supplier follow-up history is append-only.');
    }
}
