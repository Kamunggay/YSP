<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('sales_invoices', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('chapter_id');
            $table->foreignUuid('so_id')->constrained('sales_orders')->cascadeOnDelete();
            $table->string('so_reference', 80);
            $table->string('si_reference', 80);
            $table->string('status', 32)->default('issued');
            $table->unsignedInteger('version')->default(1);
            $table->unsignedInteger('material_version')->default(1);
            $table->string('currency', 8)->default('PHP');
            $table->json('buyer_snapshot');
            $table->decimal('original_invoice_total_php', 14, 2);
            $table->decimal('adjustments_total_php', 14, 2)->default(0);
            $table->decimal('net_invoice_due_php', 14, 2);
            $table->boolean('is_proof_of_payment')->default(false);
            $table->boolean('authorizes_release')->default(false);
            $table->uuid('issued_by');
            $table->json('issued_by_json');
            $table->dateTime('issued_at', 6);
            $table->string('notes', 500)->nullable();
            $table->timestamps(6);

            $table->unique(['chapter_id', 'so_id'], 'sales_invoices_chapter_so_unique');
            $table->unique(['chapter_id', 'si_reference'], 'sales_invoices_chapter_reference_unique');
            $table->index(['chapter_id', 'status', 'created_at'], 'sales_invoices_chapter_status_idx');
        });

        Schema::create('sales_invoice_lines', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('chapter_id');
            $table->foreignUuid('si_id')->constrained('sales_invoices')->cascadeOnDelete();
            $table->foreignUuid('so_line_id')->constrained('sales_order_lines')->cascadeOnDelete();
            $table->unsignedInteger('line_number');
            $table->uuid('variant_id');
            $table->uuid('unit_id');
            $table->unsignedTinyInteger('quantity_scale')->default(0);
            $table->decimal('ordered_quantity', 18, 6);
            $table->decimal('available_quantity', 18, 6);
            $table->decimal('backordered_quantity', 18, 6);
            $table->decimal('approved_unit_price_php', 14, 2);
            $table->decimal('discount_percent', 5, 2)->default(0);
            $table->decimal('discount_amount_php', 14, 2)->default(0);
            $table->decimal('effective_unit_price_php', 14, 2);
            $table->decimal('line_gross_php', 14, 2);
            $table->decimal('line_net_php', 14, 2);
            $table->timestamps(6);

            $table->index(['si_id', 'line_number'], 'si_lines_si_line_idx');
            $table->unique(['si_id', 'so_line_id'], 'si_lines_si_so_line_unique');
        });

        Schema::create('sales_invoice_adjustments', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('chapter_id');
            $table->foreignUuid('si_id')->constrained('sales_invoices')->cascadeOnDelete();
            $table->unsignedInteger('adjustment_number');
            $table->string('kind', 48);
            $table->string('reason', 500);
            $table->decimal('adjustment_amount_php', 14, 2);
            $table->uuid('recorded_by');
            $table->json('recorded_by_json');
            $table->dateTime('recorded_at', 6);
            $table->timestamps(6);

            $table->unique(['si_id', 'adjustment_number'], 'si_adjustments_si_number_unique');
        });

        Schema::create('sales_invoice_adjustment_lines', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('adjustment_id')->constrained('sales_invoice_adjustments')->cascadeOnDelete();
            $table->foreignUuid('si_line_id')->constrained('sales_invoice_lines')->cascadeOnDelete();
            $table->uuid('so_line_id');
            $table->decimal('quantity_reduced', 18, 6);
            $table->decimal('adjustment_amount_php', 14, 2);
            $table->timestamps(6);

            $table->index(['adjustment_id', 'si_line_id'], 'si_adj_lines_adj_si_line_idx');
        });

        Schema::create('sales_invoice_histories', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('chapter_id');
            $table->foreignUuid('si_id')->constrained('sales_invoices')->cascadeOnDelete();
            $table->unsignedInteger('sequence_no');
            $table->unsignedInteger('version');
            $table->unsignedInteger('material_version');
            $table->string('action', 48);
            $table->string('from_status', 32)->nullable();
            $table->string('to_status', 32);
            $table->json('actor_json');
            $table->string('reason', 500)->nullable();
            $table->string('si_reference', 80);
            $table->dateTime('occurred_at', 6);

            $table->unique(['si_id', 'sequence_no'], 'si_history_si_sequence_unique');
        });

        Schema::create('payments', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('chapter_id');
            $table->foreignUuid('so_id')->constrained('sales_orders')->cascadeOnDelete();
            $table->string('so_reference', 80);
            $table->uuid('si_id')->nullable();
            $table->json('buyer_snapshot');
            $table->string('status', 32)->default('pending_verification');
            $table->unsignedInteger('version')->default(1);
            $table->unsignedInteger('material_version')->default(1);
            $table->string('currency', 8)->default('PHP');
            $table->string('channel', 16);
            $table->uuid('payment_account_id');
            $table->json('payment_account_snapshot');
            $table->decimal('amount_php', 14, 2);
            $table->string('channel_transaction_reference', 120)->nullable();
            $table->dateTime('buyer_paid_at', 6);
            $table->dateTime('actual_received_at', 6)->nullable();
            $table->string('or_reference', 80)->nullable();
            $table->boolean('direct_finance_cash_collection')->default(false);
            $table->boolean('independent_reconciliation_required')->default(false);
            $table->boolean('grants_credit_authority')->default(false);
            $table->boolean('grants_funding_authority')->default(false);
            $table->boolean('grants_release_authority')->default(false);
            $table->decimal('allocated_total_php', 14, 2)->default(0);
            $table->decimal('unallocated_credit_php', 14, 2)->default(0);
            $table->json('submission_evidence_binding')->nullable();
            $table->json('verification_evidence_binding')->nullable();
            $table->uuid('submitted_by');
            $table->json('submitted_by_json');
            $table->dateTime('submitted_at', 6);
            $table->uuid('verified_by')->nullable();
            $table->json('verified_by_json')->nullable();
            $table->dateTime('verified_at', 6)->nullable();
            $table->uuid('rejected_by')->nullable();
            $table->json('rejected_by_json')->nullable();
            $table->dateTime('rejected_at', 6)->nullable();
            $table->string('rejection_reason', 500)->nullable();
            $table->json('so_line_effects')->nullable();
            $table->string('notes', 500)->nullable();
            $table->timestamps(6);

            $table->unique(['chapter_id', 'or_reference'], 'payments_chapter_or_unique');
            $table->index(['chapter_id', 'so_id', 'status'], 'payments_chapter_so_status_idx');
            $table->index(['chapter_id', 'status', 'actual_received_at'], 'payments_chapter_status_received_idx');
        });

        Schema::create('verified_payment_references', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('payment_account_id');
            $table->string('channel_transaction_reference', 120);
            $table->uuid('payment_id')->unique('vpr_payment_unique');
            $table->uuid('chapter_id');
            $table->dateTime('verified_at', 6);

            $table->unique(['payment_account_id', 'channel_transaction_reference'], 'vpr_account_channel_ref_unique');
        });

        Schema::create('payment_credit_allocations', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('chapter_id');
            $table->foreignUuid('payment_id')->constrained('payments')->cascadeOnDelete();
            $table->string('or_reference', 80);
            $table->foreignUuid('so_id')->constrained('sales_orders')->cascadeOnDelete();
            $table->foreignUuid('so_line_id')->constrained('sales_order_lines')->cascadeOnDelete();
            $table->string('purpose', 32);
            $table->decimal('amount_php', 14, 2);
            $table->decimal('consumed_release_coverage_php', 14, 2)->default(0);
            $table->decimal('unconsumed_release_coverage_php', 14, 2);
            $table->uuid('allocated_by');
            $table->json('allocated_by_json');
            $table->dateTime('allocated_at', 6);
            $table->string('notes', 300)->nullable();
            $table->timestamps(6);

            $table->index(['chapter_id', 'so_id', 'so_line_id'], 'pca_chapter_so_line_idx');
            $table->index(['payment_id', 'id'], 'pca_payment_idx');
        });

        Schema::create('payment_histories', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('chapter_id');
            $table->foreignUuid('payment_id')->constrained('payments')->cascadeOnDelete();
            $table->unsignedInteger('sequence_no');
            $table->unsignedInteger('version');
            $table->unsignedInteger('material_version');
            $table->string('action', 48);
            $table->string('from_status', 32)->nullable();
            $table->string('to_status', 32);
            $table->json('actor_json');
            $table->string('reason', 500)->nullable();
            $table->string('or_reference', 80)->nullable();
            $table->dateTime('occurred_at', 6);

            $table->unique(['payment_id', 'sequence_no'], 'payment_history_payment_seq_unique');
        });

        Schema::create('backorder_cost_approvals', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('chapter_id');
            $table->foreignUuid('so_id')->constrained('sales_orders')->cascadeOnDelete();
            $table->foreignUuid('so_line_id')->constrained('sales_order_lines')->cascadeOnDelete();
            $table->string('from_demand_state', 48);
            $table->string('to_demand_state', 48);
            $table->decimal('agreed_selling_amount_php', 14, 2);
            $table->decimal('estimated_procurement_cost_php', 14, 2);
            $table->boolean('cost_exceeds_agreed_selling_amount')->default(false);
            $table->boolean('deposit_request_permitted')->default(false);
            $table->boolean('repf_funding_gate_eligible')->default(false);
            $table->string('resolution_action', 64)->nullable();
            $table->decimal('revised_unit_price_php', 14, 2)->nullable();
            $table->uuid('revised_price_policy_id')->nullable();
            $table->unsignedInteger('revised_price_policy_version')->nullable();
            $table->decimal('revised_line_net_php', 14, 2)->nullable();
            $table->boolean('requires_fresh_buyer_acceptance')->default(false);
            $table->dateTime('rsv_04_funding_expires_at', 6)->nullable();
            $table->string('cost_basis_notes', 500);
            $table->string('supplier_quote_reference', 120)->nullable();
            $table->string('resolution_reason', 500)->nullable();
            $table->uuid('approved_by');
            $table->json('approved_by_json');
            $table->dateTime('approved_at', 6);
            $table->uuid('resolved_by')->nullable();
            $table->json('resolved_by_json')->nullable();
            $table->dateTime('resolved_at', 6)->nullable();
            $table->unsignedInteger('version');
            $table->unsignedInteger('material_version');
            $table->timestamps(6);

            $table->index(['chapter_id', 'so_id', 'so_line_id'], 'bca_chapter_so_line_idx');
        });

        Schema::table('sales_order_lines', function (Blueprint $table): void {
            $table->boolean('expiry_alert_active')->default(false)->after('funding_designation_ids');
            $table->boolean('pickup_overdue_alert_active')->default(false)->after('expiry_alert_active');
        });
    }

    public function down(): void
    {
        Schema::table('sales_order_lines', function (Blueprint $table): void {
            $table->dropColumn(['expiry_alert_active', 'pickup_overdue_alert_active']);
        });

        Schema::dropIfExists('backorder_cost_approvals');
        Schema::dropIfExists('payment_histories');
        Schema::dropIfExists('payment_credit_allocations');
        Schema::dropIfExists('verified_payment_references');
        Schema::dropIfExists('payments');
        Schema::dropIfExists('sales_invoice_histories');
        Schema::dropIfExists('sales_invoice_adjustment_lines');
        Schema::dropIfExists('sales_invoice_adjustments');
        Schema::dropIfExists('sales_invoice_lines');
        Schema::dropIfExists('sales_invoices');
    }
};
