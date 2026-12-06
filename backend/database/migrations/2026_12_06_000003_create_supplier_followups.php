<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('supplier_followups', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('chapter_id');
            $table->unsignedInteger('version')->default(1);
            $table->unsignedInteger('material_version')->default(1);
            $table->string('kind', 40);
            foreach (['adj_id', 'quarantine_lot_id', 'obligation_id', 'repf_id', 'po_id'] as $column) {
                $table->uuid($column)->nullable();
            }
            $table->string('status', 24);
            $table->string('reason', 500);
            $table->uuid('prepared_by');
            $table->string('last_contact', 500)->nullable();
            $table->json('resolution_json')->nullable();
            $table->uuid('evidence_confirmation_id')->nullable();
            $table->uuid('evidence_version_id')->nullable()->unique();
            $table->timestamps(6);
            $table->index(['chapter_id', 'updated_at', 'id']);
            $table->index(['chapter_id', 'adj_id', 'quarantine_lot_id']);
            $table->index(['chapter_id', 'obligation_id', 'repf_id', 'po_id'], 'supplier_followup_commitment_index');
        });

        Schema::create('supplier_followup_histories', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('chapter_id');
            $table->foreignUuid('followup_id')->constrained('supplier_followups');
            $table->unsignedInteger('version');
            $table->uuid('actor_user_id');
            $table->string('action', 40);
            $table->string('status', 24);
            $table->string('reason', 500)->nullable();
            $table->json('snapshot_json');
            $table->dateTime('recorded_at', 6);
            $table->unique(['followup_id', 'version']);
        });

        Schema::table('financial_resolution_obligations', function (Blueprint $table): void {
            $table->dateTime('resolved_at', 6)->nullable();
            $table->uuid('resolved_by')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('financial_resolution_obligations', function (Blueprint $table): void {
            $table->dropColumn(['resolved_at', 'resolved_by']);
        });

        Schema::dropIfExists('supplier_followup_histories');
        Schema::dropIfExists('supplier_followups');
    }
};
