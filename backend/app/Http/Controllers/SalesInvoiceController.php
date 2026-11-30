<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Exceptions\ContractException;
use App\Http\Requests\Stage3Input;
use App\Http\Resources\SalesInvoiceResource;
use App\Models\Payment;
use App\Models\SalesInvoice;
use App\Models\SalesInvoiceHistory;
use App\Models\SalesOrder;
use App\Services\Authority\ChapterAuthority;
use App\Services\Sales\SalesInvoiceService;
use App\Services\Shared\CanonicalJson;
use App\Services\Shared\SnapshotPage;
use App\Services\Stage3\Stage3Support;
use Brick\Math\BigDecimal;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use stdClass;

class SalesInvoiceController extends Controller
{
    private const STATUSES = ['issued', 'adjusted'];

    private const ELIGIBLE_FOR = ['payment', 'adjust', 'print'];

    public function __construct(private readonly SalesInvoiceService $service) {}

    public function index(Request $request, string $chapterId): JsonResponse
    {
        $selectors = Stage3Input::selectors($request, ['limit', 'cursor', 'q', 'so_id', 'status', 'eligible_for']);
        $limit = Stage3Input::parseLimit($selectors['limit'] ?? null);
        $search = Stage3Input::parseSearch($selectors['q'] ?? null);

        $soId = isset($selectors['so_id']) ? Stage3Input::requireUuid($selectors['so_id'], 'so_id') : null;
        $status = $selectors['status'] ?? null;
        if ($status !== null && ! in_array($status, self::STATUSES, true)) {
            throw new ContractException(400, 'invalid_selector', 'Invalid status selector.');
        }
        $eligibleFor = $selectors['eligible_for'] ?? null;
        if ($eligibleFor !== null && ! in_array($eligibleFor, self::ELIGIBLE_FOR, true)) {
            throw new ContractException(400, 'invalid_selector', 'Invalid eligible_for selector.');
        }

        $query = SalesInvoice::where('chapter_id', $chapterId)->with(['lines', 'adjustments']);
        if ($soId !== null) {
            $query->where('so_id', $soId);
        }
        if ($status !== null) {
            $query->where('status', $status);
        }

        $rows = $query->orderByDesc('issued_at')->orderBy('id')->sharedLock()->get();
        if ($eligibleFor !== null) {
            $rows = $rows->filter(fn (SalesInvoice $si) => match ($eligibleFor) {
                'payment' => BigDecimal::of($si->net_invoice_due_php)->isPositive(),
                'adjust' => BigDecimal::of($si->net_invoice_due_php)->isPositive(),
                'print' => true,
                default => false,
            });
        }
        if ($search !== null) {
            $rows = $rows->filter(function (SalesInvoice $si) use ($search): bool {
                foreach ([
                    $si->id,
                    $si->si_reference,
                    $si->so_reference,
                    $si->buyer_snapshot['display_name'] ?? null,
                    $si->buyer_snapshot['organization_name'] ?? null,
                ] as $candidate) {
                    if (is_string($candidate) && $candidate !== '' && mb_stripos($candidate, $search) !== false) {
                        return true;
                    }
                }

                return false;
            });
        }

        $items = $rows->map(fn (SalesInvoice $si) => SalesInvoiceResource::format($si))->values()->all();
        $filterHash = CanonicalJson::sha256([
            'q' => $search === null ? null : mb_strtolower($search),
            'so_id' => $soId,
            'status' => $status,
            'eligible_for' => $eligibleFor,
        ]);
        $version = 1 + (int) hexdec(substr(CanonicalJson::sha256($items), 0, 7));

        return SnapshotPage::response($request, $chapterId, 'sales-invoices', [$filterHash], $limit, $selectors['cursor'] ?? null, $items, $version);
    }

    public function store(Request $request, string $chapterId, string $soId): JsonResponse
    {
        $soId = Stage3Input::requireUuid($soId, 'so_id');
        [$actionKey, $input] = Stage3Input::write($request, static function (stdClass $raw, array &$errors): array {
            $vals = Stage3Input::closedObject($raw, ['expected_so_version', 'expected_so_material_version', 'notes'], '', $errors);

            return [
                'expected_so_version' => Stage3Input::positiveInt($vals['expected_so_version'] ?? null, '/expected_so_version', $errors),
                'expected_so_material_version' => Stage3Input::positiveInt($vals['expected_so_material_version'] ?? null, '/expected_so_material_version', $errors),
                'notes' => Stage3Input::text($vals['notes'] ?? null, '/notes', $errors, 500, nullable: true),
            ];
        });

        return $this->service->issue($chapterId, $soId, $request->user(), $actionKey, $input);
    }

    public function show(Request $request, string $chapterId, string $siId): JsonResponse
    {
        Stage3Input::selectors($request);
        $si = $this->findInvoice($chapterId, $siId)->load(['lines', 'adjustments']);

        return response()->json(['data' => SalesInvoiceResource::format($si)]);
    }

