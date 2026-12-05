<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('internal_rfs', 'booth_id')) {
            Schema::table('internal_rfs', function (Blueprint $table): void {
                $table->string('booth_id', 64)->nullable()->index()->after('event_id');
                $table->index(['chapter_id', 'booth_id', 'event_id'], 'rf_chapter_booth_event_idx');
            });
        }

        if (! Schema::hasTable('booths')) {
            Schema::create('booths', function (Blueprint $table): void {
                $table->uuid('id')->primary();
                $table->uuid('chapter_id')->index();
                $table->uuid('event_id')->index();
                $table->string('reference', 120)->nullable();
                $table->string('name', 120);
                $table->uuid('location_id')->index();
                $table->string('status', 32)->default('draft');
                $table->unsignedInteger('version')->default(1);
                $table->unsignedInteger('material_version')->default(1);
                $table->uuid('prepared_by');
                $table->uuid('custodian_id')->index();
                $table->uuid('cashier_id')->index();
                $table->dateTime('opens_at', 6);
                $table->dateTime('closes_at', 6);
                $table->decimal('authorized_float_php', 14, 2)->default(0);
                $table->dateTime('remittance_due_at', 6);
                $table->json('prices_json');
                $table->json('operational_approval_json')->nullable();
                $table->json('financial_approval_json')->nullable();
                $table->dateTime('closed_at', 6)->nullable();
                $table->timestamps(6);

                $table->unique(['chapter_id', 'reference'], 'booths_chapter_reference_unique');
                $table->index(['chapter_id', 'event_id', 'status'], 'booths_chapter_event_status_idx');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('booths');

        if (Schema::hasColumn('internal_rfs', 'booth_id')) {
            Schema::table('internal_rfs', function (Blueprint $table): void {
                $table->dropIndex('rf_chapter_booth_event_idx');
                $table->dropColumn('booth_id');
            });
        }
    }
};
