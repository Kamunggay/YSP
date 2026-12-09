<?php

declare(strict_types=1);

namespace App\Services\Stage4;

use App\Models\Booth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

final class DatabaseBoothReconciliationDataSource implements BoothReconciliationDataSourceInterface
{
    public function booths(string $chapterId, ?string $boothId = null, ?string $eventId = null, bool $lock = false): array
    {
        if (! Schema::hasTable('booths')) {
            return [];
        }

        return Booth::where('chapter_id', $chapterId)
            ->when($boothId !== null, fn ($q) => $q->whereKey($boothId))
            ->when($eventId !== null, fn ($q) => $q->where('event_id', $eventId))
            ->when($lock, fn ($q) => $q->sharedLock())
            ->orderBy('id')
            ->get()
            ->all();
    }

    public function checkouts(string $chapterId, string $boothId, bool $lock = false): array
    {
        if (! Schema::hasTable('booth_checkouts')) {
            return [];
        }

        return array_map(function (array $checkout): array {
            if ($checkout['status'] === 'posted') {
                $checkout['lines'] = $checkout['material']['lines'] ?? $checkout['lines'] ?? [];
            }

            return $checkout;
        }, $this->queryRows('booth_checkouts', $chapterId, $boothId, ['posted_at', 'id'], $lock));
    }

    public function sales(string $chapterId, string $boothId, bool $lock = false): array
    {
        if (! Schema::hasTable('booth_sales')) {
            return [];
        }

        return $this->queryRows('booth_sales', $chapterId, $boothId, ['original_sold_at', 'id'], $lock);
    }

    public function manualOrBooks(string $chapterId, string $boothId, bool $lock = false): array
    {
        if (! Schema::hasTable('booth_manual_or_books')) {
            return [];
        }

        return $this->queryRows('booth_manual_or_books', $chapterId, $boothId, ['start_number', 'id'], $lock);
    }

    public function counts(string $chapterId, string $boothId, bool $lock = false): array
    {
        if (! Schema::hasTable('booth_counts')) {
            return [];
        }

        return $this->queryRows('booth_counts', $chapterId, $boothId, ['counted_at', 'id'], $lock);
    }

    public function returns(string $chapterId, string $boothId, bool $lock = false): array
    {
        if (! Schema::hasTable('booth_returns')) {
            return [];
        }

        return $this->queryRows('booth_returns', $chapterId, $boothId, ['posted_at', 'id'], $lock);
    }

    public function floatMovements(string $chapterId, string $boothId, bool $lock = false): array
    {
        if (! Schema::hasTable('booth_float_movements')) {
            return [];
        }

        return $this->queryRows('booth_float_movements', $chapterId, $boothId, ['transferred_at', 'id'], $lock);
    }

    public function remittances(string $chapterId, string $boothId, bool $lock = false): array
    {
        if (! Schema::hasTable('booth_remittances')) {
            return [];
        }

        return $this->queryRows('booth_remittances', $chapterId, $boothId, ['verified_at', 'id'], $lock);
    }

    public function latestCloseoutReview(string $chapterId, string $boothId, bool $lock = false): ?array
    {
        if (! Schema::hasTable('booth_closeout_reviews')) {
            return null;
        }

        $query = DB::table('booth_closeout_reviews')
            ->where('chapter_id', $chapterId)
            ->where('booth_id', $boothId)
            ->orderByDesc('reviewed_at')
            ->orderByDesc('id');
        if ($lock) {
            $query->lock('for share');
        }
        $row = $query->first();

        return $row === null ? null : $this->decodeRow((array) $row);
    }

    public function openBoothAdjs(string $chapterId, string $boothId, bool $lock = false): array
    {
        if (! Schema::hasTable('adjs')) {
            return [];
        }

        $query = DB::table('adjs')
            ->where('chapter_id', $chapterId)
            ->where('booth_id', $boothId)
            ->whereIn('adj_kind', ['booth_damage', 'booth_count_variance'])
            ->where('status', '!=', 'resolved')
            ->orderBy('id');
        if ($lock) {
            $query->lock('for share');
        }

        return $query->get()->map(fn (object $r): array => $this->decodeRow((array) $r))->all();
    }

    public function boothFinancialResolutions(string $chapterId, string $boothId, bool $lock = false): array
    {
        if (! Schema::hasTable('financial_resolutions')) {
            return [];
        }

        return $this->queryRows('financial_resolutions', $chapterId, $boothId, ['created_at', 'id'], $lock);
    }

    /**
     * @param  list<string>  $orderBy
     * @return list<array<string, mixed>>
     */
    private function queryRows(string $table, string $chapterId, string $boothId, array $orderBy, bool $lock): array
    {
        $query = DB::table($table)
            ->where('chapter_id', $chapterId)
            ->where('booth_id', $boothId);
        foreach ($orderBy as $col) {
            $query->orderBy($col);
        }
        if ($lock) {
            $query->lock('for share');
        }

        return $query->get()->map(fn (object $r): array => $this->decodeRow((array) $r))->all();
    }

    /** @return array<string, mixed> */
    private function decodeRow(array $row): array
    {
        foreach ($row as $key => $value) {
            if (is_string($value) && str_ends_with($key, '_json')) {
                $decoded = json_decode($value, true);
                if (is_array($decoded)) {
                    $row[substr($key, 0, -5)] = $decoded;
                }
            }
        }

        return $row;
    }
}
