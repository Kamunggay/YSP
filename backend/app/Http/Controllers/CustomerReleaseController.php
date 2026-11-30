<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Exceptions\ContractException;
use App\Http\Requests\Stage3Input;
use App\Http\Resources\CustomerReleaseResource;
use App\Models\CustomerRelease;
use App\Models\SalesOrder;
use App\Services\Delivery\CustomerReleaseService;
use App\Services\Shared\BcMath;
use App\Services\Shared\CanonicalJson;
use App\Services\Shared\SnapshotPage;
use App\Services\Stage3\Stage3Support;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use stdClass;

class CustomerReleaseController extends Controller
{
    public const STATUSES = ['prepared', 'acknowledged', 'invalidated', 'posted', 'canceled'];

    public const ELIGIBLE_FOR = ['revise', 'acknowledge', 'post', 'cancel', 'reconcile', 'print'];

    public function __construct(private readonly CustomerReleaseService $service) {}

    public function index(Request $request, string $chapterId, string $soId): JsonResponse
    {
        $soId = Stage3Input::requireUuid($soId, 'so_id');
        $selectors = Stage3Input::selectors($request, ['q', 'status', 'eligible_for', 'limit', 'cursor']);
        $limit = Stage3Input::parseLimit($selectors['limit'] ?? null);
        $search = Stage3Input::parseSearch($selectors['q'] ?? null);

        $status = $selectors['status'] ?? null;
        if ($status !== null && ! in_array($status, self::STATUSES, true)) {
            throw new ContractException(400, 'invalid_selector', 'Invalid status selector.');
        }
        $eligibleFor = $selectors['eligible_for'] ?? null;
        if ($eligibleFor !== null && ! in_array($eligibleFor, self::ELIGIBLE_FOR, true)) {
            throw new ContractException(400, 'invalid_selector', 'Invalid eligible_for selector.');
        }

        if (! SalesOrder::where('chapter_id', $chapterId)->whereKey($soId)->sharedLock()->exists()) {
            throw Stage3Support::notFound();
        }

        $query = CustomerRelease::where('chapter_id', $chapterId)->where('so_id', $soId);
        if ($status !== null) {
            $query->where('status', $status);
        }

        $rows = $query->orderByDesc('created_at')->orderBy('id')->sharedLock()->get();
        if ($eligibleFor !== null) {
            $rows = $rows->filter(fn (CustomerRelease $cr) => self::isEligibleFor($cr, $eligibleFor));
        }
        if ($search !== null) {
            $rows = $rows->filter(fn (CustomerRelease $cr) => self::matchesSearch($cr, $search));
        }

        $items = $rows->map(fn (CustomerRelease $cr) => CustomerReleaseResource::format($cr))->values()->all();
        $filterHash = CanonicalJson::sha256([
            'q' => $search === null ? null : mb_strtolower($search),
            'status' => $status,
            'eligible_for' => $eligibleFor,
        ]);
        $version = 1 + (int) hexdec(substr(CanonicalJson::sha256($items), 0, 7));

        return SnapshotPage::response($request, $chapterId, "customer-releases:{$soId}", [$filterHash], $limit, $selectors['cursor'] ?? null, $items, $version);
    }

    public function show(Request $request, string $chapterId, string $releaseId): JsonResponse
    {
        Stage3Input::selectors($request);
        $releaseId = Stage3Input::requireUuid($releaseId, 'release_id');

        $release = CustomerRelease::where('chapter_id', $chapterId)->whereKey($releaseId)->sharedLock()->first()
            ?? throw Stage3Support::notFound();

        return response()->json(['data' => CustomerReleaseResource::format($release)]);
    }

    public function store(Request $request, string $chapterId, string $soId): JsonResponse
    {
        $soId = Stage3Input::requireUuid($soId, 'so_id');
        [$actionKey, $input] = Stage3Input::write($request, fn (stdClass $raw, array &$errors) => self::validatePrepareOrRevise($raw, false, $errors));

        return $this->service->prepare($chapterId, $soId, $request->user(), $actionKey, $input);
    }

