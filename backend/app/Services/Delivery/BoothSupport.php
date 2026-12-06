<?php

declare(strict_types=1);

namespace App\Services\Delivery;

use App\Exceptions\ContractException;
use App\Http\Requests\AuthInput;
use App\Models\ActionReceipt;
use App\Models\Booth;
use App\Models\BoothFloatMovement;
use App\Models\BoothHistory;
use App\Models\PolicyRecord;
use App\Services\Authority\ChapterAuthority;
use App\Services\Shared\BcMath;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Str;
use Throwable;

final class BoothSupport
{
    public const ACTIONS = [
        'createBooth' => 'booths.manage',
        'replaceBooth' => 'booths.manage',
        'submitBooth' => 'booths.manage',
        'approveBoothOperational' => 'booths.approve_operational',
        'approveBoothFinancial' => 'booths.approve_financial',
        'returnBoothForRevision' => ['booths.approve_operational', 'booths.approve_financial'],
        'reviseBooth' => 'booths.manage',
        'cancelBooth' => 'booths.manage',
        'prepareBoothCheckout' => 'booth_checkouts.prepare',
        'matchBoothCheckoutAcknowledgment' => 'booth_checkouts.acknowledge',
        'postBoothCheckout' => 'booth_checkouts.post',
        'cancelBoothCheckout' => 'booth_checkouts.prepare',
        'recordBoothFloatMovement' => 'booth_remittances.manage',
        'recordBoothLiveSale' => 'booth_sales.record',
        'allocateBoothManualOrBook' => 'booth_manual_or.allocate',
        'voidBoothManualOrReceipt' => 'booth_manual_or.manage',
        'reconcileBoothManualOrBook' => 'booth_manual_or.reconcile',
        'recordBoothManualSale' => 'booth_manual_or.record_sale',
        'recordBoothClosingCount' => 'booth_counts.record',
        'prepareBoothReturn' => 'booth_returns.prepare',
        'matchBoothReturnAcknowledgment' => 'booth_returns.acknowledge',
        'postBoothReturn' => 'booth_returns.post',
        'cancelBoothReturn' => 'booth_returns.prepare',
        'recordBoothRemittance' => ['booth_remittances.manage', 'booth_remittances.independent_verify'],
        'recordBoothCloseoutReview' => 'booth_remittances.review',
        'closeBooth' => 'booths.close',
    ];

    public const SETUP_BOOTH_STATUSES = [
        'draft',
        'pending_approval',
        'operational_approved',
        'financial_approved',
        'approved',
        'returned_for_revision',
        'canceled',
        'checked_out',
        'trading',
        'closing_in_progress',
        'closed',
    ];

    public const PRINT_CSP = "default-src 'none'; style-src 'unsafe-inline'; frame-ancestors 'none'; base-uri 'none'; form-action 'none'";

    public static function allowsOperation(ChapterAuthority $authority, string $operation): bool
    {
        foreach ((array) (self::ACTIONS[$operation] ?? []) as $action) {
            if ($authority->allows($action)) {
                return true;
            }
        }

        return false;
    }

    public static function requireActionKey(Request $request): string
    {
        $values = $request->headers->all('X-Action-Key');
        $raw = count($values) === 1 && is_string($values[0]) ? $values[0] : '';
        if (! preg_match(AuthInput::UUID, $raw)) {
            throw new ContractException(400, 'malformed_request', 'X-Action-Key must be a lowercase UUID.');
        }

        return $raw;
    }

    /** @return array{chapter_id: string, user_id: string, operation: string, key: string, evidence_scope: string} */
    public static function actionScope(string $chapterId, string $userId, string $operation, string $actionKey): array
    {
        return [
            'chapter_id' => $chapterId,
            'user_id' => $userId,
            'operation' => $operation,
            'key' => $actionKey,
            'evidence_scope' => '',
        ];
    }

    public static function storeReceipt(
        array $scope,
        string $fingerprint,
        string $resourceKind,
        string $resourceId,
        int $committedVersion,
        ?int $committedMaterialVersion,
        array $serialized,
        int $statusCode,
        CarbonInterface $now,
        string $operationId,
    ): void {
        ActionReceipt::create($scope + [
            'id' => $operationId,
            'fingerprint' => $fingerprint,
            'status' => $statusCode,
            'result' => ['data' => [
                'operation_id' => $operationId,
                'chapter_id' => $scope['chapter_id'],
                'actor_id' => $scope['user_id'],
                'operation_name' => $scope['operation'],
                'action_key' => $scope['key'],
                'resource_kind' => $resourceKind,
                'resource_id' => $resourceId,
                'committed_version' => $committedVersion,
                'committed_material_version' => $committedMaterialVersion,
                'status_code' => $statusCode,
                'committed_at' => self::formatUtc($now),
                'outcome' => 'committed',
                'result' => $serialized,
            ]],
        ]);
    }

