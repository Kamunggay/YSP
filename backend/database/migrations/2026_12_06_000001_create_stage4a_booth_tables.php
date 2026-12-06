<?php

declare(strict_types=1);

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
                $table->string('return_reason', 500)->nullable();
                $table->string('cancel_reason', 500)->nullable();
                $table->dateTime('closed_at', 6)->nullable();
                $table->timestamps(6);

                $table->unique(['chapter_id', 'reference'], 'booths_chapter_reference_unique');
                $table->index(['chapter_id', 'event_id', 'status'], 'booths_chapter_event_status_idx');
            });
        } else {
            Schema::table('booths', function (Blueprint $table): void {
                if (! Schema::hasColumn('booths', 'return_reason')) {
                    $table->string('return_reason', 500)->nullable();
                }
                if (! Schema::hasColumn('booths', 'cancel_reason')) {
                    $table->string('cancel_reason', 500)->nullable();
                }
            });
        }

        Schema::create('booth_histories', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('chapter_id');
            $table->foreignUuid('booth_id')->constrained('booths')->cascadeOnDelete();
            $table->unsignedInteger('version');
            $table->unsignedInteger('material_version');
            $table->string('status', 32);
            $table->uuid('actor_id');
            $table->dateTime('occurred_at', 6);
            $table->string('reason', 500)->nullable();
            $table->json('snapshot_json')->nullable();

            $table->unique(['booth_id', 'version'], 'booth_histories_version_unique');
            $table->index(['chapter_id', 'booth_id'], 'booth_histories_chapter_booth_idx');
        });

        Schema::create('booth_float_movements', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('chapter_id');
            $table->foreignUuid('booth_id')->constrained('booths')->cascadeOnDelete();
            $table->uuid('event_id');
            $table->unsignedInteger('version')->default(1);
            $table->string('direction', 16);
            $table->decimal('amount_php', 14, 2);
            $table->dateTime('transferred_at', 6);
            $table->uuid('verified_by');
            $table->decimal('float_outstanding_php', 14, 2);
            $table->decimal('revenue_recognized_php', 14, 2)->default(0);
            $table->dateTime('created_at', 6);

            $table->index(['chapter_id', 'booth_id', 'created_at'], 'booth_float_chapter_booth_idx');
        });

        Schema::create('booth_checkouts', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('chapter_id');
            $table->foreignUuid('booth_id')->constrained('booths')->cascadeOnDelete();
            $table->uuid('rf_id')->index();
            $table->string('reference', 120);
            $table->string('status', 32);
            $table->unsignedInteger('version')->default(1);
            $table->unsignedInteger('material_version')->default(1);
            $table->uuid('prepared_by');
            $table->uuid('custodian_id');
            $table->json('material_json');
            $table->json('snapshot_json');
            $table->string('snapshot_sha256', 64);
            $table->string('acknowledgment_mode', 32)->nullable();
            $table->uuid('acknowledgment_id')->nullable();
            $table->json('acknowledgment_json')->nullable();
            $table->dateTime('posted_at', 6)->nullable();
            $table->uuid('posted_by')->nullable();
            $table->uuid('inventory_posting_id')->nullable()->unique('booth_checkouts_posting_unique');
            $table->string('cancel_reason', 500)->nullable();
            $table->timestamps(6);

            $table->unique(['chapter_id', 'reference'], 'booth_checkouts_chapter_ref_unique');
            $table->index(['chapter_id', 'booth_id', 'status'], 'booth_checkouts_chapter_booth_status_idx');
        });

        Schema::create('booth_checkout_lines', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('chapter_id');
            $table->foreignUuid('checkout_id')->constrained('booth_checkouts')->cascadeOnDelete();
            $table->uuid('rf_line_id');
            $table->uuid('reservation_id');
            $table->uuid('lot_id');
            $table->uuid('variant_id');
            $table->uuid('unit_id');
            $table->unsignedInteger('reservation_material_version');
            $table->json('ranges_json');
            $table->decimal('actual_quantity', 20, 6);
            $table->decimal('price_php', 14, 2);

            $table->index(['checkout_id', 'id'], 'bcl_checkout_idx');
        });

        Schema::create('booth_checkout_movements', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('chapter_id');
            $table->foreignUuid('checkout_id')->constrained('booth_checkouts')->cascadeOnDelete();
            $table->uuid('booth_id');
            $table->uuid('reservation_id');
            $table->uuid('lot_id');
            $table->uuid('target_lot_id');
            $table->unsignedInteger('reservation_material_version');
            $table->json('ranges_json');
            $table->decimal('actual_quantity', 20, 6);
            $table->string('from_custody', 32);
            $table->string('to_custody', 32);
            $table->string('condition', 32);
            $table->uuid('inventory_posting_id');
            $table->dateTime('created_at', 6);

            $table->index(['chapter_id', 'checkout_id'], 'bcm_chapter_checkout_idx');
        });

        Schema::create('booth_manual_or_series', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('chapter_id');
            $table->string('series_prefix', 32);

            $table->unique(['chapter_id', 'series_prefix'], 'bmor_series_chapter_prefix_unique');
        });

        Schema::create('booth_manual_or_books', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('chapter_id');
            $table->foreignUuid('booth_id')->constrained('booths')->cascadeOnDelete();
            $table->string('series_prefix', 32);
            $table->unsignedBigInteger('start_number');
            $table->unsignedBigInteger('end_number');
            $table->uuid('issued_to_user_id');
            $table->uuid('allocated_by');
            $table->dateTime('allocated_at', 6);
            $table->string('status', 32)->default('open');
            $table->unsignedInteger('version')->default(1);
            $table->unsignedInteger('material_version')->default(1);
            $table->json('reconciliation_json')->nullable();
            $table->timestamps(6);

            $table->index(['chapter_id', 'series_prefix', 'start_number', 'end_number'], 'bmor_books_chapter_prefix_range_idx');
            $table->index(['chapter_id', 'booth_id'], 'bmor_books_chapter_booth_idx');
        });

        Schema::create('booth_sales', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('chapter_id');
            $table->foreignUuid('booth_id')->constrained('booths')->cascadeOnDelete();
            $table->uuid('event_id');
            $table->unsignedInteger('version')->default(1);
            $table->unsignedInteger('material_version')->default(1);
            $table->string('entry_mode', 24);
            $table->uuid('recorded_by');
            $table->dateTime('original_sold_at', 6);
            $table->dateTime('entered_at', 6);
            $table->string('receipt_reference', 120);
            $table->boolean('electronic_or_issued');
            $table->boolean('independent_reconciliation_required')->default(true);
            $table->uuid('manual_or_book_id')->nullable();
            $table->unsignedBigInteger('manual_or_number')->nullable();
            $table->json('evidence_json')->nullable();
            $table->uuid('evidence_confirmation_id')->nullable();
            $table->json('payment_json');
            $table->decimal('total_php', 14, 2);
            $table->uuid('inventory_posting_id')->nullable()->unique('booth_sales_posting_unique');
            $table->timestamps(6);

            $table->unique(['chapter_id', 'receipt_reference'], 'booth_sales_chapter_receipt_unique');
            $table->unique(['manual_or_book_id', 'manual_or_number'], 'booth_sales_book_number_unique');
            $table->index(['chapter_id', 'booth_id', 'entry_mode'], 'booth_sales_chapter_booth_mode_idx');
        });

        Schema::create('booth_sale_lines', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('chapter_id');
            $table->foreignUuid('booth_sale_id')->constrained('booth_sales')->cascadeOnDelete();
            $table->uuid('variant_id');
            $table->decimal('quantity', 20, 6);
            $table->unsignedTinyInteger('quantity_scale');
            $table->decimal('unit_price_php', 14, 2);
            $table->decimal('line_total_php', 14, 2);
            $table->json('movements_json')->nullable();

            $table->index(['booth_sale_id', 'id'], 'bsl_sale_idx');
        });

        Schema::create('booth_manual_or_slips', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('chapter_id');
            $table->uuid('booth_id');
            $table->foreignUuid('manual_or_book_id')->constrained('booth_manual_or_books')->cascadeOnDelete();
            $table->string('series_prefix', 32);
            $table->unsignedBigInteger('manual_or_number');
            $table->string('slip_status', 32);
            $table->uuid('sale_id')->nullable();
            $table->uuid('actor_id');
            $table->string('reason', 500)->nullable();
            $table->json('evidence_json');
            $table->uuid('evidence_version_id');
            $table->uuid('evidence_confirmation_id');
            $table->dateTime('recorded_at', 6);

            $table->unique(['manual_or_book_id', 'manual_or_number'], 'bmor_slips_book_number_unique');
            $table->unique('evidence_version_id', 'bmor_slips_evidence_version_unique');
            $table->index(['chapter_id', 'booth_id'], 'bmor_slips_chapter_booth_idx');
        });
    }

    public function down(): void
    {
        foreach ([
            'booth_manual_or_slips',
            'booth_sale_lines',
            'booth_sales',
            'booth_manual_or_books',
            'booth_manual_or_series',
            'booth_checkout_movements',
            'booth_checkout_lines',
            'booth_checkouts',
            'booth_float_movements',
            'booth_histories',
        ] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
