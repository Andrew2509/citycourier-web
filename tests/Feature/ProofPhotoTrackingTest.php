<?php

namespace Tests\Feature;

use App\Models\Courier;
use App\Models\Order;
use App\Models\Shipment;
use App\Models\User;
use App\Services\TrackingService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;
use Tests\Traits\CreatesPaymentWalletSchema;

class ProofPhotoTrackingTest extends TestCase
{
    use CreatesPaymentWalletSchema;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpBaseTablesForWalletTests();

        Schema::table('couriers', function (Blueprint $table): void {
            if (! Schema::hasColumn('couriers', 'latitude')) {
                $table->decimal('latitude', 10, 8)->nullable();
            }
            if (! Schema::hasColumn('couriers', 'longitude')) {
                $table->decimal('longitude', 11, 8)->nullable();
            }
            if (! Schema::hasColumn('couriers', 'work_status')) {
                $table->string('work_status', 24)->nullable();
            }
            if (! Schema::hasColumn('couriers', 'status_changed_at')) {
                $table->timestamp('status_changed_at')->nullable();
            }
        });

        Schema::table('shipments', function (Blueprint $table): void {
            foreach (['sender_latitude', 'sender_longitude', 'receiver_latitude', 'receiver_longitude'] as $col) {
                if (! Schema::hasColumn('shipments', $col)) {
                    $table->decimal($col, 10, 7)->nullable();
                }
            }
            if (! Schema::hasColumn('shipments', 'cancelled_at')) {
                $table->timestamp('cancelled_at')->nullable();
            }
            if (! Schema::hasColumn('shipments', 'cancelled_by')) {
                $table->string('cancelled_by', 50)->nullable();
            }
            if (! Schema::hasColumn('shipments', 'cancellation_reason')) {
                $table->text('cancellation_reason')->nullable();
            }
            if (! Schema::hasColumn('shipments', 'cancelled_from_status')) {
                $table->string('cancelled_from_status', 50)->nullable();
            }
        });

        Schema::table('orders', function (Blueprint $table): void {
            foreach (['issue_reason', 'issue_notes', 'pickup_photo', 'cancelled_by', 'cancelled_from_status', 'courier_cancel_status', 'courier_cancel_reason', 'courier_cancel_priority'] as $col) {
                if (! Schema::hasColumn('orders', $col)) {
                    $table->string($col)->nullable();
                }
            }
            foreach (['cancellation_reason', 'courier_cancel_notes'] as $col) {
                if (! Schema::hasColumn('orders', $col)) {
                    $table->text($col)->nullable();
                }
            }
            foreach (['pickup_started_at', 'picked_up_at', 'delivering_at', 'cancelled_at', 'courier_cancelled_at'] as $col) {
                if (! Schema::hasColumn('orders', $col)) {
                    $table->timestamp($col)->nullable();
                }
            }
            if (! Schema::hasColumn('orders', 'courier_cancelled_by_id')) {
                $table->unsignedBigInteger('courier_cancelled_by_id')->nullable();
            }
        });

