<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('courier_reviews')) {
            Schema::create('courier_reviews', function (Blueprint $table) {
                $table->id();
                $table->foreignId('order_id')->constrained('orders')->cascadeOnDelete();
                $table->foreignId('shipment_id')->nullable()->constrained('shipments')->nullOnDelete();
                $table->foreignId('courier_id')->constrained('couriers')->cascadeOnDelete();
                $table->foreignId('customer_id')->constrained('users')->cascadeOnDelete();
                $table->unsignedTinyInteger('rating');
                $table->text('comment')->nullable();
                $table->timestamps();

                $table->unique('order_id', 'courier_reviews_order_id_unique');
                $table->unique('shipment_id', 'courier_reviews_shipment_id_unique');
                $table->index(['courier_id', 'created_at'], 'courier_reviews_courier_created_idx');
                $table->index(['courier_id', 'rating'], 'courier_reviews_courier_rating_idx');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('courier_reviews');
    }
};
