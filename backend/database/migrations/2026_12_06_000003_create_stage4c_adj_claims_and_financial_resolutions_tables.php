<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('adjs')) {
            Schema::table('adjs', function (Blueprint $table): void {
                if (! Schema::hasColumn('adjs', 'source_track')) {
                    $table->string('source_track', 32)->nullable()->after('booth_closing_count_id');
                }
                if (! Schema::hasColumn('adjs', 'source_record_id')) {
                    $table->uuid('source_record_id')->nullable()->after('source_track');
                }
                if (! Schema::hasColumn('adjs', 'claim_evidence_json')) {
                    $table->json('claim_evidence_json')->nullable()->after('source_json');
                }
                if (! Schema::hasColumn('adjs', 'claim_evidence_version_id')) {
                    $table->uuid('claim_evidence_version_id')->nullable()->after('claim_evidence_json');
                }
                if (! Schema::hasColumn('adjs', 'inspection_json')) {
                    $table->json('inspection_json')->nullable()->after('recount_evidence_version_id');
                }
                if (! Schema::hasColumn('adjs', 'inspection_evidence_version_id')) {
                    $table->uuid('inspection_evidence_version_id')->nullable()->after('inspection_json');
                }
                if (! Schema::hasColumn('adjs', 'buyer_balance_due_php')) {
                    $table->decimal('buyer_balance_due_php', 14, 2)->nullable()->after('followups_json');
                }
                if (! Schema::hasColumn('adjs', 'refundable_php')) {
                    $table->decimal('refundable_php', 14, 2)->nullable()->after('buyer_balance_due_php');
                }
                if (! Schema::hasColumn('adjs', 'financial_resolution_id')) {
                    $table->uuid('financial_resolution_id')->nullable()->after('refundable_php');
                }
                if (! Schema::hasColumn('adjs', 'replacement_entitlement_json')) {
                    $table->json('replacement_entitlement_json')->nullable()->after('financial_resolution_id');
                }
                if (! Schema::hasColumn('adjs', 'quarantine_dispositions_json')) {
                    $table->json('quarantine_dispositions_json')->nullable()->after('replacement_entitlement_json');
                }

                $table->index(['chapter_id', 'source_track', 'source_record_id'], 'adjs_chapter_source_idx');
                $table->index(['chapter_id', 'financial_resolution_id'], 'adjs_chapter_fin_res_idx');
            });
        }

        if (! Schema::hasTable('adj_replacement_handovers')) {
            Schema::create('adj_replacement_handovers', function (Blueprint $table): void {
                $table->uuid('id')->primary();
                $table->uuid('chapter_id');
                $table->foreignUuid('adj_id')->constrained('adjs')->cascadeOnDelete();
                $table->string('status', 32)->default('prepared');
                $table->json('material_json');
                $table->json('snapshot_json');
                $table->string('mode', 32)->nullable();
                $table->json('acknowledgment_json')->nullable();
                $table->uuid('evidence_version_id')->nullable()->unique('adj_rep_handovers_evidence_version_unique');
                $table->uuid('inventory_posting_id')->nullable()->unique('adj_rep_handovers_posting_unique');
                $table->json('movement_ids_json');
                $table->dateTime('posted_at', 6)->nullable();
                $table->uuid('posted_by')->nullable();
                $table->timestamps(6);

                $table->index(['chapter_id', 'adj_id', 'status'], 'adj_rep_handovers_chapter_adj_status_idx');
            });
        }

        if (! Schema::hasTable('adj_quarantine_dispositions')) {
            Schema::create('adj_quarantine_dispositions', function (Blueprint $table): void {
                $table->uuid('id')->primary();
                $table->uuid('chapter_id');
                $table->foreignUuid('adj_id')->constrained('adjs')->cascadeOnDelete();
                $table->uuid('stock_lot_id');
                $table->string('quantity', 40);
                $table->string('disposition', 32);
                $table->string('reason', 500);
                $table->json('evidence_json');
                $table->uuid('evidence_version_id')->unique('adj_quar_disp_evidence_version_unique');
                $table->uuid('authorized_by');
                $table->dateTime('authorized_at', 6);
                $table->uuid('inventory_posting_id')->unique('adj_quar_disp_posting_unique');
                $table->uuid('movement_id');
                $table->dateTime('created_at', 6);

                $table->index(['chapter_id', 'adj_id', 'authorized_at'], 'adj_quar_disp_chapter_adj_idx');
                $table->index(['chapter_id', 'stock_lot_id'], 'adj_quar_disp_chapter_lot_idx');
            });
        }

        if (! Schema::hasTable('financial_resolutions')) {
            Schema::create('financial_resolutions', function (Blueprint $table): void {
                $table->uuid('id')->primary();
                $table->uuid('chapter_id');
                $table->unsignedInteger('version')->default(1);
                $table->unsignedInteger('material_version')->default(1);
                $table->string('source_kind', 32);
                $table->uuid('adj_id')->nullable()->index('fin_res_adj_idx');
                $table->uuid('obligation_id')->nullable()->index('fin_res_obligation_idx');
                $table->uuid('so_id')->nullable()->index('fin_res_so_idx');
                $table->uuid('booth_id')->nullable()->index('fin_res_booth_idx');
                $table->string('resolution_mode', 48);
                $table->decimal('amount_php', 14, 2);
                $table->string('reason', 500);
                $table->string('status', 40)->default('pending_finance_approval');
                $table->uuid('prepared_by');
                $table->uuid('approved_by')->nullable();
                $table->dateTime('approved_at', 6)->nullable();
                $table->string('rejection_reason', 500)->nullable();
                $table->uuid('executed_by')->nullable();
                $table->dateTime('executed_at', 6)->nullable();
                $table->string('refund_reference', 120)->nullable();
                $table->string('disbursement_source', 48)->nullable();
                $table->json('refund_json')->nullable();
                $table->json('credit_json')->nullable();
                $table->json('payment_json')->nullable();
                $table->json('refund_coverage_adjustment_json')->nullable();
                $table->uuid('evidence_version_id')->nullable()->unique('fin_res_evidence_version_unique');
                $table->timestamps(6);

                $table->unique(['chapter_id', 'refund_reference'], 'fin_res_chapter_refund_ref_unique');
                $table->index(['chapter_id', 'status', 'created_at'], 'fin_res_chapter_status_idx');
                $table->index(['chapter_id', 'booth_id', 'status'], 'fin_res_chapter_booth_status_idx');
            });
        }

        if (! Schema::hasTable('financial_resolution_histories')) {
            Schema::create('financial_resolution_histories', function (Blueprint $table): void {
                $table->uuid('id')->primary();
                $table->uuid('chapter_id');
                $table->foreignUuid('financial_resolution_id')->constrained('financial_resolutions')->cascadeOnDelete();
                $table->unsignedInteger('version');
                $table->uuid('actor_id');
                $table->dateTime('recorded_at', 6);
                $table->string('action', 64);
                $table->string('status', 40);
                $table->string('reason', 500)->nullable();
                $table->json('snapshot_json');

                $table->unique(['financial_resolution_id', 'version'], 'fin_res_hist_version_unique');
                $table->index(['chapter_id', 'financial_resolution_id', 'recorded_at'], 'fin_res_hist_chapter_res_idx');
            });
        }

        if (! Schema::hasTable('payment_refund_adjustments')) {
            Schema::create('payment_refund_adjustments', function (Blueprint $table): void {
                $table->uuid('id')->primary();
                $table->uuid('chapter_id');
                $table->foreignUuid('financial_resolution_id')->constrained('financial_resolutions')->cascadeOnDelete();
                $table->uuid('payment_id');
                $table->uuid('allocation_id')->nullable();
                $table->uuid('booth_sale_id')->nullable();
                $table->decimal('adjusted_amount_php', 14, 2);
                $table->decimal('remaining_unconsumed_credit_php', 14, 2);
                $table->uuid('recorded_by');
                $table->dateTime('recorded_at', 6);

                $table->index(['chapter_id', 'payment_id', 'recorded_at'], 'pay_ref_adj_chapter_payment_idx');
                $table->index(['chapter_id', 'financial_resolution_id'], 'pay_ref_adj_chapter_res_idx');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('payment_refund_adjustments');
        Schema::dropIfExists('financial_resolution_histories');
        Schema::dropIfExists('financial_resolutions');
        Schema::dropIfExists('adj_quarantine_dispositions');
        Schema::dropIfExists('adj_replacement_handovers');

        if (Schema::hasTable('adjs')) {
            Schema::table('adjs', function (Blueprint $table): void {
                $table->dropIndex('adjs_chapter_source_idx');
                $table->dropIndex('adjs_chapter_fin_res_idx');
                $table->dropColumn([
                    'source_track',
                    'source_record_id',
                    'claim_evidence_json',
                    'claim_evidence_version_id',
                    'inspection_json',
                    'inspection_evidence_version_id',
                    'buyer_balance_due_php',
                    'refundable_php',
                    'financial_resolution_id',
                    'replacement_entitlement_json',
                    'quarantine_dispositions_json',
                ]);
            });
        }
    }
};