    public static function replay(ActionReceipt $existing, string $fingerprint): JsonResponse
    {
        if (! hash_equals($existing->fingerprint, $fingerprint)) {
            throw self::conflict('action_key_conflict', 'Action key already used with a different payload.');
        }

        return response()
            ->json(['data' => $existing->result['data']['result']], (int) $existing->status)
            ->header('X-Action-Replayed', 'true')
            ->header('Cache-Control', 'no-store');
    }

    public static function createdOrOk(array $serialized, int $statusCode): JsonResponse
    {
        return response()
            ->json(['data' => $serialized], $statusCode)
            ->header('X-Action-Replayed', 'false')
            ->header('Cache-Control', 'no-store');
    }

    /** @param array<string, mixed>|null $current */
    public static function conflict(string $code, string $message, ?array $current = null, array $blockers = []): ContractException
    {
        return new ContractException(409, $code, $message, [
            'failed_intent_committed' => false,
            'current' => $current,
            'setup_blockers' => $blockers,
        ]);
    }

    /** @param list<array<string, mixed>> $blockers */
    public static function setupBlocked(array $blockers, string $message = 'Current approved setup is required for this action.'): ContractException
    {
        return new ContractException(409, 'setup_blocked', $message, [
            'error' => [
                'code' => 'setup_blocked',
                'message' => $message,
                'blockers' => array_values($blockers),
            ],
        ]);
    }

    public static function validationError(string $pointer, string $code, string $message): ContractException
    {
        return new ContractException(422, 'invalid_input', $message, [
            'error' => [
                'code' => 'invalid_input',
                'message' => $message,
                'fields' => [[
                    'pointer' => $pointer,
                    'code' => $code,
                    'message' => $message,
                ]],
            ],
        ]);
    }

    public static function requireUuid(mixed $value, string $pointer, string $label): string
    {
        if (! is_string($value) || ! preg_match(AuthInput::UUID, $value)) {
            throw self::validationError($pointer, 'invalid_format', "{$label} must be a lowercase UUID.");
        }

        return $value;
    }

    public static function parseUtcInstant(mixed $value, string $pointer): CarbonImmutable
    {
        if (! is_string($value) || preg_match('/\A\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}\.\d{6}Z\z/', $value) !== 1) {
            throw self::validationError($pointer, 'invalid_format', "{$pointer} must be a UTC microsecond instant.");
        }
        try {
            $parsed = CarbonImmutable::createFromFormat('Y-m-d\TH:i:s.u\Z', $value, 'UTC');
        } catch (Throwable) {
            throw self::validationError($pointer, 'invalid_format', "{$pointer} is invalid.");
        }
        if ($parsed === false || $parsed->format('Y-m-d\TH:i:s.u\Z') !== $value) {
            throw self::validationError($pointer, 'invalid_format', "{$pointer} is invalid.");
        }

        return $parsed;
    }

    public static function formatUtc(?CarbonInterface $instant): ?string
    {
        return $instant?->copy()->setTimezone('UTC')->format('Y-m-d\TH:i:s.u\Z');
    }

    public static function parseLimit(mixed $raw): int
    {
        if ($raw === null) {
            return 25;
        }
        if (! is_string($raw) || preg_match('/\A[1-9][0-9]*\z/', $raw) !== 1 || (int) $raw > 100) {
            throw new ContractException(400, 'invalid_selector', 'Invalid limit selector.');
        }

        return (int) $raw;
    }

    public static function parseSearch(mixed $raw): ?string
    {
        if ($raw === null) {
            return null;
        }
        if (! is_string($raw) || trim($raw) === '' || strlen($raw) > 120) {
            throw new ContractException(400, 'invalid_selector', 'Invalid search selector.');
        }

        return strtolower(trim($raw));
    }

    public static function rejectUnexpectedFields(array $input, array $allowed, string $prefix = ''): void
    {
        foreach ($input as $key => $_) {
            if (! in_array($key, $allowed, true)) {
                throw self::validationError("{$prefix}/{$key}", 'unexpected_field', "Unexpected field {$key}.");
            }
        }
    }

