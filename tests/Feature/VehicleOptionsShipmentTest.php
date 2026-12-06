<?php

namespace Tests\Feature;

use App\Models\Order;
use App\Models\Shipment;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class VehicleOptionsShipmentTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->dropSchema();
        $this->createSchema();
    }

    private function dropSchema(): void
    {
        DB::statement('PRAGMA foreign_keys=0');
        foreach ([
            'courier_reviews',
            'model_has_roles',
            'roles',
            'shipment_logs',
            'courier_locations',
            'payments',
            'orders',
            'shipments',
            'couriers',
            'settings',
            'users',
        ] as $table) {
            Schema::dropIfExists($table);
        }
        DB::statement('PRAGMA foreign_keys=1');
    }

    private function createSchema(): void
    {
        Schema::create('users', function ($table) {
            $table->id();
            $table->string('name');
            $table->string('email')->unique();
            $table->timestamp('email_verified_at')->nullable();
            $table->string('password');
            $table->string('phone', 20)->nullable();
            $table->timestamp('phone_verified_at')->nullable();
            $table->string('role')->default('customer');
            $table->string('address')->nullable();
            $table->rememberToken();
            $table->timestamps();
        });

        Schema::create('settings', function ($table) {
            $table->id();
            $table->string('key')->unique();
            $table->text('value')->nullable();
            $table->string('group')->default('general');
            $table->timestamps();
        });

        Schema::create('couriers', function ($table) {
            $table->id();
            $table->foreignId('user_id');
            $table->string('phone', 20)->nullable();
            $table->string('nik', 20)->nullable();
            $table->text('address')->nullable();
            $table->string('city')->nullable();
            $table->string('photo')->nullable();
            $table->string('vehicle_type')->default('motor');
            $table->string('vehicle_brand')->nullable();
            $table->string('vehicle_model')->nullable();
            $table->string('vehicle_year')->nullable();
            $table->string('vehicle_color')->nullable();
            $table->string('vehicle_plate')->nullable();
            $table->boolean('is_verified')->default(true);
            $table->boolean('is_active')->default(true);
            $table->string('work_status')->default('online');
            $table->timestamp('status_changed_at')->nullable();
            $table->decimal('rating_avg', 2, 1)->nullable();
            $table->unsignedInteger('rating_count')->default(0);
            $table->decimal('latitude', 10, 8)->nullable();
            $table->decimal('longitude', 11, 8)->nullable();
            $table->timestamps();
        });

        Schema::create('shipments', function ($table) {
            $table->id();
            $table->string('shipment_number')->unique();
            $table->foreignId('user_id')->nullable();
            $table->string('customer_name');
            $table->string('customer_phone');
            $table->string('sender_name');
            $table->string('pickup_contact_name')->nullable();
            $table->string('sender_phone');
            $table->text('sender_address');
            $table->decimal('sender_latitude', 10, 8)->nullable();
            $table->decimal('sender_longitude', 11, 8)->nullable();
            $table->string('origin_name')->nullable();
            $table->string('origin_id')->nullable();
            $table->string('receiver_name');
            $table->string('receiver_phone');
            $table->text('receiver_address');
            $table->decimal('receiver_latitude', 10, 8)->nullable();
            $table->decimal('receiver_longitude', 11, 8)->nullable();
            $table->string('destination_name')->nullable();
            $table->string('destination_id')->nullable();
            $table->string('package_description')->nullable();
            $table->decimal('package_weight', 8, 2)->default(1);
            $table->decimal('length', 8, 2)->nullable();
            $table->decimal('width', 8, 2)->nullable();
            $table->decimal('height', 8, 2)->nullable();
            $table->decimal('volume', 10, 2)->nullable();
            $table->string('courier_code')->nullable();
            $table->string('courier_name')->nullable();
            $table->string('courier_service')->nullable();
            $table->string('vehicle')->nullable();
            $table->string('etd')->nullable();
            $table->bigInteger('shipping_cost')->default(0);
            $table->boolean('insurance')->default(false);
            $table->boolean('wood_packing')->default(false);
            $table->bigInteger('total_cost')->default(0);
            $table->string('payment_method')->nullable();
            $table->boolean('scheduled_pickup')->default(false);
            $table->string('pickup_time')->nullable();
            $table->timestamp('pickup_scheduled_at')->nullable();
            $table->timestamp('estimated_delivery')->nullable();
            $table->string('status')->default('pending');
            $table->string('tracking_number')->nullable();
            $table->text('notes')->nullable();
            $table->timestamp('cancelled_at')->nullable();
            $table->string('cancelled_by')->nullable();
            $table->text('cancellation_reason')->nullable();
            $table->string('cancelled_from_status')->nullable();
            $table->boolean('whatsapp_notification')->default(false);
            $table->timestamp('whatsapp_sent_at')->nullable();
            $table->timestamps();
        });

        Schema::create('orders', function ($table) {
            $table->id();
            $table->string('order_number', 50)->unique();
            $table->foreignId('courier_id')->nullable();
            $table->string('customer_name');
            $table->string('pickup_contact_name')->nullable();
            $table->string('customer_phone', 20);
            $table->text('pickup_address');
            $table->decimal('pickup_latitude', 10, 8)->nullable();
            $table->decimal('pickup_longitude', 11, 8)->nullable();
            $table->text('delivery_address');
            $table->decimal('delivery_latitude', 10, 8)->nullable();
            $table->decimal('delivery_longitude', 11, 8)->nullable();
            $table->text('package_description')->nullable();
            $table->decimal('package_weight', 8, 2)->default(1);
            $table->string('vehicle')->default('motor');
            $table->decimal('price', 12, 0)->default(0);
            $table->string('status')->default('pending');
            $table->boolean('scheduled_pickup')->default(false);
            $table->string('pickup_time')->nullable();
            $table->timestamp('pickup_scheduled_at')->nullable();
            $table->text('notes')->nullable();
            $table->string('pickup_photo')->nullable();
            $table->string('delivery_photo')->nullable();
            $table->timestamp('pickup_started_at')->nullable();
            $table->timestamp('picked_up_at')->nullable();
            $table->timestamp('delivering_at')->nullable();
            $table->timestamp('delivered_at')->nullable();
            $table->timestamp('cancelled_at')->nullable();
            $table->string('cancelled_by')->nullable();
            $table->text('cancellation_reason')->nullable();
            $table->string('cancelled_from_status')->nullable();
            $table->string('courier_cancel_status')->nullable();
            $table->timestamps();
        });

        Schema::create('payments', function ($table) {
            $table->id();
            $table->foreignId('shipment_id')->nullable();
            $table->string('payment_id')->nullable();
            $table->string('status')->default('pending');
            $table->string('payment_type')->nullable();
            $table->string('channel_code')->nullable();
            $table->string('va_number')->nullable();
            $table->bigInteger('amount')->default(0);
            $table->timestamp('expired_at')->nullable();
            $table->string('payment_url')->nullable();
            $table->text('qr_string')->nullable();
            $table->timestamps();
        });

        Schema::create('shipment_logs', function ($table) {
            $table->id();
            $table->foreignId('shipment_id');
            $table->foreignId('courier_id')->nullable();
            $table->string('status');
            $table->string('location')->nullable();
            $table->text('description')->nullable();
            $table->decimal('latitude', 10, 8)->nullable();
            $table->decimal('longitude', 11, 8)->nullable();
            $table->decimal('accuracy', 8, 2)->nullable();
            $table->timestamps();
        });

        Schema::create('courier_locations', function ($table) {
            $table->id();
            $table->foreignId('courier_id');
            $table->foreignId('shipment_id')->nullable();
            $table->decimal('latitude', 10, 8);
            $table->decimal('longitude', 11, 8);
            $table->decimal('accuracy', 8, 2)->nullable();
            $table->decimal('speed_kmh', 8, 2)->nullable();
            $table->unsignedTinyInteger('battery_percent')->nullable();
            $table->timestamp('recorded_at')->nullable();
            $table->timestamps();
        });

        Schema::create('roles', function ($table) {
            $table->id();
            $table->string('name');
            $table->string('guard_name')->default('web');
            $table->timestamps();
        });

        Schema::create('model_has_roles', function ($table) {
            $table->unsignedBigInteger('role_id');
            $table->string('model_type');
            $table->unsignedBigInteger('model_id');
            $table->primary(['role_id', 'model_id', 'model_type']);
        });

        Schema::create('courier_reviews', function ($table) {
            $table->id();
            $table->foreignId('order_id')->unique();
            $table->foreignId('shipment_id')->nullable()->unique();
            $table->foreignId('courier_id');
            $table->foreignId('customer_id');
            $table->unsignedTinyInteger('rating');
            $table->text('comment')->nullable();
            $table->timestamps();
        });
    }

    private function makeCustomer(): User
    {
        return User::create([
            'name'     => 'Andrew Customer',
            'email'    => fake()->unique()->safeEmail(),
            'password' => Hash::make('secret'),
            'phone'    => '081234567890',
            'role'     => 'customer',
        ]);
    }

    private function payload(array $overrides = []): array
    {
        return array_merge([
            'sender_phone'        => '081234567890',
            'sender_address'      => 'Sukolilo, Surabaya',
            'receiver_name'       => 'Budi Santoso',
            'receiver_phone'      => '081299998888',
            'receiver_address'    => 'Baratajaya, Surabaya',
            'package_description' => 'Kargo Barang',
            'package_weight'      => 10.0,
            'length'              => 30,
            'width'               => 25,
            'height'              => 20,
            'courier_code'        => 'motor',
            'courier_name'        => 'Motor',
            'courier_service'     => 'Instant',
            'vehicle_type'        => 'motor',
            'shipping_cost'       => 20000,
            'total_cost'          => 20000,
            'payment_method'      => 'COD',
        ], $overrides);
    }

    public function test_all_five_vehicles_create_shipment_sync_order_and_expose_display_name(): void
    {
        $customer = $this->makeCustomer();
        Sanctum::actingAs($customer);

        $cases = [
            ['vehicle' => 'motor', 'display' => 'Motor', 'weight' => 12, 'l' => 30, 'w' => 30, 'h' => 40, 'cost' => 18000],
            ['vehicle' => 'mobil', 'display' => 'Mobil', 'weight' => 60, 'l' => 80, 'w' => 70, 'h' => 60, 'cost' => 45000],
            ['vehicle' => 'pickup_truck', 'display' => 'Pickup Truck', 'weight' => 500, 'l' => 180, 'w' => 120, 'h' => 100, 'cost' => 150000],
            ['vehicle' => 'box_truck', 'display' => 'Box Truck', 'weight' => 1500, 'l' => 280, 'w' => 160, 'h' => 150, 'cost' => 320000],
            ['vehicle' => 'large_truck', 'display' => 'Large Truck', 'weight' => 3500, 'l' => 380, 'w' => 190, 'h' => 180, 'cost' => 650000],
        ];

        foreach ($cases as $c) {
            $res = $this->postJson('/api/shipments', $this->payload([
                'package_weight' => $c['weight'],
                'length'         => $c['l'],
                'width'          => $c['w'],
                'height'         => $c['h'],
                'courier_code'   => $c['vehicle'],
                'courier_name'   => $c['display'],
                'vehicle_type'   => $c['vehicle'],
                'shipping_cost'  => $c['cost'],
                'total_cost'     => $c['cost'],
            ]))->assertCreated();

            $shipmentId = $res->json('data.id');
            $shipment = Shipment::findOrFail($shipmentId);
            $order = Order::where('order_number', $shipment->shipment_number)->firstOrFail();

            $this->assertSame($c['vehicle'], $shipment->vehicle);
            $this->assertSame($c['vehicle'], $order->vehicle);
            $this->assertSame($c['display'], $shipment->vehicle_display_name);
            $this->assertSame($c['display'], $order->vehicle_display_name);

            $showRes = $this->getJson('/api/shipments/' . $shipmentId)->assertOk();
            $showRes->assertJsonPath('data.vehicle', $c['vehicle']);
            $showRes->assertJsonPath('data.vehicle_display_name', $c['display']);

            $trackRes = $this->getJson('/api/shipments/' . $shipment->tracking_number . '/tracking')->assertOk();
            $trackRes->assertJsonPath('data.vehicle', $c['vehicle']);
            $trackRes->assertJsonPath('data.vehicle_display_name', $c['display']);
        }
    }

    public function test_rejects_undersized_vehicle_for_weight_and_recommends_larger_vehicle(): void
    {
        $customer = $this->makeCustomer();
        Sanctum::actingAs($customer);

        $res = $this->postJson('/api/shipments', $this->payload([
            'package_weight' => 450,
            'length'         => 120,
            'width'          => 100,
            'height'         => 90,
            'courier_code'   => 'mobil',
            'courier_name'   => 'Mobil',
            'vehicle_type'   => 'mobil',
        ]))->assertStatus(422);

        $res->assertJsonPath('error_code', 'VEHICLE_CAPACITY_EXCEEDED');
        $res->assertJsonPath('recommended_vehicle', 'pickup_truck');
        $res->assertJsonPath('recommended_name', 'Pickup Truck');
    }

    public function test_rejects_volumetric_or_dimension_overflow_for_pickup_and_recommends_box_truck(): void
    {
        $customer = $this->makeCustomer();
        Sanctum::actingAs($customer);

        // Berat aktual ringan (50 kg), tapi panjang 260 cm > maks Pickup Truck (220 cm)
        $res = $this->postJson('/api/shipments', $this->payload([
            'package_weight' => 50,
            'length'         => 260,
            'width'          => 140,
            'height'         => 130,
            'courier_code'   => 'pickup_truck',
            'courier_name'   => 'Pickup Truck',
            'vehicle_type'   => 'pickup_truck',
        ]))->assertStatus(422);

        $res->assertJsonPath('error_code', 'VEHICLE_CAPACITY_EXCEEDED');
        $res->assertJsonPath('recommended_vehicle', 'box_truck');
        $res->assertJsonPath('recommended_name', 'Box Truck');
    }

    public function test_rejects_unknown_vehicle_type(): void
    {
        $customer = $this->makeCustomer();
        Sanctum::actingAs($customer);

        $this->postJson('/api/shipments', $this->payload([
            'vehicle_type' => 'helicopter',
        ]))->assertStatus(422);
    }
}
