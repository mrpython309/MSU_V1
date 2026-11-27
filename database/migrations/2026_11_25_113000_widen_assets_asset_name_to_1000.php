<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Asset Description (asset_name) now allows 1000 characters.
     *
     * The full index is dropped first because a VARCHAR(1000) utf8mb4 key
     * exceeds InnoDB's 3072-byte limit. A 191-character prefix index is
     * recreated so prefix lookups still have an index.
     */
    public function up(): void
    {
        if (! Schema::hasTable('assets') || ! Schema::hasColumn('assets', 'asset_name')) {
            return;
        }

        $this->dropIndexIfExists('assets', 'assets_asset_name_idx');

        DB::statement('ALTER TABLE assets MODIFY asset_name VARCHAR(1000) NOT NULL');

        DB::statement('CREATE INDEX assets_asset_name_idx ON assets (asset_name(191))');
    }

    public function down(): void
    {
        if (! Schema::hasTable('assets') || ! Schema::hasColumn('assets', 'asset_name')) {
            return;
        }

        $this->dropIndexIfExists('assets', 'assets_asset_name_idx');

        DB::statement('ALTER TABLE assets MODIFY asset_name VARCHAR(255) NOT NULL');

        DB::statement('CREATE INDEX assets_asset_name_idx ON assets (asset_name)');
    }

    private function dropIndexIfExists(string $table, string $indexName): void
    {
        $row = DB::selectOne(
            'SELECT 1
             FROM information_schema.statistics
             WHERE table_schema = DATABASE()
               AND table_name = ?
               AND index_name = ?
             LIMIT 1',
            [$table, $indexName]
        );

        if ($row === null) {
            return;
        }

        DB::statement("ALTER TABLE `{$table}` DROP INDEX `{$indexName}`");
    }
};
