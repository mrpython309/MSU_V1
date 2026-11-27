<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('msu_grn_charges', function (Blueprint $table) {
            $table->id();
            $table->foreignId('msu_grn_id')->constrained('msu_grns')->cascadeOnDelete();
            $table->string('charge_name');
            $table->decimal('amount', 15, 2)->default(0);
            $table->decimal('tax_percentage', 8, 2)->default(0);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('msu_grn_charges');
    }
};
