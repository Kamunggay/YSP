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
            $table->uuid('chapter_id')->index();
            $table->uuid('so_id')->index();
            $table->string('so_reference', 80);
            $table->string('dr_reference', 80);
            $table->unsignedInteger('version')->default(1);
            $table->unsignedInteger('material_version')->default(1);
            $table->string('status', 32)->index();
            $table->string('handover_fence', 32)->default('none');
            $table->json('buyer_snapshot');
            $table->uuid('dr_reference_policy_id');
            $table->unsignedInteger('dr_reference_policy_version');
            $table->json('issuing_officer');
            $table->string('recipient_name', 120);
            $table->string('recipient_relationship', 64);
            $table->string('recipient_id_presented', 120)->nullable();
            $table->boolean('recipient_accepts_partial')->default(false);
            $table->unsignedInteger('so_material_version');
            $table->json('material');
            $table->json('snapshot');
            $table->timestamp('handed_over_at', 6)->nullable();
            $table->timestamp('acknowledged_at', 6)->nullable();
            $table->json('acknowledgment')->nullable();
            $table->json('line_coverages');
            $table->string('total_merchandise_value_php', 32);
            $table->string('total_consumed_coverage_php', 32)->default('0.00');
            $table->json('posting')->nullable();
            $table->json('reconciliation')->nullable();
            $table->json('canceled_by')->nullable();
            $table->timestamp('canceled_at', 6)->nullable();
            $table->text('cancellation_reason')->nullable();
            $table->text('notes')->nullable();
            $table->json('created_by');
            $table->json('setup_blockers');
            $table->timestamps(6);

            $table->unique(['chapter_id', 'dr_reference']);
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
            $table->json('actor');
            $table->text('reason')->nullable();
            $table->string('dr_reference', 80);
            $table->timestamp('occurred_at', 6);

            $table->unique(['release_id', 'sequence_no']);
        });

        Schema::create('customer_release_movements', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('chapter_id')->index();
            $table->foreignUuid('release_id')->constrained('customer_releases')->cascadeOnDelete();
            $table->uuid('so_line_id')->index();
            $table->uuid('reservation_id')->index();
            $table->uuid('lot_id')->index();
            $table->uuid('basis_segment_id');
            $table->string('offset_quantity', 32);
            $table->string('quantity', 32);
            $table->string('dr_reference', 80);
            $table->unsignedInteger('release_material_version');
            $table->timestamp('handed_over_at', 6)->nullable();
            $table->timestamp('posted_at', 6);
            $table->json('posted_by');
        });

        Schema::create('customer_release_reconciliations', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('chapter_id')->index();
            $table->foreignUuid('release_id')->constrained('customer_releases')->cascadeOnDelete();
            $table->json('observed_by');
            $table->timestamp('observed_at', 6);
            $table->string('finding', 32);
            $table->text('reason');
            $table->json('evidence')->nullable();
            $table->uuid('accepted_post_operation_id')->nullable();
            $table->boolean('retry_permitted');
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
