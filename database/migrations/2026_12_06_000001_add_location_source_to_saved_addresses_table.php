<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('saved_addresses')) {
            return;
        }

        Schema::table('saved_addresses', function (Blueprint $table) {
            if (!Schema::hasColumn('saved_addresses', 'location_source')) {
                $table->string('location_source', 40)->nullable()->after('notes');
            }
            if (!Schema::hasColumn('saved_addresses', 'is_manual_address')) {
                $table->boolean('is_manual_address')->default(false)->after('location_source');
            }
        });
    }

    public function down(): void
    {
        if (!Schema::hasTable('saved_addresses')) {
            return;
        }

        Schema::table('saved_addresses', function (Blueprint $table) {
            $columns = array_values(array_filter(
                ['location_source', 'is_manual_address'],
                fn (string $col) => Schema::hasColumn('saved_addresses', $col)
            ));

            if ($columns !== []) {
                $table->dropColumn($columns);
            }
        });
    }
};