    public function adjust(Request $request, string $chapterId, string $siId): JsonResponse
    {
        $siId = Stage3Input::requireUuid($siId, 'si_id');
        [$actionKey, $input] = Stage3Input::write($request, static function (stdClass $raw, array &$errors): array {
            $vals = Stage3Input::closedObject($raw, ['expected_version', 'expected_material_version', 'kind', 'reason', 'lines'], '', $errors);
            $lines = [];
            $rawLines = $vals['lines'] ?? null;
            if (! is_array($rawLines) || count($rawLines) < 1 || count($rawLines) > 100) {
                $errors[] = Stage3Input::error('/lines', 'invalid_list', 'lines must contain 1 to 100 items.');
            } else {
                foreach ($rawLines as $idx => $rawLine) {
                    $lineVals = Stage3Input::closedObject($rawLine, ['si_line_id', 'quantity_reduced', 'adjustment_amount_php'], "/lines/{$idx}", $errors);
                    $lines[] = [
                        'si_line_id' => Stage3Input::uuid($lineVals['si_line_id'] ?? null, "/lines/{$idx}/si_line_id", $errors) ?? '',
                        'quantity_reduced' => Stage3Input::quantity($lineVals['quantity_reduced'] ?? null, "/lines/{$idx}/quantity_reduced", $errors, positive: false),
                        'adjustment_amount_php' => Stage3Input::money($lineVals['adjustment_amount_php'] ?? null, "/lines/{$idx}/adjustment_amount_php", $errors, negative: true),
                    ];
                }
            }

            return [
                'expected_version' => Stage3Input::positiveInt($vals['expected_version'] ?? null, '/expected_version', $errors),
                'expected_material_version' => Stage3Input::positiveInt($vals['expected_material_version'] ?? null, '/expected_material_version', $errors),
                'kind' => Stage3Input::enum($vals['kind'] ?? null, SalesInvoiceService::ADJUSTMENT_KINDS, '/kind', $errors),
                'reason' => Stage3Input::text($vals['reason'] ?? null, '/reason', $errors, 500, nullable: false) ?? '',
                'lines' => $lines,
            ];
        });

        return $this->service->recordAdjustment($chapterId, $siId, $request->user(), $actionKey, $input);
    }

    public function history(Request $request, string $chapterId, string $siId): JsonResponse
    {
        $selectors = Stage3Input::selectors($request, ['limit', 'cursor']);
        $limit = Stage3Input::parseLimit($selectors['limit'] ?? null);
        $si = $this->findInvoice($chapterId, $siId);

        $items = SalesInvoiceHistory::where('si_id', $si->id)
            ->orderByDesc('sequence_no')
            ->sharedLock()
            ->get()
            ->map(fn (SalesInvoiceHistory $entry) => [
                'id' => $entry->id,
                'version' => (int) $entry->version,
                'material_version' => (int) $entry->material_version,
                'action' => $entry->action,
                'from_status' => $entry->from_status,
                'to_status' => $entry->to_status,
                'actor' => $entry->actor,
                'reason' => $entry->reason,
                'si_reference' => $entry->si_reference,
                'occurred_at' => Stage3Support::instant($entry->occurred_at),
            ])
            ->values()
            ->all();

        $version = 1 + (int) hexdec(substr(CanonicalJson::sha256($items), 0, 7));

        return SnapshotPage::response($request, $chapterId, "sales-invoice-history:{$si->id}", [CanonicalJson::sha256([])], $limit, $selectors['cursor'] ?? null, $items, $version);
    }

    public function related(Request $request, string $chapterId, string $siId): JsonResponse
    {
        $selectors = Stage3Input::selectors($request, ['limit', 'cursor']);
        $limit = Stage3Input::parseLimit($selectors['limit'] ?? null);
        $authority = $request->attributes->get(ChapterAuthority::class);
        $si = $this->findInvoice($chapterId, $siId);

        $links = [];
        if ($so = SalesOrder::where('chapter_id', $chapterId)->whereKey($si->so_id)->sharedLock()->first()) {
            $links[] = [
                'kind' => 'sales_order',
                'id' => $so->id,
                'reference' => Stage3Support::soReference($so),
                'material_version' => (int) ($so->material_version ?? 1),
                'state' => (string) $so->status,
            ];
        }
        if ($authority->allows('payments.read')) {
            $payments = Payment::where('chapter_id', $chapterId)
                ->where(fn ($q) => $q->where('si_id', $si->id)->orWhere('so_id', $si->so_id))
                ->orderBy('id')
                ->sharedLock()
                ->get();
            foreach ($payments as $payment) {
                $links[] = [
                    'kind' => $payment->or_reference !== null ? 'official_receipt' : 'payment',
                    'id' => $payment->id,
                    'reference' => $payment->or_reference ?? $payment->channel_transaction_reference,
                    'material_version' => (int) $payment->material_version,
                    'state' => (string) $payment->status,
                ];
            }
        }

        usort($links, fn (array $a, array $b) => [$a['kind'], $a['id']] <=> [$b['kind'], $b['id']]);
        $version = 1 + (int) hexdec(substr(CanonicalJson::sha256($links), 0, 7));

        return SnapshotPage::response($request, $chapterId, "sales-invoice-related:{$si->id}", [CanonicalJson::sha256([])], $limit, $selectors['cursor'] ?? null, $links, $version);
    }

    public function print(Request $request, string $chapterId, string $siId): Response
    {
        Stage3Input::selectors($request);
        $si = $this->findInvoice($chapterId, $siId)->load(['lines', 'adjustments']);

        return response()->view('sales.invoice-print', [
            'invoice' => SalesInvoiceResource::format($si),
            'chapter' => $request->attributes->get('chapter')->name,
        ], 200, [
            'Content-Security-Policy' => "default-src 'none'; style-src 'unsafe-inline'; frame-ancestors 'none'; base-uri 'none'; form-action 'none'",
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    private function findInvoice(string $chapterId, string $siId): SalesInvoice
    {
        Stage3Input::requireUuid($siId, 'si_id');

        return SalesInvoice::where('chapter_id', $chapterId)->whereKey($siId)->sharedLock()->first()
            ?? throw Stage3Support::notFound();
    }
}
