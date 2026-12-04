<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('repf_lines', function (Blueprint $table): void {
            $table->json('so_funding_attribution')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('repf_lines', function (Blueprint $table): void {
            $table->dropColumn('so_funding_attribution');
        });
    }
};
