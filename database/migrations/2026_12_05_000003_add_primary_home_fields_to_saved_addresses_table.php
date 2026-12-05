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
            if (!Schema::hasColumn('saved_addresses', 'label')) {
                $table->string('label', 50)->nullable()->after('user_id');
            }
            if (!Schema::hasColumn('saved_addresses', 'street_name')) {
                $table->string('street_name', 255)->nullable()->after('address');
            }
            if (!Schema::hasColumn('saved_addresses', 'house_number')) {
                $table->string('house_number', 50)->nullable()->after('street_name');
            }
            if (!Schema::hasColumn('saved_addresses', 'village_name')) {
                $table->string('village_name', 120)->nullable()->after('house_number');
            }
            if (!Schema::hasColumn('saved_addresses', 'postal_code')) {
                $table->string('postal_code', 20)->nullable()->after('subdistrict_name');
            }
            if (!Schema::hasColumn('saved_addresses', 'notes')) {
                $table->text('notes')->nullable()->after('postal_code');
            }
            if (!Schema::hasColumn('saved_addresses', 'is_default')) {
                $table->boolean('is_default')->default(false)->after('is_favorite');
                $table->index(['user_id', 'is_default'], 'saved_addresses_user_default_idx');
            }
            if (!Schema::hasColumn('saved_addresses', 'is_profile_home')) {
                $table->boolean('is_profile_home')->default(false)->after('is_default');
                $table->index(['user_id', 'is_profile_home'], 'saved_addresses_user_profile_home_idx');
            }
        });
    }

    public function down(): void
    {
        if (!Schema::hasTable('saved_addresses')) {
            return;
        }

        Schema::table('saved_addresses', function (Blueprint $table) {
            foreach (['saved_addresses_user_default_idx', 'saved_addresses_user_profile_home_idx'] as $idx) {
                try {
                    $table->dropIndex($idx);
                } catch (\Throwable $e) {
                    // Index might not exist
                }
            }

            $columns = array_values(array_filter([
                'label',
                'street_name',
                'house_number',
                'village_name',
                'postal_code',
                'notes',
                'is_default',
                'is_profile_home',
            ], fn (string $col) => Schema::hasColumn('saved_addresses', $col)));

            if ($columns !== []) {
                $table->dropColumn($columns);
            }
        });
    }
};
