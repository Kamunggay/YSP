<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Exceptions\ContractException;
use App\Http\Requests\Stage3Input;
use App\Http\Resources\CustomerReleaseResource;
use App\Models\CustomerRelease;
use App\Models\SalesOrder;
use App\Services\Shared\CanonicalJson;
use App\Services\Shared\SnapshotPage;
use App\Services\Stage3\Stage3Support;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class CustomerReleaseController extends Controller
{
    public const STATUSES = ['prepared', 'acknowledged', 'invalidated', 'posted', 'canceled'];

    public const ELIGIBLE_FOR = ['revise', 'acknowledge', 'post', 'cancel', 'reconcile', 'print'];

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
