<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('booth_counts')) {
            Schema::create('booth_counts', function (Blueprint $table): void {
                $table->uuid('id')->primary();
                $table->uuid('chapter_id');
                $table->foreignUuid('booth_id')->constrained('booths')->cascadeOnDelete();
                $table->dateTime('counted_at', 6);
                $table->uuid('recorded_by');
                $table->unsignedInteger('version')->default(1);
                $table->unsignedInteger('material_version')->default(1);
                $table->json('lines_json');
                $table->json('evidence_json');
                $table->json('snapshot_json');
                $table->uuid('evidence_confirmation_id');
                $table->uuid('evidence_version_id')->unique('booth_counts_evidence_version_unique');
                $table->timestamps(6);

                $table->index(['chapter_id', 'booth_id', 'counted_at'], 'booth_counts_chapter_booth_idx');
            });
        }

        if (! Schema::hasTable('booth_count_lines')) {
            Schema::create('booth_count_lines', function (Blueprint $table): void {
                $table->uuid('id')->primary();
                $table->uuid('chapter_id');
                $table->foreignUuid('booth_count_id')->constrained('booth_counts')->cascadeOnDelete();
                $table->uuid('variant_id');
                $table->string('expected_quantity', 40);
                $table->string('usable_quantity', 40);
                $table->string('damaged_quantity', 40);
                $table->string('unexplained_quantity', 40);
                $table->string('condition', 500);
                $table->uuid('damage_adj_id')->nullable();
                $table->uuid('variance_adj_id')->nullable();

                $table->index(['booth_count_id', 'variant_id'], 'booth_count_lines_count_variant_idx');
            });
        }

        if (! Schema::hasTable('booth_returns')) {
            Schema::create('booth_returns', function (Blueprint $table): void {
                $table->uuid('id')->primary();
                $table->uuid('chapter_id');
                $table->foreignUuid('booth_id')->constrained('booths')->cascadeOnDelete();
                $table->foreignUuid('count_id')->constrained('booth_counts');
                $table->string('reference', 120);
                $table->string('status', 32)->default('prepared');
                $table->unsignedInteger('version')->default(1);
                $table->unsignedInteger('material_version')->default(1);
                $table->uuid('stockroom_receiver_id');
                $table->uuid('prepared_by');
                $table->json('lines_json');
                $table->json('material_json');
                $table->json('snapshot_json');
                $table->json('acknowledgment_json')->nullable();
                $table->uuid('inventory_posting_id')->nullable()->unique('booth_returns_posting_unique');
                $table->dateTime('posted_at', 6)->nullable();
                $table->uuid('posted_by')->nullable();
                $table->string('cancel_reason', 500)->nullable();
                $table->timestamps(6);

                $table->unique(['chapter_id', 'reference'], 'booth_returns_chapter_reference_unique');
                $table->index(['chapter_id', 'booth_id', 'status'], 'booth_returns_chapter_booth_status_idx');
            });
        }

        if (! Schema::hasTable('booth_return_lines')) {
            Schema::create('booth_return_lines', function (Blueprint $table): void {
                $table->uuid('id')->primary();
                $table->uuid('chapter_id');
                $table->foreignUuid('booth_return_id')->constrained('booth_returns')->cascadeOnDelete();
                $table->uuid('variant_id');
                $table->uuid('lot_id');
                $table->string('quantity', 40);
                $table->json('ranges_json');

                $table->index(['chapter_id', 'lot_id'], 'booth_return_lines_chapter_lot_idx');
                $table->index(['booth_return_id', 'variant_id'], 'booth_return_lines_return_variant_idx');
            });
        }

        if (! Schema::hasTable('booth_remittances')) {
            Schema::create('booth_remittances', function (Blueprint $table): void {
                $table->uuid('id')->primary();
                $table->uuid('chapter_id');
                $table->foreignUuid('booth_id')->constrained('booths')->cascadeOnDelete();
                $table->unsignedInteger('version')->default(1);
                $table->unsignedInteger('material_version')->default(1);
                $table->string('status', 32)->default('verified');
                $table->string('channel', 16);
                $table->decimal('amount_php', 14, 2);
                $table->string('transfer_reference', 500);
                $table->char('transfer_reference_sha256', 64);
                $table->dateTime('verified_at', 6);
                $table->uuid('verified_by');
                $table->json('evidence_json');
                $table->json('snapshot_json');
                $table->uuid('evidence_confirmation_id');
                $table->uuid('evidence_version_id')->unique('booth_remittances_evidence_version_unique');
                $table->timestamps(6);

                $table->unique(
                    ['chapter_id', 'booth_id', 'channel', 'transfer_reference_sha256'],
                    'booth_remittances_unique_transfer'
                );
                $table->index(['chapter_id', 'booth_id', 'verified_at'], 'booth_remittances_chapter_booth_idx');
            });
        }

        if (! Schema::hasTable('booth_closeout_reviews')) {
            Schema::create('booth_closeout_reviews', function (Blueprint $table): void {
                $table->uuid('id')->primary();
                $table->uuid('chapter_id');
                $table->foreignUuid('booth_id')->constrained('booths')->cascadeOnDelete();
                $table->unsignedInteger('version')->default(1);
                $table->unsignedInteger('material_version')->nullable();
                $table->uuid('reviewed_by');
                $table->dateTime('reviewed_at', 6);
                $table->unsignedInteger('reviewed_booth_version');
                $table->decimal('actual_counted_cash_php', 14, 2);
                $table->json('reconciliation_json');
                $table->timestamps(6);

                $table->index(['chapter_id', 'booth_id', 'reviewed_at'], 'booth_reviews_chapter_booth_idx');
            });
        }

        if (! Schema::hasTable('adjs')) {
            Schema::create('adjs', function (Blueprint $table): void {
                $table->uuid('id')->primary();
                $table->uuid('chapter_id')->index();
                $table->uuid('booth_id')->nullable()->index();
                $table->uuid('booth_closing_count_id')->nullable();
                $table->string('adj_kind', 64);
                $table->string('reference_number', 120)->nullable();
                $table->string('status', 40)->default('draft');
                $table->unsignedInteger('version')->default(1);
                $table->unsignedInteger('material_version')->default(1);
                $table->uuid('prepared_by');
                $table->json('affected_custodian_user_ids_json');
                $table->json('source_json');
                $table->json('lines_json');
                $table->string('reason', 500);
                $table->string('latest_reason', 500)->nullable();
                $table->json('recount_json')->nullable();
                $table->uuid('recount_evidence_version_id')->nullable();
                $table->json('movement_ids_json');
                $table->json('followups_json');
                $table->uuid('inventory_posting_id')->nullable()->unique('adjs_posting_unique');
                $table->dateTime('posted_at', 6)->nullable();
                $table->uuid('posted_by')->nullable();
                $table->timestamps(6);

                $table->unique(['chapter_id', 'reference_number'], 'adjs_chapter_reference_unique');
                $table->unique(['booth_closing_count_id', 'adj_kind'], 'adjs_count_kind_unique');
                $table->index(['chapter_id', 'booth_id', 'adj_kind', 'status'], 'adjs_chapter_booth_kind_status_idx');
            });
        }

        if (! Schema::hasTable('adj_histories')) {
            Schema::create('adj_histories', function (Blueprint $table): void {
                $table->uuid('id')->primary();
                $table->uuid('chapter_id');
                $table->foreignUuid('adj_id')->constrained('adjs')->cascadeOnDelete();
                $table->string('operation_name', 64);
                $table->uuid('actor_user_id');
                $table->dateTime('occurred_at', 6);
                $table->string('reason', 500)->nullable();
                $table->unsignedInteger('version');
                $table->unsignedInteger('material_version');
                $table->string('status', 40);
                $table->json('snapshot_json');

                $table->unique(['adj_id', 'version'], 'adj_histories_version_unique');
                $table->index(['chapter_id', 'adj_id', 'occurred_at'], 'adj_histories_chapter_adj_idx');
            });
        }

        if (! Schema::hasTable('adj_approvals')) {
            Schema::create('adj_approvals', function (Blueprint $table): void {
                $table->uuid('id')->primary();
                $table->uuid('chapter_id');
                $table->foreignUuid('adj_id')->constrained('adjs')->cascadeOnDelete();
                $table->unsignedInteger('material_version');
                $table->string('slot', 40);
                $table->uuid('actor_user_id');
                $table->string('duty', 40);
                $table->string('reason', 500);
                $table->dateTime('approved_at', 6);
                $table->uuid('alternate_authorization_id')->nullable();

                $table->unique(['adj_id', 'material_version', 'slot'], 'adj_approvals_slot_unique');
                $table->index(['chapter_id', 'adj_id', 'approved_at'], 'adj_approvals_chapter_adj_idx');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('adj_approvals');
        Schema::dropIfExists('adj_histories');
        Schema::dropIfExists('adjs');
        Schema::dropIfExists('booth_closeout_reviews');
        Schema::dropIfExists('booth_remittances');
        Schema::dropIfExists('booth_return_lines');
        Schema::dropIfExists('booth_returns');
        Schema::dropIfExists('booth_count_lines');
        Schema::dropIfExists('booth_counts');
    }
};
