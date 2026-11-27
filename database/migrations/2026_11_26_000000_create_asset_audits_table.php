<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('asset_audits')) {
            return;
        }

        Schema::create('asset_audits', function (Blueprint $table) {
            $table->id();
            $table->foreignId('asset_id')->constrained()->cascadeOnDelete();
            $table->foreignId('auditor_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('audit_status', 50)->default('Pending Audit')->index();
            $table->string('previous_status', 50)->nullable();
            $table->string('location_status', 50)->nullable();
            $table->string('source', 50)->default('web');
            $table->foreignId('company_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('branch_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('location_id')->nullable()->constrained('branch_locations')->nullOnDelete();
            $table->decimal('latitude', 10, 8)->nullable();
            $table->decimal('longitude', 11, 8)->nullable();
            $table->text('remarks')->nullable();
            $table->timestamp('audited_at')->nullable();
            $table->timestamps();
            $table->index(['asset_id', 'created_at']);
        });
    }

    public function down(): void
    {
        // Some installations already had this table before the migration.
        // Preserve audit history on rollback.
    }
};
