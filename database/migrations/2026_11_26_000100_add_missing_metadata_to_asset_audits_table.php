<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $columns = ['source', 'company_id', 'branch_id', 'location_id', 'latitude', 'longitude'];
        $missing = array_diff($columns, Schema::getColumnListing('asset_audits'));

        if ($missing === []) {
            return;
        }

        Schema::table('asset_audits', function (Blueprint $table) use ($missing) {
            if (in_array('source', $missing, true)) {
                $table->string('source', 50)->default('web');
            }
            if (in_array('company_id', $missing, true)) {
                $table->foreignId('company_id')->nullable()->constrained()->nullOnDelete();
            }
            if (in_array('branch_id', $missing, true)) {
                $table->foreignId('branch_id')->nullable()->constrained()->nullOnDelete();
            }
            if (in_array('location_id', $missing, true)) {
                $table->foreignId('location_id')->nullable()->constrained('branch_locations')->nullOnDelete();
            }
            if (in_array('latitude', $missing, true)) {
                $table->decimal('latitude', 10, 8)->nullable();
            }
            if (in_array('longitude', $missing, true)) {
                $table->decimal('longitude', 11, 8)->nullable();
            }
        });
    }

    public function down(): void
    {
        // The original table may already have included metadata and audit records.
    }
};
