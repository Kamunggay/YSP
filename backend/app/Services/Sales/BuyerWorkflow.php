<?php

namespace App\Services\Sales;

use App\Exceptions\ContractException;
use App\Http\Requests\BuyerInput;
use App\Http\Requests\OpeningDraftInput;
use App\Http\Requests\RepfInput;
use App\Http\Resources\BuyerResource;
use App\Models\ActionReceipt;
use App\Models\Buyer;
use App\Services\Authority\ChapterAuthority;
use App\Services\Notifications\DomainNotificationOutboxService;
use App\Services\Shared\CanonicalJson;
use App\Services\Shared\SnapshotPage;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class BuyerWorkflow
{
    public const ACTIONS = [
        'createBuyer' => 'buyers.manage',
        'replaceBuyer' => 'buyers.manage',
    ];

    private const SNAPSHOT_FIELDS = [
        'buyer_type',
        'display_name',
        'organization_name',
        'contact_person',
        'phone',
        'email',
        'address',
        'member_reference',
    ];

    public function __construct(
        private readonly DomainNotificationOutboxService $outbox,
    ) {}

    public function list(Request $request, string $chapterId): JsonResponse
    {
        $authority = $request->attributes->get(ChapterAuthority::class);
        $selectors = RepfInput::selectors($request, ['limit', 'cursor', 'q', 'buyer_type', 'status']);
        $limit = $this->parseLimit($selectors['limit'] ?? null);
        $search = $this->parseSearch($selectors['q'] ?? null);
        $buyerType = $selectors['buyer_type'] ?? 'all';
        $status = $selectors['status'] ?? 'active';

        if (! in_array($buyerType, ['all', ...BuyerInput::TYPES], true)) {
            throw new ContractException(400, 'invalid_selector', 'Unsupported buyer_type selector.');
        }
        if (! in_array($status, ['all', ...BuyerInput::STATUSES], true)) {
            throw new ContractException(400, 'invalid_selector', 'Unsupported status selector.');
        }

        $query = Buyer::where('chapter_id', $authority->chapter->id)
            ->with(['creator', 'updater'])
            ->orderByRaw('COALESCE(display_name, name) asc')
            ->orderBy('id');

        if ($buyerType !== 'all') {
            $query->where('buyer_type', $buyerType);
        }
        if ($status !== 'all') {
            $query->where('status', $status);
        }

        $rows = $query->sharedLock()->get();
        $items = [];
        foreach ($rows as $row) {
            $haystacks = [
                $row->display_name ?? $row->name,
                $row->organization_name,
                $row->contact_person,
                $row->phone,
                $row->email,
                $row->member_reference,
            ];
            if ($search !== null && ! $this->matches($search, $haystacks)) {
                continue;
            }
            $items[] = BuyerResource::serialize($row);
        }

        $snapshotVersion = max(1, (int) $authority->chapter->version + (int) $rows->sum(fn (Buyer $b) => (int) ($b->version ?? 1)));

        return SnapshotPage::response(
            $request,
            $authority->chapter->id,
            'buyers:list',
            ['q' => $search, 'buyer_type' => $buyerType, 'status' => $status],
            $limit,
            $selectors['cursor'] ?? null,
            $items,
            $snapshotVersion,
        );
    }

    public function show(Request $request, string $chapterId, string $buyerId): JsonResponse
    {
        RepfInput::selectors($request);
        $id = OpeningDraftInput::requireUuid($buyerId, 'buyer identifier');
        $authority = $request->attributes->get(ChapterAuthority::class);

        $buyer = Buyer::where('chapter_id', $authority->chapter->id)
            ->whereKey($id)
            ->with(['creator', 'updater'])
            ->sharedLock()
            ->first();

        if (! $buyer) {
            throw new ContractException(404, 'resource_not_found', 'Buyer not found.');
        }

        return response()->json(['data' => BuyerResource::serialize($buyer)]);
    }

    public function mutate(Request $request, string $chapterId, ?string $id, string $operation, string $key, array $input): JsonResponse
    {
        if ($id !== null) {
            $id = OpeningDraftInput::requireUuid($id, 'buyer identifier');
        }

        $authority = $request->attributes->get(ChapterAuthority::class);
        $chapter = $authority->chapter->id;
        $actor = $request->user();
        $scope = [
            'chapter_id' => $chapter,
            'user_id' => $actor->id,
            'operation' => $operation,
            'key' => $key,
            'evidence_scope' => '',
        ];
        $fingerprint = CanonicalJson::sha256([$id, $input]);
        $receipts = ActionReceipt::where($scope);

        if ($existing = (clone $receipts)->first()) {
            return $this->replay($existing, $fingerprint);
        }

        $currentBefore = null;
        try {
            return DB::transaction(function () use ($id, $operation, $input, $scope, $fingerprint, $chapter, $actor, $receipts, &$currentBefore): JsonResponse {
                $now = now('UTC');
                $nowImmutable = CarbonImmutable::instance($now)->utc();

                if ($id === null) {
                    $buyer = new Buyer([
                        'id' => (string) Str::uuid(),
                        'chapter_id' => $chapter,
                        'status' => 'active',
                        'version' => 1,
                        'material_version' => 1,
                        'created_by' => $actor->id,
                        'created_at' => $now,
                    ]);
                } else {
                    $buyer = Buyer::where('chapter_id', $chapter)
                        ->whereKey($id)
                        ->with(['creator', 'updater'])
                        ->lockForUpdate()
                        ->first();
                    if (! $buyer) {
                        throw new ContractException(404, 'resource_not_found', 'Buyer not found.');
                    }
                    $currentBefore = BuyerResource::serialize($buyer);
                }

                if ($existing = (clone $receipts)->sharedLock()->first()) {
                    return $this->replay($existing, $fingerprint);
                }

                $materialChanged = false;
                if ($id !== null) {
                    if ((int) ($buyer->version ?? 1) !== (int) $input['expected_version']
                        || (int) ($buyer->material_version ?? 1) !== (int) $input['expected_material_version']) {
                        throw new ContractException(
                            409,
                            'version_conflict',
                            'Buyer was modified by a newer version; reload current record before retrying.',
                            ['failed_intent_committed' => false, 'current' => $currentBefore, 'setup_blockers' => []]
                        );
                    }

                    foreach (self::SNAPSHOT_FIELDS as $field) {
                        $currentVal = $field === 'display_name'
                            ? ($buyer->display_name ?? $buyer->name)
                            : $buyer->$field;
                        if ($currentVal !== $input[$field]) {
                            $materialChanged = true;

                            break;
                        }
                    }

                    $buyer->version = (int) ($buyer->version ?? 1) + 1;
                    if ($materialChanged) {
                        $buyer->material_version = (int) ($buyer->material_version ?? 1) + 1;
                    }
                    $buyer->status = $input['status'];
                }

                $buyer->fill([
                    'buyer_type' => $input['buyer_type'],
                    'display_name' => $input['display_name'],
                    'name' => $input['display_name'],
                    'organization_name' => $input['organization_name'],
                    'contact_person' => $input['contact_person'],
                    'phone' => $input['phone'],
                    'email' => $input['email'],
                    'address' => $input['address'],
                    'member_reference' => $input['member_reference'],
                    'notes' => $input['notes'],
                    'updated_by' => $actor->id,
                    'updated_at' => $now,
                ]);
                $buyer->save();
                $buyer->load(['creator', 'updater']);

                $serialized = BuyerResource::serialize($buyer);
                $operationId = (string) Str::uuid();
                $status = $id === null ? 201 : 200;

                $receiptPayload = ['data' => [
                    'operation_id' => $operationId,
                    'chapter_id' => $chapter,
                    'actor_id' => $actor->id,
                    'operation_name' => $operation,
                    'action_key' => $scope['key'],
                    'resource_kind' => 'buyer',
                    'resource_id' => $buyer->id,
                    'committed_version' => (int) $buyer->version,
                    'committed_material_version' => (int) $buyer->material_version,
                    'status_code' => $status,
                    'committed_at' => $nowImmutable->format('Y-m-d\TH:i:s.u\Z'),
                    'outcome' => 'committed',
                    'result' => $serialized,
                ]];

                ActionReceipt::create($scope + [
                    'id' => $operationId,
                    'fingerprint' => $fingerprint,
                    'status' => $status,
                    'result' => $receiptPayload,
                ]);

                $this->outbox->recordIntent(
                    'stage3.buyer.changed.v1',
                    $chapter,
                    $buyer->id,
                    (int) $buyer->version,
                    (int) $buyer->material_version,
                    committedAt: $nowImmutable,
                );

                return response()->json(['data' => $serialized], $status, ['X-Action-Replayed' => 'false']);
            });
        } catch (UniqueConstraintViolationException $exception) {
            $existing = (clone $receipts)->sharedLock()->first();
            if ($existing === null) {
                throw $exception;
            }

            return $this->replay($existing, $fingerprint);
        }
    }

    private function replay(ActionReceipt $existing, string $fingerprint): JsonResponse
    {
        if (! hash_equals($existing->fingerprint, $fingerprint)) {
            throw new ContractException(
                409,
                'action_key_conflict',
                'X-Action-Key was already committed with a different canonical payload.',
                ['failed_intent_committed' => false, 'current' => null, 'setup_blockers' => []]
            );
        }

        $body = ['data' => $existing->result['data']['result']];

        return response()->json($body, $existing->status, ['X-Action-Replayed' => 'true']);
    }

    private function parseLimit(?string $raw): int
    {
        if ($raw === null) {
            return 25;
        }
        if (! preg_match('/\A[1-9][0-9]{0,2}\z/', $raw)) {
            throw new ContractException(400, 'invalid_selector', 'Invalid limit selector.');
        }
        $limit = (int) $raw;
        if ($limit < 1 || $limit > 100) {
            throw new ContractException(400, 'invalid_selector', 'Invalid limit selector.');
        }

        return $limit;
    }

    private function parseSearch(?string $raw): ?string
    {
        if ($raw === null) {
            return null;
        }
        $trimmed = trim($raw, ' ');
        if ($trimmed === '' || ! preg_match('/\S/u', $trimmed) || mb_strlen($trimmed) > 80) {
            throw new ContractException(400, 'invalid_selector', 'Search query q must not be blank.');
        }

        return $trimmed;
    }

    /** @param list<?string> $haystacks */
    private function matches(string $search, array $haystacks): bool
    {
        foreach ($haystacks as $value) {
            if (is_string($value) && $value !== '' && mb_stripos($value, $search) !== false) {
                return true;
            }
        }

        return false;
    }
}
