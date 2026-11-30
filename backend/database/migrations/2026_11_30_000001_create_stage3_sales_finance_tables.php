<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('buyers', function (Blueprint $table): void {
            if (! Schema::hasColumn('buyers', 'status')) {
                $table->string('status', 32)->default('active')->after('chapter_id');
            }
            if (! Schema::hasColumn('buyers', 'buyer_type')) {
                $table->string('buyer_type', 32)->default('external')->after('status');
            }
            if (! Schema::hasColumn('buyers', 'member_reference')) {
                $table->string('member_reference', 120)->nullable()->after('address');
            }
            if (! Schema::hasColumn('buyers', 'notes')) {
                $table->text('notes')->nullable()->after('member_reference');
            }
            if (! Schema::hasColumn('buyers', 'version')) {
                $table->unsignedInteger('version')->default(1)->after('notes');
            }
            if (! Schema::hasColumn('buyers', 'material_version')) {
                $table->unsignedInteger('material_version')->default(1)->after('version');
            }
        });

        Schema::table('sales_orders', function (Blueprint $table): void {
            if (! Schema::hasColumn('sales_orders', 'so_reference')) {
                $table->string('so_reference', 80)->nullable()->after('so_number');
            }
            if (! Schema::hasColumn('sales_orders', 'material_version')) {
                $table->unsignedInteger('material_version')->default(1)->after('version');
            }
            if (! Schema::hasColumn('sales_orders', 'order_kind')) {
                $table->string('order_kind', 32)->default('immediate')->after('buyer_id');
            }
            if (! Schema::hasColumn('sales_orders', 'buyer_snapshot')) {
                $table->json('buyer_snapshot')->nullable()->after('buyer_id');
            }
            if (! Schema::hasColumn('sales_orders', 'gross_total_php')) {
                $table->string('gross_total_php', 32)->default('0.00')->after('terms_version');
            }
            if (! Schema::hasColumn('sales_orders', 'discount_total_php')) {
                $table->string('discount_total_php', 32)->default('0.00')->after('gross_total_php');
            }
            if (! Schema::hasColumn('sales_orders', 'net_total_php')) {
                $table->string('net_total_php', 32)->default('0.00')->after('discount_total_php');
            }
            if (! Schema::hasColumn('sales_orders', 'accepted_at')) {
                $table->timestamp('accepted_at', 6)->nullable()->after('buyer_acceptance_status');
            }
            if (! Schema::hasColumn('sales_orders', 'canceled_at')) {
                $table->timestamp('canceled_at', 6)->nullable()->after('accepted_at');
            }
        });

        Schema::table('sales_order_lines', function (Blueprint $table): void {
            if (! Schema::hasColumn('sales_order_lines', 'line_number')) {
                $table->unsignedInteger('line_number')->default(1)->after('so_id');
            }
            if (! Schema::hasColumn('sales_order_lines', 'quantity_scale')) {
                $table->unsignedTinyInteger('quantity_scale')->default(0)->after('unit_id');
            }
            if (! Schema::hasColumn('sales_order_lines', 'available_quantity')) {
                $table->string('available_quantity', 32)->nullable()->after('reserved_quantity');
            }
            if (! Schema::hasColumn('sales_order_lines', 'shortage_quantity')) {
                $table->string('shortage_quantity', 32)->default('0')->after('available_quantity');
            }
            if (! Schema::hasColumn('sales_order_lines', 'accepted_backorder_quantity')) {
                $table->string('accepted_backorder_quantity', 32)->default('0')->after('backordered_quantity');
            }
            if (! Schema::hasColumn('sales_order_lines', 'fulfilled_quantity')) {
                $table->string('fulfilled_quantity', 32)->default('0')->after('delivered_quantity');
            }
            if (! Schema::hasColumn('sales_order_lines', 'canceled_quantity')) {
                $table->string('canceled_quantity', 32)->default('0')->after('fulfilled_quantity');
            }
            if (! Schema::hasColumn('sales_order_lines', 'demand_state')) {
                $table->string('demand_state', 64)->default('split_available')->after('line_status');
            }
            if (! Schema::hasColumn('sales_order_lines', 'approved_unit_price_php')) {
                $table->string('approved_unit_price_php', 32)->nullable()->after('unit_price');
            }
            if (! Schema::hasColumn('sales_order_lines', 'discount_percent')) {
                $table->string('discount_percent', 16)->default('0.00')->after('approved_unit_price_php');
            }
            if (! Schema::hasColumn('sales_order_lines', 'discount_amount_php')) {
                $table->string('discount_amount_php', 32)->default('0.00')->after('discount_percent');
            }
            if (! Schema::hasColumn('sales_order_lines', 'effective_unit_price_php')) {
                $table->string('effective_unit_price_php', 32)->nullable()->after('discount_amount_php');
            }
            if (! Schema::hasColumn('sales_order_lines', 'line_gross_php')) {
                $table->string('line_gross_php', 32)->nullable()->after('effective_unit_price_php');
            }
            if (! Schema::hasColumn('sales_order_lines', 'line_net_php')) {
                $table->string('line_net_php', 32)->nullable()->after('line_total');
            }
            if (! Schema::hasColumn('sales_order_lines', 'price_policy_id')) {
                $table->uuid('price_policy_id')->nullable()->after('line_net_php');
            }
            if (! Schema::hasColumn('sales_order_lines', 'price_policy_version')) {
                $table->unsignedInteger('price_policy_version')->nullable()->after('price_policy_id');
            }
            if (! Schema::hasColumn('sales_order_lines', 'rsv_01_expires_at')) {
                $table->timestamp('rsv_01_expires_at', 6)->nullable()->after('price_policy_version');
            }
            if (! Schema::hasColumn('sales_order_lines', 'rsv_04_funding_expires_at')) {
                $table->timestamp('rsv_04_funding_expires_at', 6)->nullable()->after('rsv_01_expires_at');
            }
        });

        Schema::table('stock_reservations', function (Blueprint $table): void {
            if (! Schema::hasColumn('stock_reservations', 'so_status')) {
                $table->string('so_status', 64)->nullable()->after('state');
            }
            if (! Schema::hasColumn('stock_reservations', 'variant_id')) {
                $table->uuid('variant_id')->nullable()->after('source_line_id');
            }
            if (! Schema::hasColumn('stock_reservations', 'unit_id')) {
                $table->uuid('unit_id')->nullable()->after('variant_id');
            }
            if (! Schema::hasColumn('stock_reservations', 'location_id')) {
                $table->uuid('location_id')->nullable()->after('unit_id');
            }
            if (! Schema::hasColumn('stock_reservations', 'intervals_json')) {
                $table->json('intervals_json')->nullable()->after('blocked_quantity');
            }
        });

        Schema::create('sales_invoices', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('chapter_id')->index();
            $table->uuid('so_id')->unique();
            $table->string('so_reference', 80);
            $table->string('si_reference', 80);
            $table->string('status', 32);
            $table->unsignedInteger('version')->default(1);
            $table->unsignedInteger('material_version')->default(1);
            $table->string('currency', 3)->default('PHP');
            $table->json('buyer_snapshot');
            $table->string('original_invoice_total_php', 32);
            $table->string('adjustments_total_php', 32)->default('0.00');
            $table->string('net_invoice_due_php', 32);
            $table->json('issued_by');
            $table->timestamp('issued_at', 6);
            $table->text('notes')->nullable();
            $table->timestamps(6);

            $table->unique(['chapter_id', 'si_reference']);
        });

        Schema::create('sales_invoice_lines', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('si_id')->constrained('sales_invoices')->cascadeOnDelete();
            $table->uuid('so_line_id')->index();
            $table->unsignedInteger('line_number');
            $table->uuid('variant_id');
            $table->uuid('unit_id');
            $table->unsignedTinyInteger('quantity_scale');
            $table->string('ordered_quantity', 32);
            $table->string('available_quantity', 32);
            $table->string('backordered_quantity', 32);
            $table->string('approved_unit_price_php', 32);
            $table->string('discount_percent', 16);
            $table->string('discount_amount_php', 32);
            $table->string('effective_unit_price_php', 32);
            $table->string('line_gross_php', 32);
            $table->string('line_net_php', 32);
            $table->timestamps(6);

            $table->unique(['si_id', 'so_line_id']);
        });

        Schema::create('sales_invoice_adjustments', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('chapter_id')->index();
            $table->foreignUuid('si_id')->constrained('sales_invoices')->cascadeOnDelete();
            $table->unsignedInteger('adjustment_number');
            $table->string('kind', 48);
            $table->text('reason');
            $table->string('adjustment_amount_php', 32);
            $table->json('lines');
            $table->json('recorded_by');
            $table->timestamp('recorded_at', 6);
            $table->timestamps(6);

            $table->unique(['si_id', 'adjustment_number']);
        });

        Schema::create('sales_invoice_histories', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('chapter_id')->index();
            $table->foreignUuid('si_id')->constrained('sales_invoices')->cascadeOnDelete();
            $table->unsignedInteger('sequence_no');
            $table->unsignedInteger('version');
            $table->unsignedInteger('material_version');
            $table->string('action', 48);
            $table->string('from_status', 32)->nullable();
            $table->string('to_status', 32);
            $table->json('actor');
            $table->text('reason')->nullable();
            $table->string('si_reference', 80);
            $table->timestamp('occurred_at', 6);

            $table->unique(['si_id', 'sequence_no']);
        });

        Schema::create('payments', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('chapter_id')->index();
            $table->uuid('so_id')->index();
            $table->string('so_reference', 80);
            $table->uuid('si_id')->nullable();
            $table->json('buyer_snapshot');
            $table->string('status', 32)->index();
            $table->unsignedInteger('version')->default(1);
            $table->unsignedInteger('material_version')->default(1);
            $table->string('currency', 3)->default('PHP');
            $table->string('channel', 16);
            $table->uuid('payment_account_id')->index();
            $table->json('payment_account_snapshot');
            $table->string('amount_php', 32);
            $table->string('channel_transaction_reference', 120)->nullable();
            // Populated atomically on verification so duplicate channel references block cross-chapter reuse without blocking rejected retries.
            $table->string('verified_reference_key', 200)->nullable()->unique();
            $table->timestamp('buyer_paid_at', 6);
            $table->timestamp('actual_received_at', 6)->nullable();
            $table->string('or_reference', 80)->nullable();
            $table->boolean('direct_finance_cash_collection')->default(false);
            $table->boolean('independent_reconciliation_required')->default(false);
            $table->boolean('grants_credit_authority')->default(false);
            $table->boolean('grants_funding_authority')->default(false);
            $table->boolean('grants_release_authority')->default(false);
            $table->string('allocated_total_php', 32)->default('0.00');
            $table->string('unallocated_credit_php', 32)->default('0.00');
            $table->json('submission_evidence_binding')->nullable();
            $table->json('verification_evidence_binding')->nullable();
            $table->json('submitted_by');
            $table->timestamp('submitted_at', 6);
            $table->json('verified_by')->nullable();
            $table->timestamp('verified_at', 6)->nullable();
            $table->json('rejected_by')->nullable();
            $table->timestamp('rejected_at', 6)->nullable();
            $table->text('rejection_reason')->nullable();
            $table->json('so_line_effects');
            $table->text('notes')->nullable();
            $table->timestamps(6);

            $table->unique(['chapter_id', 'or_reference']);
        });

        Schema::create('payment_histories', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('chapter_id')->index();
            $table->foreignUuid('payment_id')->constrained('payments')->cascadeOnDelete();
            $table->unsignedInteger('sequence_no');
            $table->unsignedInteger('version');
            $table->unsignedInteger('material_version');
            $table->string('action', 48);
            $table->string('from_status', 32)->nullable();
            $table->string('to_status', 32);
            $table->json('actor');
            $table->text('reason')->nullable();
            $table->string('or_reference', 80)->nullable();
            $table->timestamp('occurred_at', 6);

            $table->unique(['payment_id', 'sequence_no']);
        });

        Schema::create('payment_credit_allocations', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('chapter_id')->index();
            $table->foreignUuid('payment_id')->constrained('payments')->cascadeOnDelete();
            $table->string('or_reference', 80);
            $table->uuid('so_id')->index();
            $table->uuid('so_line_id')->index();
            $table->string('purpose', 32);
            $table->string('amount_php', 32);
            $table->string('consumed_release_coverage_php', 32)->default('0.00');
            $table->string('unconsumed_release_coverage_php', 32);
            $table->json('allocated_by');
            $table->timestamp('allocated_at', 6);
            $table->text('notes')->nullable();
            $table->timestamps(6);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('payment_credit_allocations');
        Schema::dropIfExists('payment_histories');
        Schema::dropIfExists('payments');
        Schema::dropIfExists('sales_invoice_histories');
        Schema::dropIfExists('sales_invoice_adjustments');
        Schema::dropIfExists('sales_invoice_lines');
        Schema::dropIfExists('sales_invoices');
    }
};
