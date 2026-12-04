<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('customer_releases', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('chapter_id');
            $table->foreignUuid('so_id')->constrained('sales_orders')->cascadeOnDelete();
            $table->string('so_reference', 80);
            $table->string('dr_reference', 80);
            $table->unsignedInteger('version')->default(1);
            $table->unsignedInteger('material_version')->default(1);
            $table->string('status', 32);
            $table->string('handover_fence', 32)->default('none');
            $table->json('buyer_snapshot');
            $table->uuid('dr_reference_policy_id');
            $table->unsignedInteger('dr_reference_policy_version');
            $table->json('issuing_officer_json');
            $table->string('recipient_name', 120);
            $table->string('recipient_relationship', 64);
            $table->string('recipient_id_presented', 120)->nullable();
            $table->boolean('recipient_accepts_partial')->default(false);
            $table->unsignedInteger('so_material_version');
            $table->json('material_json');
            $table->json('snapshot_json');
            $table->dateTime('handed_over_at', 6)->nullable();
            $table->dateTime('acknowledged_at', 6)->nullable();
            $table->uuid('acknowledgment_id')->nullable();
            $table->json('acknowledgment_json')->nullable();
            $table->json('line_coverages_json');
            $table->decimal('total_merchandise_value_php', 14, 2);
            $table->decimal('total_consumed_coverage_php', 14, 2)->default(0);
            $table->json('posting_json')->nullable();
            $table->dateTime('posted_at', 6)->nullable();
            $table->json('reconciliation_json')->nullable();
            $table->json('canceled_by_json')->nullable();
            $table->dateTime('canceled_at', 6)->nullable();
            $table->string('cancellation_reason', 500)->nullable();
            $table->string('notes', 500)->nullable();
            $table->uuid('created_by');
            $table->json('created_by_json');
            $table->json('setup_blockers_json');
            $table->timestamps(6);

            $table->unique(['chapter_id', 'dr_reference'], 'customer_releases_chapter_dr_unique');
            $table->index(['chapter_id', 'so_id', 'status'], 'customer_releases_chapter_so_status_idx');
            $table->index(['chapter_id', 'status', 'posted_at'], 'customer_releases_chapter_status_posted_idx');
        });

        Schema::create('customer_release_histories', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('chapter_id')->index();
            $table->foreignUuid('release_id')->constrained('customer_releases')->cascadeOnDelete();
            $table->unsignedInteger('sequence_no');
            $table->unsignedInteger('version');
            $table->unsignedInteger('material_version');
            $table->string('action', 48);
            $table->string('from_status', 32)->nullable();
            $table->string('to_status', 32);
            $table->json('actor_json');
            $table->string('reason', 500)->nullable();
            $table->string('dr_reference', 80);
            $table->dateTime('occurred_at', 6);

            $table->unique(['release_id', 'sequence_no'], 'customer_release_histories_seq_unique');
        });

        Schema::create('customer_release_movements', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('chapter_id');
            $table->foreignUuid('release_id')->constrained('customer_releases')->cascadeOnDelete();
            $table->string('dr_reference', 80);
            $table->unsignedInteger('release_material_version');
            $table->uuid('so_id');
            $table->uuid('so_line_id');
            $table->uuid('reservation_id');
            $table->uuid('variant_id');
            $table->uuid('unit_id');
            $table->uuid('location_id');
            $table->json('intervals_json');
            $table->decimal('quantity', 18, 6);
            $table->dateTime('handed_over_at', 6);
            $table->dateTime('posted_at', 6);
            $table->json('posted_by_json');

            $table->index(['chapter_id', 'release_id'], 'customer_release_movements_chapter_release_idx');
            $table->index(['so_id', 'so_line_id'], 'customer_release_movements_so_line_idx');
        });

        Schema::create('customer_release_reconciliations', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('chapter_id');
            $table->foreignUuid('release_id')->constrained('customer_releases')->cascadeOnDelete();
            $table->json('observed_by_json');
            $table->dateTime('observed_at', 6);
            $table->string('finding', 32);
            $table->string('reason', 500);
            $table->json('evidence_json')->nullable();
            $table->uuid('accepted_post_operation_id')->nullable();
            $table->boolean('retry_permitted');
            $table->string('inventory_delta', 16)->default('none');

            $table->index(['chapter_id', 'release_id', 'observed_at'], 'customer_release_reconciliations_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('customer_release_reconciliations');
        Schema::dropIfExists('customer_release_movements');
        Schema::dropIfExists('customer_release_histories');
        Schema::dropIfExists('customer_releases');
    }
};
