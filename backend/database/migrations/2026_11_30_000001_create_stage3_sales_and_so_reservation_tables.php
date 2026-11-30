<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('buyers', function (Blueprint $table): void {
            $table->string('name')->nullable()->change();
            $table->string('status', 32)->default('active')->after('chapter_id');
            $table->string('buyer_type', 32)->default('external')->after('status');
            $table->string('display_name', 160)->nullable()->after('buyer_type');
            $table->string('member_reference', 80)->nullable()->after('address');
            $table->string('notes', 500)->nullable()->after('member_reference');
            $table->unsignedInteger('version')->default(1)->after('notes');
            $table->unsignedInteger('material_version')->default(1)->after('version');
            $table->uuid('created_by')->nullable()->after('material_version');
            $table->uuid('updated_by')->nullable()->after('created_by');
            $table->dateTime('created_at', 6)->nullable()->change();
            $table->dateTime('updated_at', 6)->nullable()->change();

            $table->index(['chapter_id', 'status', 'display_name'], 'buyers_chapter_status_display_idx');
            $table->index(['chapter_id', 'buyer_type'], 'buyers_chapter_type_idx');
        });

        $hasSoNumberUnique = Schema::hasIndex('sales_orders', 'sales_orders_so_number_unique');
        Schema::table('sales_orders', function (Blueprint $table) use ($hasSoNumberUnique): void {
            if ($hasSoNumberUnique) {
                $table->dropUnique('sales_orders_so_number_unique');
            }
            $table->string('so_number')->nullable()->change();
            $table->date('order_date')->nullable()->change();
            $table->date('target_delivery_date')->nullable()->change();
            $table->string('created_by')->nullable()->change();
            $table->dateTime('created_at', 6)->nullable()->change();
            $table->dateTime('updated_at', 6)->nullable()->change();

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
            $table->decimal('ordered_quantity', 18, 6)->change();
            $table->decimal('reserved_quantity', 18, 6)->default(0)->change();
            $table->decimal('backordered_quantity', 18, 6)->default(0)->change();
            $table->decimal('delivered_quantity', 18, 6)->default(0)->change();
            $table->decimal('unit_price', 14, 2)->nullable()->change();
            $table->decimal('line_total', 14, 2)->nullable()->change();
            $table->dateTime('created_at', 6)->nullable()->change();
            $table->dateTime('updated_at', 6)->nullable()->change();

            $table->unsignedInteger('line_number')->default(1)->after('so_id');
            $table->unsignedTinyInteger('quantity_scale')->default(0)->after('unit_id');
            $table->decimal('shortage_quantity', 18, 6)->default(0)->after('reserved_quantity');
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
                'line_number', 'quantity_scale', 'shortage_quantity', 'accepted_backorder_quantity',
                'fulfilled_quantity', 'canceled_quantity', 'demand_state', 'approved_unit_price_php',
                'price_policy_id', 'price_policy_version', 'discount_percent', 'discount_reason',
                'effective_unit_price_php', 'line_net_php', 'rsv_01_expires_at', 'rsv_04_funding_expires_at',
                'approved_procurement_cost_php', 'verified_designated_funding_php', 'funding_designation_ids', 'notes',
            ]);
        });

        $hasSoNumberUnique = Schema::hasIndex('sales_orders', 'sales_orders_so_number_unique');
        Schema::table('sales_orders', function (Blueprint $table) use ($hasSoNumberUnique): void {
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
            if (! $hasSoNumberUnique) {
                $table->unique('so_number', 'sales_orders_so_number_unique');
            }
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
};
