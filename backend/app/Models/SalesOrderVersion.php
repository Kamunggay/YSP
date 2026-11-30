<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Str;
use LogicException;

final class SalesOrderVersion extends Model
{
    use HasUuids;

    public $timestamps = false;

    protected $table = 'sales_order_versions';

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
            'snapshot_json' => 'array',
            'recorded_at' => 'immutable_datetime',
        ];
    }

    protected function newBaseQueryBuilder(): Builder
    {
        $connection = $this->getConnection();

        return new class($connection, $connection->getQueryGrammar(), $connection->getPostProcessor()) extends Builder
        {
            public function update(array $values): never
            {
                $this->rejectWrite();
            }

            public function delete($id = null): never
            {
                $this->rejectWrite();
            }

            public function upsert(array $values, array|string $uniqueBy, ?array $update = null): never
            {
                $this->rejectWrite();
            }

            public function updateFrom(array $values): never
            {
                $this->rejectWrite();
            }

            public function truncate(): never
            {
                $this->rejectWrite();
            }

            private function rejectWrite(): never
            {
                throw new LogicException('Sales Order version snapshots are append-only.');
            }
        };
    }
}
