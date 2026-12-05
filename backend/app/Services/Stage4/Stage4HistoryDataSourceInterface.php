<?php

declare(strict_types=1);

namespace App\Services\Stage4;

/**
 * Shared read interface projecting ADJ histories, GOV-06 approval slots, financial
 * resolution statuses, and Stage 3->4 obligations across report and history consumers.
 */
interface Stage4HistoryDataSourceInterface
{
    /** @return list<array<string, mixed>> */
    public function adjs(string $chapterId, bool $lock = false): array;

    /** @return list<array<string, mixed>> */
    public function adjHistories(string $chapterId, ?string $adjId = null, bool $lock = false): array;

    /** @return list<array<string, mixed>> */
    public function adjApprovals(string $chapterId, ?string $adjId = null, bool $lock = false): array;

    /** @return list<array<string, mixed>> */
    public function financialResolutions(string $chapterId, bool $lock = false): array;

    /** @return list<array<string, mixed>> */
    public function supplierFollowups(string $chapterId, bool $lock = false): array;

    /** @return list<array<string, mixed>> */
    public function boothCounts(string $chapterId, bool $lock = false): array;
}