    public function update(Request $request, string $chapterId, string $releaseId): JsonResponse
    {
        $releaseId = Stage3Input::requireUuid($releaseId, 'release_id');
        [$actionKey, $input] = Stage3Input::write($request, fn (stdClass $raw, array &$errors) => self::validatePrepareOrRevise($raw, true, $errors));

        return $this->service->revise($chapterId, $releaseId, $request->user(), $actionKey, $input);
    }

    public function cancel(Request $request, string $chapterId, string $releaseId): JsonResponse
    {
        $releaseId = Stage3Input::requireUuid($releaseId, 'release_id');
        [$actionKey, $input] = Stage3Input::write($request, static function (stdClass $raw, array &$errors): array {
            $vals = Stage3Input::closedObject($raw, ['expected_version', 'expected_material_version', 'reason'], '', $errors);

            return [
                'expected_version' => Stage3Input::positiveInt($vals['expected_version'] ?? null, '/expected_version', $errors),
                'expected_material_version' => Stage3Input::positiveInt($vals['expected_material_version'] ?? null, '/expected_material_version', $errors),
                'reason' => Stage3Input::text($vals['reason'] ?? null, '/reason', $errors, 500, nullable: false) ?? '',
            ];
        });

        return $this->service->cancel($chapterId, $releaseId, $request->user(), $actionKey, $input);
    }

    /**
     * @param  list<array<string, string>>  $errors
     * @return array<string, mixed>
     */
    private static function validatePrepareOrRevise(stdClass $raw, bool $isRevise, array &$errors): array
    {
        $required = $isRevise
            ? ['expected_version', 'expected_material_version', 'expected_so_version', 'expected_so_material_version', 'recipient_name', 'recipient_relationship', 'recipient_id_presented', 'handed_over_at', 'acknowledged_at', 'recipient_accepts_partial', 'lines', 'reason', 'notes']
            : ['expected_so_version', 'expected_so_material_version', 'recipient_name', 'recipient_relationship', 'recipient_id_presented', 'handed_over_at', 'acknowledged_at', 'recipient_accepts_partial', 'lines', 'notes'];

        $vals = Stage3Input::closedObject($raw, $required, '', $errors);
        $lines = [];
        $rawLines = $vals['lines'] ?? null;
        if (! is_array($rawLines) || count($rawLines) < 1 || count($rawLines) > 100) {
            $errors[] = Stage3Input::error('/lines', 'invalid_list', 'lines must contain 1 to 100 entries.');
        } else {
            foreach ($rawLines as $idx => $rawLine) {
                $lines[] = self::validateSelectionLine($rawLine, "/lines/{$idx}", $errors);
            }
        }

        $out = [
            'expected_so_version' => Stage3Input::positiveInt($vals['expected_so_version'] ?? null, '/expected_so_version', $errors),
            'expected_so_material_version' => Stage3Input::positiveInt($vals['expected_so_material_version'] ?? null, '/expected_so_material_version', $errors),
            'recipient_name' => Stage3Input::text($vals['recipient_name'] ?? null, '/recipient_name', $errors, 120, nullable: false) ?? '',
            'recipient_relationship' => Stage3Input::enum($vals['recipient_relationship'] ?? null, ['buyer_self', 'authorized_representative'], '/recipient_relationship', $errors),
            'recipient_id_presented' => Stage3Input::text($vals['recipient_id_presented'] ?? null, '/recipient_id_presented', $errors, 120, nullable: true),
            'handed_over_at' => Stage3Input::instant($vals['handed_over_at'] ?? null, '/handed_over_at', $errors, nullable: true),
            'acknowledged_at' => Stage3Input::instant($vals['acknowledged_at'] ?? null, '/acknowledged_at', $errors, nullable: true),
            'recipient_accepts_partial' => Stage3Input::boolField($vals['recipient_accepts_partial'] ?? null, '/recipient_accepts_partial', $errors),
            'lines' => $lines,
            'notes' => Stage3Input::text($vals['notes'] ?? null, '/notes', $errors, 500, nullable: true),
        ];

        if ($isRevise) {
            $out = [
                'expected_version' => Stage3Input::positiveInt($vals['expected_version'] ?? null, '/expected_version', $errors),
                'expected_material_version' => Stage3Input::positiveInt($vals['expected_material_version'] ?? null, '/expected_material_version', $errors),
                'reason' => Stage3Input::text($vals['reason'] ?? null, '/reason', $errors, 500, nullable: false) ?? '',
            ] + $out;
        }

        return $out;
    }

