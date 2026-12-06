<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('payout_destinations')) {
            return;
        }

        Schema::table('payout_destinations', function (Blueprint $table) {
            $table->text('account_number')->change();
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('payout_destinations')) {
            return;
        }

        Schema::table('payout_destinations', function (Blueprint $table) {
            $table->string('account_number', 80)->change();
        });
    }
};