    /** @return array{policy: PolicyRecord, rules: array<string, mixed>} */
    public static function requireChapterPolicy(string $chapterId, string $policyCode, string $owner, string $schema): array
    {
        $at = now();
        $policies = PolicyRecord::where('chapter_id', $chapterId)
            ->where('policy_code', $policyCode)
            ->orderBy('id')
            ->sharedLock()
            ->get()
            ->sortByDesc('policy_version');

        if ($blocker = ChapterAuthority::policyBlocker($policies, $policyCode, $owner, $schema, at: $at)) {
            throw self::setupBlocked([$blocker]);
        }

        /** @var PolicyRecord $policy */
        $policy = $policies->first(fn (PolicyRecord $row) => ChapterAuthority::policyState($row, $owner, $schema, at: $at) === 'effective');

        return ['policy' => $policy, 'rules' => is_array($policy->rules_json) ? $policy->rules_json : []];
    }

    public static function requireBoothReferenceSeries(string $chapterId): PolicyRecord
    {
        return self::requireChapterPolicy($chapterId, 'reference_series', 'CHAPTER_HEAD', 'BoothReferenceSeriesPolicyValue')['policy'];
    }

    public static function requireBoothPolicy(string $chapterId): array
    {
        return self::requireChapterPolicy($chapterId, 'booth_policy', 'FINANCE', 'BoothPolicyValue')['rules'];
    }

    public static function requirePaymentAccountsPolicy(string $chapterId): PolicyRecord
    {
        return self::requireChapterPolicy($chapterId, 'payment_accounts', 'FINANCE', 'PaymentAccountsPolicyValue')['policy'];
    }

    public static function requireAdjOperationalPolicy(string $chapterId): array
    {
        return self::requireChapterPolicy($chapterId, 'adj_operational_policy', 'CHAPTER_HEAD', 'AdjOperationalPolicyValue')['rules'];
    }

    public static function findBooth(string $chapterId, string $boothId, bool $forUpdate = false): Booth
    {
        $query = Booth::where('chapter_id', $chapterId)->whereKey($boothId);
        $booth = ($forUpdate ? $query->lockForUpdate() : $query->sharedLock())->first();
        if (! $booth) {
            throw new ContractException(404, 'resource_not_found', 'Booth not found.');
        }

        return $booth;
    }

    /** @return list<string> */
    public static function historicalBoothActorIds(Booth $booth): array
    {
        $ids = array_filter([$booth->custodian_id, $booth->cashier_id]);
        $histories = BoothHistory::where('booth_id', $booth->id)->orderBy('version')->get(['snapshot_json']);
        foreach ($histories as $h) {
            $setup = $h->snapshot_json['setup'] ?? [];
            foreach (['custodian_id', 'cashier_id'] as $field) {
                if (! empty($setup[$field]) && is_string($setup[$field])) {
                    $ids[] = $setup[$field];
                }
            }
        }

        return array_values(array_unique($ids));
    }

    public static function parseStockQuantity(mixed $value, int $scale, string $pointer): string
    {
        if (! is_string($value) || preg_match('/\A(?:0|[1-9][0-9]*)(?:\.[0-9]+)?\z/', $value) !== 1) {
            throw self::validationError($pointer, 'invalid_format', "{$pointer} must be a valid non-negative stock quantity.");
        }
        $frac = explode('.', $value, 2)[1] ?? '';
        if (strlen($frac) > $scale) {
            throw self::validationError($pointer, 'invalid_format', "{$pointer} precision exceeds variant quantity_scale.");
        }

        return BcMath::format($value, $scale);
    }

    /** @return array<string, mixed> */
    public static function validateEvidenceBytes(mixed $raw, string $pointer): array
    {
        if (! is_array($raw)) {
            throw self::validationError($pointer, 'required', 'evidence is required.');
        }
        self::rejectUnexpectedFields($raw, ['evidence_id', 'version_id', 'attachments'], $pointer);
        $evId = self::requireUuid($raw['evidence_id'] ?? null, "{$pointer}/evidence_id", 'evidence_id');
        $verId = self::requireUuid($raw['version_id'] ?? null, "{$pointer}/version_id", 'version_id');
        if (! is_array($raw['attachments'] ?? null) || ! array_is_list($raw['attachments']) || $raw['attachments'] === []) {
            throw self::validationError("{$pointer}/attachments", 'required', 'attachments must be a non-empty list.');
        }
        $atts = [];
        foreach ($raw['attachments'] as $i => $att) {
            if (! is_array($att)) {
                throw self::validationError("{$pointer}/attachments/{$i}", 'invalid_type', 'attachment must be an object.');
            }
            self::rejectUnexpectedFields($att, ['attachment_id', 'sha256'], "{$pointer}/attachments/{$i}");
            $attId = self::requireUuid($att['attachment_id'] ?? null, "{$pointer}/attachments/{$i}/attachment_id", 'attachment_id');
            $sha = $att['sha256'] ?? null;
            if (! is_string($sha) || preg_match('/\A[a-f0-9]{64}\z/', $sha) !== 1) {
                throw self::validationError("{$pointer}/attachments/{$i}/sha256", 'invalid_format', 'sha256 must be 64 lowercase hex characters.');
            }
            $atts[] = ['attachment_id' => $attId, 'sha256' => $sha];
        }

        return ['evidence_id' => $evId, 'version_id' => $verId, 'attachments' => $atts];
    }

