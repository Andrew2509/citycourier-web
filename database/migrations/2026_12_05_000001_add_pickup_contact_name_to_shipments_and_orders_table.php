<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('shipments') && ! Schema::hasColumn('shipments', 'pickup_contact_name')) {
            Schema::table('shipments', function (Blueprint $table) {
                $table->string('pickup_contact_name')->nullable()->after('sender_name');
            });

            // Backfill pesanan lama secara aman: gunakan sender_name jika ada, jika kosong gunakan customer_name.
            DB::table('shipments')
                ->whereNull('pickup_contact_name')
                ->update([
                    'pickup_contact_name' => DB::raw("COALESCE(NULLIF(TRIM(sender_name), ''), customer_name)"),
                ]);
        }

        if (Schema::hasTable('orders') && ! Schema::hasColumn('orders', 'pickup_contact_name')) {
            Schema::table('orders', function (Blueprint $table) {
                $table->string('pickup_contact_name')->nullable()->after('customer_name');
            });

            // Backfill order lama dari shipment terkait jika tersedia, selain itu fallback ke customer_name.
            DB::table('orders')
                ->whereNull('pickup_contact_name')
                ->update([
                    'pickup_contact_name' => DB::raw('customer_name'),
                ]);
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('shipments') && Schema::hasColumn('shipments', 'pickup_contact_name')) {
            Schema::table('shipments', function (Blueprint $table) {
                $table->dropColumn('pickup_contact_name');
            });
        }

        if (Schema::hasTable('orders') && Schema::hasColumn('orders', 'pickup_contact_name')) {
            Schema::table('orders', function (Blueprint $table) {
                $table->dropColumn('pickup_contact_name');
            });
        }
    }
};
