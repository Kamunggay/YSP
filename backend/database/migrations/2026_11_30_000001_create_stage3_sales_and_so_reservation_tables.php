<?php

use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const UUID_PATTERN = '/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/i';

    public function up(): void
    {
        Schema::table('buyers', function (Blueprint $table): void {
            $table->string('status', 32)->default('active')->after('chapter_id');
            $table->string('buyer_type', 32)->default('external')->after('status');
            $table->string('display_name', 160)->nullable()->after('buyer_type');
            $table->string('member_reference', 80)->nullable()->after('address');
            $table->string('notes', 500)->nullable()->after('member_reference');
            $table->unsignedInteger('version')->default(1)->after('notes');
            $table->unsignedInteger('material_version')->default(1)->after('version');
            $table->uuid('created_by')->nullable()->after('material_version');
            $table->uuid('updated_by')->nullable()->after('created_by');

            $table->index(['chapter_id', 'status', 'display_name'], 'buyers_chapter_status_display_idx');
            $table->index(['chapter_id', 'buyer_type'], 'buyers_chapter_type_idx');
        });

        Schema::table('sales_orders', function (Blueprint $table): void {
            $table->string('so_reference', 80)->nullable()->after('chapter_id');
            $table->json('buyer_snapshot')->nullable()->after('buyer_id');
            $table->string('order_kind', 32)->default('standard')->after('buyer_snapshot');
            $table->dateTime('pickup_deadline_at', 6)->nullable()->after('order_kind');
            $table->string('currency', 8)->default('PHP')->after('pickup_deadline_at');
            $table->decimal('gross_total_php', 14, 2)->nullable()->after('currency');
            $table->decimal('discount_total_php', 14, 2)->nullable()->after('gross_total_php');
            $table->decimal('net_total_php', 14, 2)->nullable()->after('discount_total_php');
            $table->string('price_policy_status', 32)->default('unpriced')->after('net_total_php');
            $table->uuid('so_sales_policy_id')->nullable()->after('price_policy_status');
            $table->unsignedInteger('so_sales_policy_version')->nullable()->after('so_sales_policy_id');
            $table->uuid('prepared_by')->nullable()->after('so_sales_policy_version');
            $table->uuid('reviewed_by')->nullable()->after('prepared_by');
            $table->dateTime('reviewed_at', 6)->nullable()->after('reviewed_by');
            $table->string('review_decision', 32)->nullable()->after('reviewed_at');
            $table->string('review_reason', 500)->nullable()->after('review_decision');
            $table->uuid('canceled_by')->nullable()->after('review_reason');
            $table->dateTime('canceled_at', 6)->nullable()->after('canceled_by');
            $table->string('cancellation_reason', 500)->nullable()->after('canceled_at');
            $table->json('acceptance_summary')->nullable()->after('cancellation_reason');
            $table->unsignedInteger('material_version')->default(1)->after('version');
            $table->string('financial_resolution_status', 40)->default('none')->after('material_version');
            $table->boolean('blocks_so_closure')->default(false)->after('financial_resolution_status');
            $table->string('notes', 500)->nullable()->after('blocks_so_closure');

            $table->unique(['chapter_id', 'so_reference'], 'sales_orders_chapter_reference_unique');
            $table->index(['chapter_id', 'status', 'created_at'], 'sales_orders_chapter_status_created_idx');
        });

        Schema::table('sales_order_lines', function (Blueprint $table): void {
            $table->decimal('canonical_ordered_quantity', 18, 6)->nullable()->after('ordered_quantity');
            $table->decimal('canonical_reserved_quantity', 18, 6)->nullable()->after('reserved_quantity');
            $table->unsignedInteger('line_number')->default(1)->after('so_id');
            $table->unsignedTinyInteger('quantity_scale')->default(0)->after('unit_id');
            $table->decimal('shortage_quantity', 18, 6)->default(0)->after('canonical_reserved_quantity');
            $table->decimal('accepted_backorder_quantity', 18, 6)->default(0)->after('shortage_quantity');
            $table->decimal('fulfilled_quantity', 18, 6)->default(0)->after('accepted_backorder_quantity');
            $table->decimal('canceled_quantity', 18, 6)->default(0)->after('fulfilled_quantity');
            $table->string('demand_state', 48)->default('unsplit')->after('canceled_quantity');
            $table->decimal('approved_unit_price_php', 14, 2)->nullable()->after('demand_state');
            $table->uuid('price_policy_id')->nullable()->after('approved_unit_price_php');
            $table->unsignedInteger('price_policy_version')->nullable()->after('price_policy_id');
            $table->decimal('discount_percent', 5, 2)->default(0)->after('price_policy_version');
            $table->string('discount_reason', 300)->nullable()->after('discount_percent');
            $table->decimal('effective_unit_price_php', 14, 2)->nullable()->after('discount_reason');
            $table->decimal('line_net_php', 14, 2)->nullable()->after('effective_unit_price_php');
            $table->dateTime('rsv_01_expires_at', 6)->nullable()->after('line_net_php');
            $table->dateTime('rsv_04_funding_expires_at', 6)->nullable()->after('rsv_01_expires_at');
            $table->decimal('approved_procurement_cost_php', 14, 2)->nullable()->after('rsv_04_funding_expires_at');
            $table->decimal('verified_designated_funding_php', 14, 2)->default(0)->after('approved_procurement_cost_php');
            $table->json('funding_designation_ids')->nullable()->after('verified_designated_funding_php');
            $table->string('notes', 300)->nullable()->after('funding_designation_ids');

            $table->index(['so_id', 'line_number'], 'sales_order_lines_so_line_number_idx');
            $table->index(['variant_id', 'demand_state'], 'sales_order_lines_variant_state_idx');
        });

        Schema::create('so_stock_reservations', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('chapter_id');
            $table->foreignUuid('so_id')->constrained('sales_orders')->cascadeOnDelete();
            $table->foreignUuid('so_line_id')->constrained('sales_order_lines')->cascadeOnDelete();
            $table->uuid('variant_id');
            $table->uuid('unit_id');
            $table->unsignedTinyInteger('quantity_scale')->default(0);
            $table->string('status', 48);
            $table->decimal('quantity_reserved', 18, 6);
            $table->decimal('quantity_consumed', 18, 6)->default(0);
            $table->decimal('quantity_released', 18, 6)->default(0);
            $table->decimal('quantity_active', 18, 6);
            $table->json('excluded_non_saleable_lot_ids')->nullable();
            $table->dateTime('rsv_01_expires_at', 6)->nullable();
            $table->dateTime('protected_at', 6)->nullable();
            $table->uuid('protected_by_payment_id')->nullable();
            $table->uuid('source_receiving_report_id')->nullable();
            $table->dateTime('expired_at', 6)->nullable();
            $table->dateTime('released_at', 6)->nullable();
            $table->string('release_reason', 500)->nullable();
            $table->uuid('created_by')->nullable();
            $table->unsignedInteger('version')->default(1);
            $table->timestamps(6);

            $table->index(['chapter_id', 'so_id'], 'so_res_chapter_so_idx');
            $table->index(['chapter_id', 'so_line_id', 'status'], 'so_res_line_status_idx');
            $table->index(['chapter_id', 'variant_id', 'status'], 'so_res_variant_status_idx');
            $table->index(['status', 'rsv_01_expires_at'], 'so_res_status_expiry_idx');
        });

        Schema::create('so_reservation_lot_intervals', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('chapter_id');
            $table->foreignUuid('so_reservation_id')->constrained('so_stock_reservations')->cascadeOnDelete();
            $table->uuid('so_id');
            $table->uuid('so_line_id');
            $table->uuid('lot_id');
            $table->uuid('basis_segment_id');
            $table->decimal('offset_quantity', 18, 6);
            $table->decimal('quantity', 18, 6);
            $table->decimal('consumed_quantity', 18, 6)->default(0);
            $table->decimal('released_quantity', 18, 6)->default(0);
            $table->string('status', 32)->default('active');
            $table->timestamps(6);

            $table->index(['chapter_id', 'lot_id', 'status'], 'so_res_int_lot_status_idx');
            $table->index(['so_reservation_id', 'status'], 'so_res_int_res_status_idx');
        });

        Schema::create('sales_order_versions', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('chapter_id');
            $table->foreignUuid('so_id')->constrained('sales_orders')->cascadeOnDelete();
            $table->unsignedInteger('version');
            $table->unsignedInteger('material_version');
            $table->string('action', 48);
            $table->uuid('actor_user_id')->nullable();
            $table->json('snapshot_json');
            $table->dateTime('recorded_at', 6);

            $table->unique(['so_id', 'version'], 'so_versions_so_version_unique');
        });

        Schema::create('sales_order_history', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('chapter_id');
            $table->foreignUuid('so_id')->constrained('sales_orders')->cascadeOnDelete();
            $table->unsignedInteger('sequence_no');
            $table->unsignedInteger('version');
            $table->unsignedInteger('material_version');
            $table->string('action', 48);
            $table->string('from_status', 48)->nullable();
            $table->string('to_status', 48);
            $table->json('actor_json');
            $table->string('reason', 500)->nullable();
            $table->string('so_reference', 80)->nullable();
            $table->json('details_json')->nullable();
            $table->dateTime('recorded_at', 6);

            $table->unique(['so_id', 'sequence_no'], 'so_history_so_sequence_unique');
            $table->index(['so_id', 'version', 'id'], 'so_history_so_version_idx');
        });

        Schema::create('sales_order_communications', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('chapter_id');
            $table->foreignUuid('so_id')->constrained('sales_orders')->cascadeOnDelete();
            $table->string('channel', 32);
            $table->string('purpose', 48);
            $table->string('outcome', 48);
            $table->dateTime('communicated_at', 6);
            $table->uuid('officer_user_id');
            $table->json('officer_json');
            $table->string('summary', 500);
            $table->dateTime('next_follow_up_at', 6)->nullable();
            $table->boolean('clears_expiry_alert')->default(false);
            $table->unsignedInteger('version');
            $table->unsignedInteger('material_version');
            $table->dateTime('created_at', 6);

            $table->index(['chapter_id', 'so_id', 'communicated_at'], 'so_comms_chapter_so_comm_idx');
        });

        Schema::create('financial_resolution_obligations', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('chapter_id');
            $table->foreignUuid('so_id')->constrained('sales_orders')->cascadeOnDelete();
            $table->uuid('so_line_id')->nullable();
            $table->string('status', 40)->default('pending_stage4_resolution');
            $table->string('kind', 48);
            $table->decimal('amount_php', 14, 2);
            $table->json('or_ids');
            $table->uuid('repf_id')->nullable();
            $table->uuid('po_id')->nullable();
            $table->boolean('linked_demand_canceled')->default(false);
            $table->boolean('blocks_so_closure')->default(true);
            $table->boolean('read_only_in_stage3')->default(true);
            $table->string('reason', 500);
            $table->dateTime('created_at', 6);
            $table->uuid('created_by')->nullable();

            $table->index(['chapter_id', 'so_id', 'status'], 'fin_res_obl_chapter_so_status_idx');
        });

        if (Schema::hasTable('repf_lines') && ! Schema::hasColumn('repf_lines', 'so_id')) {
            Schema::table('repf_lines', function (Blueprint $table): void {
                $table->uuid('so_id')->nullable()->after('rf_line_id');
                $table->uuid('so_line_id')->nullable()->after('so_id');
                $table->json('funding_designation_ids')->nullable()->after('so_line_id');
                $table->index(['so_id', 'so_line_id'], 'repf_lines_so_idx');
            });
        }

        if (Schema::hasTable('purchase_order_lines') && ! Schema::hasColumn('purchase_order_lines', 'so_id')) {
            Schema::table('purchase_order_lines', function (Blueprint $table): void {
                $table->uuid('so_id')->nullable()->after('repf_line_id');
                $table->uuid('so_line_id')->nullable()->after('so_id');
                $table->index(['so_id', 'so_line_id'], 'po_lines_so_idx');
            });
        }

        $this->backfillLegacySalesData();
    }

    public function down(): void
    {
        if (Schema::hasTable('purchase_order_lines') && Schema::hasColumn('purchase_order_lines', 'so_id')) {
            Schema::table('purchase_order_lines', function (Blueprint $table): void {
                $table->dropIndex('po_lines_so_idx');
                $table->dropColumn(['so_id', 'so_line_id']);
            });
        }

        if (Schema::hasTable('repf_lines') && Schema::hasColumn('repf_lines', 'so_id')) {
            Schema::table('repf_lines', function (Blueprint $table): void {
                $table->dropIndex('repf_lines_so_idx');
                $table->dropColumn(['so_id', 'so_line_id', 'funding_designation_ids']);
            });
        }

        Schema::dropIfExists('financial_resolution_obligations');
        Schema::dropIfExists('sales_order_communications');
        Schema::dropIfExists('sales_order_history');
        Schema::dropIfExists('sales_order_versions');
        Schema::dropIfExists('so_reservation_lot_intervals');
        Schema::dropIfExists('so_stock_reservations');

        Schema::table('sales_order_lines', function (Blueprint $table): void {
            $table->dropIndex('sales_order_lines_so_line_number_idx');
            $table->dropIndex('sales_order_lines_variant_state_idx');
            $table->dropColumn([
                'canonical_ordered_quantity', 'canonical_reserved_quantity',
                'line_number', 'quantity_scale', 'shortage_quantity', 'accepted_backorder_quantity',
                'fulfilled_quantity', 'canceled_quantity', 'demand_state', 'approved_unit_price_php',
                'price_policy_id', 'price_policy_version', 'discount_percent', 'discount_reason',
                'effective_unit_price_php', 'line_net_php', 'rsv_01_expires_at', 'rsv_04_funding_expires_at',
                'approved_procurement_cost_php', 'verified_designated_funding_php', 'funding_designation_ids', 'notes',
            ]);
        });

        Schema::table('sales_orders', function (Blueprint $table): void {
            $table->dropUnique('sales_orders_chapter_reference_unique');
            $table->dropIndex('sales_orders_chapter_status_created_idx');
            $table->dropColumn([
                'so_reference', 'buyer_snapshot', 'order_kind', 'pickup_deadline_at', 'currency',
                'gross_total_php', 'discount_total_php', 'net_total_php', 'price_policy_status',
                'so_sales_policy_id', 'so_sales_policy_version', 'prepared_by', 'reviewed_by',
                'reviewed_at', 'review_decision', 'review_reason', 'canceled_by', 'canceled_at',
                'cancellation_reason', 'acceptance_summary', 'material_version',
                'financial_resolution_status', 'blocks_so_closure', 'notes',
            ]);
        });

        Schema::table('buyers', function (Blueprint $table): void {
            $table->dropIndex('buyers_chapter_status_display_idx');
            $table->dropIndex('buyers_chapter_type_idx');
            $table->dropColumn([
                'status', 'buyer_type', 'display_name', 'member_reference',
                'notes', 'version', 'material_version', 'created_by', 'updated_by',
            ]);
        });
    }

    private function backfillLegacySalesData(): void
    {
        $buyers = DB::table('buyers')->orderBy('id')->get();
        foreach ($buyers as $buyer) {
            if ($buyer->display_name !== null) {
                continue;
            }
            $displayName = $this->boundedString($buyer->name, 160) ?? 'Buyer';
            DB::table('buyers')->where('id', $buyer->id)->update([
                'display_name' => $displayName,
            ]);
        }

        $buyersById = DB::table('buyers')->get()->keyBy('id');
        $usedReferences = [];
        $orders = DB::table('sales_orders')->orderBy('id')->get();
        foreach ($orders as $order) {
            if ($order->so_reference !== null && $order->so_reference !== '') {
                $usedReferences[$order->chapter_id][mb_strtolower($order->so_reference)] = true;
            }
        }

        $soChapterById = [];
        foreach ($orders as $order) {
            $soChapterById[$order->id] = $order->chapter_id;
            $update = [];

            if ($order->buyer_snapshot === null) {
                $buyer = $buyersById->get($order->buyer_id);
                if ($buyer !== null && $buyer->chapter_id === $order->chapter_id) {
                    $update['buyer_snapshot'] = json_encode($this->buyerSnapshot($buyer), JSON_THROW_ON_ERROR);
                }
            }

            if ($order->so_reference === null) {
                $candidateRef = $this->boundedString($order->so_number, 80);
                $candidateKey = $candidateRef !== null ? mb_strtolower($candidateRef) : null;
                if ($candidateRef !== null && $candidateKey !== null && ! isset($usedReferences[$order->chapter_id][$candidateKey])) {
                    $usedReferences[$order->chapter_id][$candidateKey] = true;
                    $update['so_reference'] = $candidateRef;
                }
            }

            if ($order->prepared_by === null && $this->isUuid($order->created_by)) {
                $update['prepared_by'] = strtolower((string) $order->created_by);
            }

            if ($order->reviewed_by === null && $this->isUuid($order->approved_by)) {
                $update['reviewed_by'] = strtolower((string) $order->approved_by);
            }

            if ($update !== []) {
                DB::table('sales_orders')->where('id', $order->id)->update($update);
            }
        }

        $variantScales = [];
        if (Schema::hasTable('catalogue_variants')) {
            foreach (DB::table('catalogue_variants')->get(['id', 'chapter_id', 'quantity_scale']) as $variant) {
                $variantScales[$variant->chapter_id.'|'.$variant->id] = (int) $variant->quantity_scale;
            }
        }

        $lineNumbers = [];
        $lines = DB::table('sales_order_lines')->orderBy('so_id')->orderBy('created_at')->orderBy('id')->get();
        foreach ($lines as $line) {
            $lineNumbers[$line->so_id] = ($lineNumbers[$line->so_id] ?? 0) + 1;
            if ($line->canonical_ordered_quantity !== null) {
                continue;
            }

            $ordered = BigDecimal::of((string) ($line->ordered_quantity ?? '0'));
            $reserved = BigDecimal::of((string) ($line->reserved_quantity ?? '0'));
            $backordered = BigDecimal::of((string) ($line->backordered_quantity ?? '0'));
            $delivered = BigDecimal::of((string) ($line->delivered_quantity ?? '0'));

            $maxQtyScale = max(
                $this->significantScale($ordered),
                $this->significantScale($reserved),
                $this->significantScale($backordered),
                $this->significantScale($delivered),
            );

            $chapterId = $soChapterById[$line->so_id] ?? null;
            $variantScale = $chapterId !== null ? ($variantScales[$chapterId.'|'.$line->variant_id] ?? null) : null;
            if ($variantScale !== null && $variantScale >= 0 && $variantScale <= 6 && $maxQtyScale <= $variantScale) {
                $scale = $variantScale;
            } else {
                $scale = $maxQtyScale > 0 ? min(6, max(2, $maxQtyScale)) : 0;
            }

            $update = [
                'line_number' => $lineNumbers[$line->so_id],
                'quantity_scale' => $scale,
                'canonical_ordered_quantity' => (string) $ordered->toScale(6, RoundingMode::HalfUp),
                'canonical_reserved_quantity' => $line->canonical_reserved_quantity ?? (string) $reserved->toScale(6, RoundingMode::HalfUp),
            ];

            if ($backordered->isPositive() && BigDecimal::of((string) ($line->shortage_quantity ?? '0'))->isZero()) {
                $update['shortage_quantity'] = (string) $backordered->toScale(6, RoundingMode::HalfUp);
            }
            if ($delivered->isPositive() && BigDecimal::of((string) ($line->fulfilled_quantity ?? '0'))->isZero()) {
                $update['fulfilled_quantity'] = (string) $delivered->toScale(6, RoundingMode::HalfUp);
            }

            if (($line->demand_state ?? 'unsplit') === 'unsplit') {
                if (strtoupper((string) ($line->line_status ?? '')) === 'CANCELLED') {
                    $update['demand_state'] = 'canceled';
                } elseif ($delivered->compareTo($ordered) >= 0 && $ordered->isPositive()) {
                    $update['demand_state'] = 'fulfilled';
                } elseif ($reserved->isPositive()) {
                    $update['demand_state'] = 'reserved_unpaid';
                }
            }

            DB::table('sales_order_lines')->where('id', $line->id)->update($update);
        }
    }

    /** @return array<string, mixed> */
    private function buyerSnapshot(object $buyer): array
    {
        $rawEmail = is_string($buyer->email ?? null) ? trim($buyer->email) : '';
        $email = $rawEmail !== '' && mb_strlen($rawEmail) <= 160 && filter_var($rawEmail, FILTER_VALIDATE_EMAIL) !== false
            ? $rawEmail
            : null;

        return [
            'buyer_id' => $buyer->id,
            'buyer_material_version' => max(1, (int) ($buyer->material_version ?? 1)),
            'buyer_type' => in_array($buyer->buyer_type ?? '', ['member', 'external'], true) ? $buyer->buyer_type : 'external',
            'display_name' => $this->boundedString($buyer->display_name ?? $buyer->name, 160) ?? 'Buyer',
            'organization_name' => $this->boundedString($buyer->organization_name ?? null, 160),
            'contact_person' => $this->boundedString($buyer->contact_person ?? null, 120),
            'phone' => $this->boundedString($buyer->phone ?? null, 40),
            'email' => $email,
            'address' => $this->boundedString($buyer->address ?? null, 300),
            'member_reference' => $this->boundedString($buyer->member_reference ?? null, 80),
            'login_account_supported' => false,
        ];
    }

    private function boundedString(mixed $value, int $maxLength): ?string
    {
        if (! is_string($value)) {
            return null;
        }
        $trimmed = trim($value);

        return $trimmed === '' ? null : mb_substr($trimmed, 0, $maxLength);
    }

    private function significantScale(BigDecimal $value): int
    {
        $frac = explode('.', (string) $value->toScale(6), 2)[1] ?? '';

        return strlen(rtrim($frac, '0'));
    }

    private function isUuid(mixed $value): bool
    {
        return is_string($value) && preg_match(self::UUID_PATTERN, $value) === 1;
    }
};
