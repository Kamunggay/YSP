<?php

declare(strict_types=1);

namespace App\Services\Stage4;

use App\Models\Booth;

/**
 * Shared read interface allowing Glenn Stage 4A reconciliation/report projections
 * to inspect Stage 4 booth operational and financial records cleanly across slices.
 */
interface BoothReconciliationDataSourceInterface
{
    /** @return list<Booth> */
    public function booths(string $chapterId, ?string $boothId = null, ?string $eventId = null, bool $lock = false): array;

    /** @return list<array<string, mixed>> */
    public function checkouts(string $chapterId, string $boothId, bool $lock = false): array;

    /** @return list<array<string, mixed>> */
    public function sales(string $chapterId, string $boothId, bool $lock = false): array;

    /** @return list<array<string, mixed>> */
    public function manualOrBooks(string $chapterId, string $boothId, bool $lock = false): array;

    /** @return list<array<string, mixed>> */
    public function counts(string $chapterId, string $boothId, bool $lock = false): array;

    /** @return list<array<string, mixed>> */
    public function returns(string $chapterId, string $boothId, bool $lock = false): array;

    /** @return list<array<string, mixed>> */
    public function floatMovements(string $chapterId, string $boothId, bool $lock = false): array;

    /** @return list<array<string, mixed>> */
    public function remittances(string $chapterId, string $boothId, bool $lock = false): array;

    /** @return array<string, mixed>|null */
    public function latestCloseoutReview(string $chapterId, string $boothId, bool $lock = false): ?array;

    /** @return list<array<string, mixed>> */
    public function openBoothAdjs(string $chapterId, string $boothId, bool $lock = false): array;

    /** @return list<array<string, mixed>> */
    public function boothFinancialResolutions(string $chapterId, string $boothId, bool $lock = false): array;
}
