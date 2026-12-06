<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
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
};
