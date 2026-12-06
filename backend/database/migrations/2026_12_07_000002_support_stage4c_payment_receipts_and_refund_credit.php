<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('payments', function (Blueprint $table): void {
            $table->uuid('so_id')->nullable()->change();
        });
        Schema::table('payment_refund_adjustments', function (Blueprint $table): void {
            $table->decimal('unallocated_credit_reduction_php', 14, 2)->default(0);
        });
    }

    public function down(): void
    {
        if (DB::table('payments')->whereNull('so_id')->exists()
            || DB::table('payment_refund_adjustments')->where('unallocated_credit_reduction_php', '>', 0)->exists()) {
            throw new RuntimeException('Stage 4C booth receipts or refund credit adjustments require this schema.');
        }

        Schema::table('payments', function (Blueprint $table): void {
            $table->uuid('so_id')->nullable(false)->change();
        });
        Schema::table('payment_refund_adjustments', function (Blueprint $table): void {
            $table->dropColumn('unallocated_credit_reduction_php');
        });
    }
};
