<?php

declare(strict_types=1);

namespace App\Services\Stage4;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

final class DatabaseStage4HistoryDataSource implements Stage4HistoryDataSourceInterface
{
    public function adjs(string $chapterId, bool $lock = false): array
    {
        return $this->queryChapterTable('adjs', $chapterId, ['created_at', 'id'], $lock);
    }

    public function adjHistories(string $chapterId, ?string $adjId = null, bool $lock = false): array
    {
        if (! Schema::hasTable('adj_histories')) {
            return [];
        }

        $query = DB::table('adj_histories')
            ->where('chapter_id', $chapterId)
            ->when($adjId !== null, fn ($q) => $q->where('adj_id', $adjId))
            ->orderBy('occurred_at')
            ->orderBy('id');
        if ($lock) {
            $query->lock('for share');
        }

        return $query->get()->map(fn (object $r): array => $this->decodeRow((array) $r))->all();
    }

    public function adjApprovals(string $chapterId, ?string $adjId = null, bool $lock = false): array
    {
        if (! Schema::hasTable('adj_approvals')) {
            return [];
        }

        $query = DB::table('adj_approvals')
            ->where('chapter_id', $chapterId)
            ->when($adjId !== null, fn ($q) => $q->where('adj_id', $adjId))
            ->orderBy('approved_at')
            ->orderBy('id');
        if ($lock) {
            $query->lock('for share');
        }

        return $query->get()->map(fn (object $r): array => $this->decodeRow((array) $r))->all();
    }

    public function financialResolutions(string $chapterId, bool $lock = false): array
    {
        return $this->queryChapterTable('financial_resolutions', $chapterId, ['created_at', 'id'], $lock);
    }

    public function supplierFollowups(string $chapterId, bool $lock = false): array
    {
        return $this->queryChapterTable('supplier_followups', $chapterId, ['updated_at', 'id'], $lock);
    }

    public function boothCounts(string $chapterId, bool $lock = false): array
    {
        return $this->queryChapterTable('booth_counts', $chapterId, ['counted_at', 'id'], $lock);
    }

    /**
     * @param  list<string>  $orderBy
     * @return list<array<string, mixed>>
     */
    private function queryChapterTable(string $table, string $chapterId, array $orderBy, bool $lock): array
    {
        if (! Schema::hasTable($table)) {
            return [];
        }

        $query = DB::table($table)->where('chapter_id', $chapterId);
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