    /**
     * @param  list<array<string, string>>  $errors
     * @return array<string, mixed>
     */
    private static function validateSelectionLine(mixed $rawLine, string $pointer, array &$errors): array
    {
        $vals = Stage3Input::closedObject($rawLine, ['so_line_id', 'reservation_id', 'release_quantity', 'intervals'], $pointer, $errors);
        $releaseQty = Stage3Input::quantity($vals['release_quantity'] ?? null, "{$pointer}/release_quantity", $errors, positive: true);
        $intervals = [];
        $rawIntervals = $vals['intervals'] ?? null;
        $intervalSum = '0';

        if (! is_array($rawIntervals) || count($rawIntervals) < 1 || count($rawIntervals) > 50) {
            $errors[] = Stage3Input::error("{$pointer}/intervals", 'invalid_list', 'intervals must contain 1 to 50 items.');
        } else {
            foreach ($rawIntervals as $iIdx => $rawInterval) {
                $iPtr = "{$pointer}/intervals/{$iIdx}";
                $iVals = Stage3Input::closedObject($rawInterval, ['lot_id', 'basis_segment_id', 'offset_quantity', 'quantity'], $iPtr, $errors);
                $qty = Stage3Input::quantity($iVals['quantity'] ?? null, "{$iPtr}/quantity", $errors, positive: true);
                $intervalSum = BcMath::add($intervalSum, $qty, 6);
                $intervals[] = [
                    'lot_id' => Stage3Input::uuid($iVals['lot_id'] ?? null, "{$iPtr}/lot_id", $errors) ?? '',
                    'basis_segment_id' => Stage3Input::uuid($iVals['basis_segment_id'] ?? null, "{$iPtr}/basis_segment_id", $errors) ?? '',
                    'offset_quantity' => Stage3Input::quantity($iVals['offset_quantity'] ?? null, "{$iPtr}/offset_quantity", $errors, positive: false),
                    'quantity' => $qty,
                ];
            }
            if (BcMath::comp($intervalSum, $releaseQty, 6) !== 0) {
                $errors[] = Stage3Input::error("{$pointer}/intervals", 'interval_sum_mismatch', 'Sum of interval quantities must equal release_quantity.');
            }
        }

        return [
            'so_line_id' => Stage3Input::uuid($vals['so_line_id'] ?? null, "{$pointer}/so_line_id", $errors) ?? '',
            'reservation_id' => Stage3Input::uuid($vals['reservation_id'] ?? null, "{$pointer}/reservation_id", $errors) ?? '',
            'release_quantity' => $releaseQty,
            'intervals' => $intervals,
        ];
    }

    private static function isEligibleFor(CustomerRelease $release, string $action): bool
    {
        $fenced = in_array($release->handover_fence, ['committed', 'disputed'], true);
        $prePost = in_array($release->status, ['prepared', 'acknowledged', 'invalidated'], true) && ! $fenced;

        return match ($action) {
            'revise', 'acknowledge', 'cancel' => $prePost,
            'post' => $release->status === 'acknowledged' && ! $fenced,
            'reconcile' => ! $fenced,
            'print' => true,
            default => false,
        };
    }

    private static function matchesSearch(CustomerRelease $release, string $search): bool
    {
        foreach ([
            $release->id,
            $release->dr_reference,
            $release->so_reference,
            $release->recipient_name,
            $release->buyer_snapshot['display_name'] ?? null,
        ] as $candidate) {
            if (is_string($candidate) && $candidate !== '' && mb_stripos($candidate, $search) !== false) {
                return true;
            }
        }

        return false;
    }
}