        if (! Schema::hasTable('shipment_logs')) {
            Schema::create('shipment_logs', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('shipment_id')->constrained('shipments')->cascadeOnDelete();
                $table->unsignedBigInteger('courier_id')->nullable();
                $table->string('status');
                $table->string('location')->nullable();
                $table->text('description')->nullable();
                $table->decimal('latitude', 10, 7)->nullable();
                $table->decimal('longitude', 10, 7)->nullable();
                $table->decimal('accuracy', 8, 2)->nullable();
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('courier_locations')) {
            Schema::create('courier_locations', function (Blueprint $table): void {
                $table->id();
                $table->unsignedBigInteger('courier_id');
                $table->unsignedBigInteger('shipment_id')->nullable();
                $table->decimal('latitude', 10, 7);
                $table->decimal('longitude', 10, 7);
                $table->decimal('accuracy', 8, 2)->nullable();
                $table->decimal('speed_kmh', 8, 2)->nullable();
                $table->unsignedInteger('battery_percent')->nullable();
                $table->timestamp('recorded_at')->nullable();
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('roles')) {
            (require database_path('migrations/2026_04_17_071227_create_permission_tables.php'))->up();
        }

        (require database_path('migrations/2026_10_29_215000_create_order_rejections_table.php'))->up();
    }

    private function createCourier(bool $isActive = true, bool $isVerified = true, string $suffix = '1'): array
    {
        $user = User::create([
            'name'     => "Kurir {$suffix}",
            'email'    => "kurir_{$suffix}_" . uniqid() . '@example.com',
            'phone'    => '0812' . rand(10000000, 99999999),
            'role'     => 'courier',
            'password' => Hash::make('password123'),
        ]);

        $courier = Courier::create([
            'user_id'       => $user->id,
            'phone'         => $user->phone,
            'vehicle_type'  => 'motor',
            'vehicle_plate' => 'L ' . rand(1000, 9999) . ' CC',
            'is_verified'   => $isVerified,
            'is_active'     => $isActive,
            'work_status'   => $isActive ? Courier::STATUS_ONLINE : Courier::STATUS_OFFLINE,
            'latitude'      => -7.2575,
            'longitude'     => 112.7521,
        ]);

        return [$user, $courier];
    }

    private function createOrderWithShipment(?User $customer = null, string $status = 'pending', ?Courier $courier = null): array
    {
        $customer ??= User::create([
            'name'     => 'Customer ' . uniqid(),
            'email'    => 'cust_' . uniqid() . '@example.com',
            'phone'    => '0813' . rand(10000000, 99999999),
            'role'     => 'customer',
            'password' => Hash::make('password123'),
        ]);

        $num = 'SHP-' . date('Ymd') . '-' . strtoupper(substr(uniqid(), -6));
        $trk = 'CC-' . strtoupper(substr(uniqid(), -8));

        $shipment = Shipment::create([
            'shipment_number'  => $num,
            'tracking_number'  => $trk,
            'user_id'          => $customer->id,
            'customer_name'    => $customer->name,
            'customer_phone'   => $customer->phone,
            'sender_name'      => 'Pengirim',
            'sender_phone'     => $customer->phone,
            'sender_address'   => 'Jl. Darmo No. 1',
            'receiver_name'    => 'Penerima',
            'receiver_phone'   => '081299990000',
            'receiver_address' => 'Jl. Ahmad Yani No. 2',
            'status'           => $status === 'pending' ? 'confirmed' : $status,
            'shipping_cost'    => 20000,
            'total_cost'       => 20000,
        ]);

        $order = Order::where('order_number', $shipment->shipment_number)->first();
        if ($order) {
            $order->update([
                'courier_id'        => $courier?->id,
                'pickup_latitude'   => -7.2890,
                'pickup_longitude'  => 112.7340,
                'delivery_latitude' => -7.3100,
                'delivery_longitude' => 112.7350,
                'package_description' => 'Dokumen',
                'package_weight'    => 1.5,
                'vehicle'           => 'motor',
                'price'             => 20000,
                'status'            => $status,
            ]);
        } else {
            $order = Order::create([
                'order_number'        => $num,
                'courier_id'          => $courier?->id,
                'customer_name'       => $customer->name,
                'customer_phone'      => $customer->phone,
                'pickup_address'      => 'Jl. Darmo No. 1',
                'pickup_latitude'     => -7.2890,
                'pickup_longitude'    => 112.7340,
                'delivery_address'    => 'Jl. Ahmad Yani No. 2',
                'delivery_latitude'   => -7.3100,
                'delivery_longitude'  => 112.7350,
                'package_description' => 'Dokumen',
                'package_weight'      => 1.5,
                'vehicle'             => 'motor',
                'price'               => 20000,
                'status'              => $status,
            ]);
        }

        return [$customer, $shipment, $order];
    }

    private function createTimelineLog(Shipment $shipment, string $status, string $createdAt): void
    {
        $log = $shipment->logs()->create([
            'status'      => $status,
            'location'    => 'Lokasi pengiriman',
            'description' => "Status: {$status}",
        ]);

        $log->forceFill(['created_at' => $createdAt])->save();
    }

    public function test_timeline_includes_proof_metadata_for_picked_up_and_delivered(): void
    {
        [$customer, $shipment, $order] = $this->createOrderWithShipment(status: 'delivered');

        $pickupAt = now()->subHours(2)->startOfSecond();
        $deliveredAt = now()->subHour()->startOfSecond();

        $order->update([
            'pickup_photo'   => 'orders/pickup/a.jpg',
            'picked_up_at'   => $pickupAt,
            'delivery_photo' => 'orders/delivery/b.jpg',
            'delivered_at'   => $deliveredAt,
        ]);

        // Shipment::logs() defaults to latest(), so later log timestamps appear first.
        $this->createTimelineLog($shipment, 'delivered', $pickupAt->toDateTimeString());
        $this->createTimelineLog($shipment, 'picked_up', $deliveredAt->toDateTimeString());

        $data = app(TrackingService::class)->getTrackingData($shipment->tracking_number, $customer);
        $timeline = $data['timeline'];

        $this->assertSame('picked_up', $timeline[0]['status']);
        $this->assertSame('pickup_proof', $timeline[0]['photo_type']);
        $this->assertSame(url('storage/orders/pickup/a.jpg'), $timeline[0]['photo_url']);
        $this->assertNotNull($timeline[0]['photo_taken_at']);
        $this->assertSame($pickupAt->toIso8601String(), $timeline[0]['photo_taken_at']);

        $this->assertSame('delivered', $timeline[1]['status']);
        $this->assertSame('delivery_proof', $timeline[1]['photo_type']);
        $this->assertSame(url('storage/orders/delivery/b.jpg'), $timeline[1]['photo_url']);
        $this->assertNotNull($timeline[1]['photo_taken_at']);
        $this->assertSame($deliveredAt->toIso8601String(), $timeline[1]['photo_taken_at']);
    }

    public function test_timeline_includes_only_own_order_proof(): void
    {
        [, $courier] = $this->createCourier(suffix: 'PHOTO');
        [$customerA, $shipmentA, $orderA] = $this->createOrderWithShipment(status: 'picked_up', courier: $courier);
        [$customerB, $shipmentB, $orderB] = $this->createOrderWithShipment(status: 'picked_up', courier: $courier);

        $pickupAtA = now()->subHours(3)->startOfSecond();
        $pickupAtB = now()->subHours(2)->startOfSecond();

        $orderA->update([
            'pickup_photo' => 'orders/pickup/a.jpg',
            'picked_up_at' => $pickupAtA,
        ]);
        $orderB->update([
            'pickup_photo' => 'orders/pickup/b.jpg',
            'picked_up_at' => $pickupAtB,
        ]);

        $this->createTimelineLog($shipmentA, 'picked_up', $pickupAtA->toDateTimeString());
        $this->createTimelineLog($shipmentB, 'picked_up', $pickupAtB->toDateTimeString());

        $tracking = app(TrackingService::class);
        $timelineA = $tracking->getTrackingData($shipmentA->tracking_number, $customerA)['timeline'];
        $timelineB = $tracking->getTrackingData($shipmentB->tracking_number, $customerB)['timeline'];

        $this->assertSame(url('storage/orders/pickup/a.jpg'), $timelineA[0]['photo_url']);
        $this->assertSame(url('storage/orders/pickup/b.jpg'), $timelineB[0]['photo_url']);

        $photoUrlsA = array_column($timelineA, 'photo_url');
        $photoUrlsB = array_column($timelineB, 'photo_url');

        $this->assertNotContains(url('storage/orders/pickup/b.jpg'), $photoUrlsA);
        $this->assertNotContains(url('storage/orders/pickup/a.jpg'), $photoUrlsB);
    }

    public function test_tracking_reveals_proof_metadata_only_to_authorized_viewers(): void
    {
        [$customer, $shipment, $order] = $this->createOrderWithShipment(status: 'picked_up');
        $pickupAt = now()->subHour()->startOfSecond();

        $order->update([
            'pickup_photo' => 'orders/pickup/proof.jpg',
            'picked_up_at' => $pickupAt,
        ]);
        $this->createTimelineLog($shipment, 'picked_up', $pickupAt->toDateTimeString());

        $url = "/api/shipments/{$shipment->tracking_number}/tracking";

        $guestTimeline = $this->getJson($url)->assertOk()->json('data.timeline');
        $this->assertArrayNotHasKey('photo_url', $guestTimeline[0]);
        $this->assertArrayNotHasKey('photo_type', $guestTimeline[0]);
        $this->assertArrayNotHasKey('photo_taken_at', $guestTimeline[0]);

        $outsider = User::create([
            'name'     => 'Outsider ' . uniqid(),
            'email'    => 'outsider_' . uniqid() . '@example.com',
            'phone'    => '0814' . rand(10000000, 99999999),
            'role'     => 'customer',
            'password' => Hash::make('password123'),
        ]);

        Sanctum::actingAs($outsider);
        $outsiderTimeline = $this->getJson($url)->assertOk()->json('data.timeline');
        $this->assertArrayNotHasKey('photo_url', $outsiderTimeline[0]);
        $this->assertArrayNotHasKey('photo_type', $outsiderTimeline[0]);
        $this->assertArrayNotHasKey('photo_taken_at', $outsiderTimeline[0]);

        Sanctum::actingAs($customer);
        $authorizedTimeline = $this->getJson($url)->assertOk()->json('data.timeline');
        $this->assertSame(url('storage/orders/pickup/proof.jpg'), $authorizedTimeline[0]['photo_url']);
        $this->assertSame('pickup_proof', $authorizedTimeline[0]['photo_type']);
        $this->assertSame($pickupAt->toIso8601String(), $authorizedTimeline[0]['photo_taken_at']);
    }

    public function test_delivered_without_photo_returns_422_and_keeps_status(): void
    {
        [$courierUser, $courier] = $this->createCourier(suffix: 'NOPHOTO');
        [, , $order] = $this->createOrderWithShipment(status: 'delivering', courier: $courier);

        Sanctum::actingAs($courierUser);

        $this->patchJson('/api/update-status-order', [
            'order_id' => $order->id,
            'status'   => 'delivered',
        ])
            ->assertStatus(422)
            ->assertJsonPath('error_code', 'delivery_proof_required');

        $this->assertNotSame('delivered', $order->fresh()->status);
    }

    public function test_delivered_rejects_non_image_photo(): void
    {
        [$courierUser, $courier] = $this->createCourier(suffix: 'BADPHOTO');
        [, , $order] = $this->createOrderWithShipment(status: 'delivering', courier: $courier);

        Sanctum::actingAs($courierUser);
        Storage::fake('public');

        $this->patchJson('/api/update-status-order', [
            'order_id' => $order->id,
            'status'   => 'delivered',
            'photo'    => UploadedFile::fake()->create('proof.txt', 10, 'text/plain'),
        ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['photo']);
    }

    public function test_delivered_rejects_oversized_proof(): void
    {
        [$courierUser, $courier] = $this->createCourier(suffix: 'BIGPHOTO');
        [, , $order] = $this->createOrderWithShipment(status: 'delivering', courier: $courier);

        Sanctum::actingAs($courierUser);
        Storage::fake('public');

        $this->patchJson('/api/update-status-order', [
            'order_id' => $order->id,
            'status'   => 'delivered',
            'photo'    => UploadedFile::fake()->image('huge.jpg', 100, 100)->size(5121),
        ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['photo']);

        $this->assertSame('delivering', $order->fresh()->status);
        $this->assertCount(0, Storage::disk('public')->allFiles());
    }

    public function test_courier_cannot_upload_proof_for_another_couriers_order(): void
    {
        [$courierAUser] = $this->createCourier(suffix: 'A');
        [, $courierB] = $this->createCourier(suffix: 'B');
        [, , $order] = $this->createOrderWithShipment(status: 'delivering', courier: $courierB);

        Sanctum::actingAs($courierAUser);
        Storage::fake('public');

        $this->patchJson('/api/update-status-order', [
            'order_id' => $order->id,
            'status'   => 'delivered',
            'photo'    => UploadedFile::fake()->image('proof.jpg', 100, 100),
        ])->assertStatus(403);

        $this->assertSame('delivering', $order->fresh()->status);
        $this->assertCount(0, Storage::disk('public')->allFiles());
    }

    public function test_delivered_with_valid_photo_stores_file_and_completes(): void
    {
        [$courierUser, $courier] = $this->createCourier(suffix: 'GOODPHOTO');
        [, , $order] = $this->createOrderWithShipment(status: 'delivering', courier: $courier);

        Sanctum::actingAs($courierUser);
        Storage::fake('public');

        $this->patchJson('/api/update-status-order', [
            'order_id' => $order->id,
            'status'   => 'delivered',
            'photo'    => UploadedFile::fake()->image('proof.jpg', 100, 100),
        ])->assertOk();

        $fresh = $order->fresh();
        $this->assertSame('delivered', $fresh->status);
        Storage::disk('public')->assertExists($fresh->delivery_photo);
    }

    public function test_picked_up_retry_keeps_first_photo(): void
    {
        [$courierUser, $courier] = $this->createCourier(suffix: 'RETRY');
        [, , $order] = $this->createOrderWithShipment(status: 'picking_up', courier: $courier);

        Sanctum::actingAs($courierUser);
        Storage::fake('public');

        $this->patchJson('/api/update-status-order', [
            'order_id' => $order->id,
            'status'   => 'picked_up',
            'photo'    => UploadedFile::fake()->image('a.jpg', 100, 100),
        ])->assertOk();

        $firstPhoto = $order->fresh()->pickup_photo;
        $this->assertNotNull($firstPhoto);

        $this->patchJson('/api/update-status-order', [
            'order_id' => $order->id,
            'status'   => 'picked_up',
            'photo'    => UploadedFile::fake()->image('b.jpg', 100, 100),
        ])->assertOk();

        $fresh = $order->fresh();
        $this->assertSame($firstPhoto, $fresh->pickup_photo);
        $this->assertCount(1, Storage::disk('public')->files('orders/pickup'));
    }

    public function test_whitespace_only_stored_proof_does_not_satisfy_delivery_gate(): void
    {
        [$courierUser, $courier] = $this->createCourier(suffix: 'BLANKPROOF');
        [, , $order] = $this->createOrderWithShipment(status: 'delivering', courier: $courier);
        $order->update(['delivery_photo' => '   ']);

        Sanctum::actingAs($courierUser);

        $this->patchJson('/api/update-status-order', [
            'order_id' => $order->id,
            'status'   => 'delivered',
        ])
            ->assertStatus(422)
            ->assertJsonPath('error_code', 'delivery_proof_required');

        $this->assertNotSame('delivered', $order->fresh()->status);
    }

    public function test_later_db_failure_after_storage_removes_stored_file(): void
    {
        [$courierUser, $courier] = $this->createCourier(suffix: 'DBFAIL');
        [, , $order] = $this->createOrderWithShipment(status: 'delivering', courier: $courier);

        Sanctum::actingAs($courierUser);
        Storage::fake('public');

        $this->mock(TrackingService::class, function ($mock): void {
            $mock->shouldReceive('createStatusHistory')
                ->andThrow(new \RuntimeException('simulated db failure'));
        });

        $this->patchJson('/api/update-status-order', [
            'order_id' => $order->id,
            'status'   => 'delivered',
            'photo'    => UploadedFile::fake()->image('proof.jpg', 100, 100),
        ])->assertStatus(500);

        $fresh = $order->fresh();
        $this->assertNotSame('delivered', $fresh->status);
        $this->assertNull($fresh->delivery_photo);
        $this->assertCount(0, Storage::disk('public')->files('orders/delivery'));
    }
}
