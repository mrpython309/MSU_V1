<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        $status = "LOWER(REPLACE(REPLACE(TRIM(assets.audit_status), '-', '_'), ' ', '_'))";
        $legacyAudits = DB::table('assets')
            ->leftJoin('users', 'users.id', '=', 'assets.audited_by')
            ->leftJoin('asset_audits as existing_audit', 'existing_audit.asset_id', '=', 'assets.id')
            ->whereNotNull('assets.audited_at')
            ->whereIn(DB::raw($status), ['audited', 'found', 'not_found', 'notfound'])
            ->whereNull('existing_audit.id')
            ->select('assets.id as asset_id', 'users.id as auditor_id')
            ->selectRaw("CASE WHEN {$status} IN ('audited', 'found') THEN 'Audited' ELSE 'Not Found' END")
            ->selectRaw("'legacy'")
            ->addSelect('assets.audited_at', 'assets.audited_at as created_at', 'assets.audited_at as updated_at');

        DB::table('asset_audits')->insertUsing([
            'asset_id', 'auditor_id', 'audit_status', 'source', 'audited_at', 'created_at', 'updated_at',
        ], $legacyAudits);
    }

    public function down(): void
    {
        // Preserve the recovered audit records on rollback.
    }
};
