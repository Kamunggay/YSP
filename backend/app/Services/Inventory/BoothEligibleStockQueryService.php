<?php

declare(strict_types=1);

namespace App\Services\Inventory;

use App\Exceptions\ContractException;
use App\Http\Requests\OpeningDraftInput;
use App\Models\Booth;
use App\Services\Authority\ChapterAuthority;
use App\Services\Shared\SnapshotPage;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Serves Glenn Stage 4A GET /api/v1/chapters/{chapter_id}/booths/{booth_id}/eligible-stock
 * (operationId: listBoothEligibleStock, required action: booth_sales.read).
 */
final class BoothEligibleStockQueryService
{
    public function __construct(
        private readonly BoothCustodyQueryService $custodyQueries,
    ) {}

    public function list(Request $request, string $chapterId, string $boothId): JsonResponse
    {
        /** @var ChapterAuthority $authority */
        $authority = $request->attributes->get(ChapterAuthority::class);
        $boothUuid = OpeningDraftInput::requireUuid($boothId, 'booth_id');
        $selectors = OpeningDraftInput::selectors($request, ['q', 'limit', 'cursor']);
        $limit = $this->parseLimit($selectors['limit'] ?? null);
        $search = $this->parseSearch($selectors['q'] ?? null);

        return DB::transaction(function () use ($request, $authority, $chapterId, $boothUuid, $limit, $search, $selectors): JsonResponse {
            /** @var Booth|null $booth */
            $booth = Booth::where('chapter_id', $chapterId)
                ->whereKey($boothUuid)
                ->sharedLock()
                ->first();

            if (! $booth || ! $authority->canReadBooth($booth, 'booth_sales.read')) {
                throw new ContractException(404, 'resource_not_found', 'Booth not found.');
            }

            $projection = $this->custodyQueries->projectBoothEligibleStock(
                $authority,
                $booth,
                CarbonImmutable::now('UTC'),
                lock: true,
            );

            $filtered = [];
            foreach ($projection['candidates'] as $row) {
                if ($search !== null
                    && mb_stripos($row['sku'], $search) === false
                    && mb_stripos($row['name'], $search) === false) {
                    continue;
                }
                $filtered[] = $row;
            }

            usort($filtered, fn (array $a, array $b) => [
                mb_strtolower($a['sku']),
                $a['variant_id'],
            ] <=> [
                mb_strtolower($b['sku']),
                $b['variant_id'],
            ]);

            $snapshotContext = [
                'booth_id' => $booth->id,
                'booth_version' => $booth->version,
                'booth_material_version' => $booth->material_version,
                'booth_status' => $booth->status,
                'event_id' => $booth->event_id,
                'location_id' => $booth->location_id,
                'custodian_id' => $booth->custodian_id,
                'cashier_id' => $booth->cashier_id,
                'prices' => $projection['price_snapshot'],
                'excluded_variant_ids' => $projection['excluded_variant_ids'],
            ];

            return SnapshotPage::response(
                $request,
                $chapterId,
                'booth_eligible_stock:'.$booth->id,
                ['q' => $search, 'booth_id' => $booth->id],
                $limit,
                $selectors['cursor'] ?? null,
                $filtered,
                max(1, $booth->version),
                $snapshotContext,
            );
        });
    }

    private function parseLimit(?string $raw): int
    {
        if ($raw === null) {
            return 25;
        }
        $limit = filter_var($raw, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 100]]);
        if ($limit === false) {
            throw new ContractException(400, 'invalid_selector', 'limit must be an integer between 1 and 100.');
        }

        return $limit;
    }

    private function parseSearch(?string $raw): ?string
    {
        if ($raw === null) {
            return null;
        }
        $trimmed = trim($raw, ' ');
        if ($trimmed === '' || preg_match('/\S/u', $trimmed) !== 1 || mb_strlen($trimmed) > 80) {
            throw new ContractException(400, 'invalid_selector', 'q must be 1 to 80 non-blank characters.');
        }

        return $trimmed;
    }
}