    public static function requireVariantPricePolicy(string $chapterId, string $variantId): ?array
    {
        $at = now();
        $policies = PolicyRecord::where('chapter_id', $chapterId)
            ->where('policy_code', 'price')
            ->orderBy('id')
            ->sharedLock()
            ->get()
            ->sortByDesc('policy_version');

        $effective = $policies->first(fn (PolicyRecord $row) => ChapterAuthority::policyState($row, 'FINANCE', 'CataloguePricePolicyValue', $variantId, $at) === 'effective');

        return $effective ? (is_array($effective->rules_json) ? $effective->rules_json : null) : null;
    }

    public static function floatOutstandingPhp(string $boothId): string
    {
        $rows = BoothFloatMovement::where('booth_id', $boothId)->orderBy('created_at')->orderBy('id')->lockForUpdate()->get();
        $sum = '0.00';
        foreach ($rows as $row) {
            $sum = $row->direction === 'issue'
                ? BcMath::add($sum, (string) $row->amount_php, 2)
                : BcMath::sub($sum, (string) $row->amount_php, 2);
        }

        return BcMath::format($sum, 2);
    }

    public static function serializeBooth(Booth $booth): array
    {
        return [
            'id' => $booth->id,
            'chapter_id' => $booth->chapter_id,
            'reference' => $booth->reference,
            'status' => $booth->status,
            'version' => (int) $booth->version,
            'material_version' => (int) $booth->material_version,
            'prepared_by' => $booth->prepared_by,
            'setup' => [
                'event_id' => $booth->event_id,
                'name' => $booth->name,
                'location_id' => $booth->location_id,
                'opens_at' => self::formatUtc($booth->opens_at),
                'closes_at' => self::formatUtc($booth->closes_at),
                'custodian_id' => $booth->custodian_id,
                'cashier_id' => $booth->cashier_id,
                'prices' => array_values($booth->prices_json ?? []),
                'authorized_float_php' => BcMath::format((string) $booth->authorized_float_php, 2),
                'remittance_due_at' => self::formatUtc($booth->remittance_due_at),
            ],
            'operational_approval' => $booth->operational_approval_json,
            'financial_approval' => $booth->financial_approval_json,
        ];
    }

    public static function recordBoothHistory(Booth $booth, string $actorId, CarbonInterface $at, ?string $reason = null): void
    {
        BoothHistory::create([
            'id' => (string) Str::uuid(),
            'chapter_id' => $booth->chapter_id,
            'booth_id' => $booth->id,
            'version' => (int) $booth->version,
            'material_version' => (int) $booth->material_version,
            'status' => $booth->status,
            'actor_id' => $actorId,
            'occurred_at' => $at,
            'reason' => $reason,
            'snapshot_json' => self::serializeBooth($booth),
        ]);
    }

    public static function printHtml(string $title, array $rows): Response
    {
        $escapedTitle = e($title);
        $bodyRows = '';
        foreach ($rows as $label => $value) {
            $bodyRows .= '<tr><th>'.e((string) $label).'</th><td>'.e((string) $value).'</td></tr>';
        }
        $html = "<!DOCTYPE html><html lang=\"en\"><head><meta charset=\"utf-8\"><title>{$escapedTitle}</title>"
            .'<style>body{font-family:sans-serif;margin:24px;}table{border-collapse:collapse;width:100%;}th,td{border:1px solid #ccc;padding:6px 10px;text-align:left;}</style>'
            ."</head><body><h1>{$escapedTitle}</h1><table>{$bodyRows}</table></body></html>";

        return response($html, 200, [
            'Content-Type' => 'text/html; charset=utf-8',
            'Cache-Control' => 'no-store',
            'Content-Security-Policy' => self::PRINT_CSP,
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
