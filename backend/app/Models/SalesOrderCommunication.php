<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Str;
use LogicException;

final class SalesOrderCommunication extends Model
{
    use HasUuids;

    public $timestamps = false;

    protected $table = 'sales_order_communications';

    protected $dateFormat = 'Y-m-d H:i:s.u';

    protected $guarded = [];

    public function newUniqueId(): string
    {
        return (string) Str::uuid();
    }

    protected function casts(): array
    {
        return [
            'communicated_at' => 'immutable_datetime',
            'officer_json' => 'array',
            'next_follow_up_at' => 'immutable_datetime',
            'clears_expiry_alert' => 'boolean',
            'version' => 'integer',
            'material_version' => 'integer',
            'created_at' => 'immutable_datetime',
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
                throw new LogicException('Sales Order communications are append-only.');
            }
        };
    }
}
