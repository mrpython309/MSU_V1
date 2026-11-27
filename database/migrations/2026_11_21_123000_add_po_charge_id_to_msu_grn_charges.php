<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('msu_grn_charges', function (Blueprint $table) {
            $table->foreignId('msu_purchase_order_charge_id')
                ->nullable()
                ->after('msu_grn_id')
                ->constrained('msu_purchase_order_charges')
                ->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('msu_grn_charges', function (Blueprint $table) {
            $table->dropConstrainedForeignId('msu_purchase_order_charge_id');
        });
    }
};
