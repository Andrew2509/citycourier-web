<?php

namespace Tests\Feature;

use App\Models\Courier;
use App\Models\CourierReview;
use App\Models\Order;
use App\Models\Shipment;
use App\Models\ShipmentLog;
use App\Models\User;
use App\Models\Wallet;
use App\Models\Withdrawal;
use App\Modules\Earnings\Models\CourierEarning;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class CityCourierEnhancementsTest extends TestCase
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
            'courier_earnings',
            'payout_transactions',
            'withdrawals',
            'wallet_transactions',
            'wallet_balances',
            'wallets',
            'shipment_logs',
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

        Schema::create('wallets', function ($table) {
            $table->id();
            $table->foreignId('user_id')->nullable();
            $table->foreignId('courier_id')->nullable()->unique();
            $table->string('wallet_type')->default('courier');
            $table->string('status')->default('active');
            $table->decimal('available_balance', 15, 2)->default(0);
            $table->decimal('pending_balance', 15, 2)->default(0);
            $table->bigInteger('reserved_balance')->default(0);
            $table->string('currency', 10)->default('IDR');
            $table->timestamps();
        });

        Schema::create('wallet_balances', function ($table) {
            $table->id();
            $table->foreignId('wallet_id')->unique();
            $table->bigInteger('available_balance')->default(0);
            $table->bigInteger('pending_balance')->default(0);
            $table->bigInteger('reserved_balance')->default(0);
            $table->timestamps();
        });

        Schema::create('courier_earnings', function ($table) {
            $table->id();
            $table->string('reference')->unique();
            $table->foreignId('courier_id');
            $table->foreignId('wallet_id')->nullable();
            $table->foreignId('order_id')->unique();
            $table->foreignId('shipment_id')->nullable();
            $table->bigInteger('gross_amount');
            $table->decimal('commission_rate', 5, 2)->default(10.0);
            $table->bigInteger('commission_amount');
            $table->bigInteger('net_amount');
            $table->string('status')->default('available');
            $table->foreignId('payout_transaction_id')->nullable();
            $table->string('mode')->default('sandbox');
            $table->timestamp('earned_at')->nullable();
            $table->timestamp('available_at')->nullable();
            $table->timestamp('released_at')->nullable();
            $table->timestamp('paid_at')->nullable();
            $table->json('metadata')->nullable();
            $table->timestamps();
        });

        Schema::create('payout_transactions', function ($table) {
            $table->id();
            $table->string('reference')->unique();
            $table->foreignId('courier_id')->nullable();
            $table->foreignId('user_id')->nullable();
            $table->foreignId('wallet_id')->nullable();
            $table->unsignedBigInteger('legacy_withdrawal_id')->nullable();
            $table->string('channel_code')->default('ID_BCA');
            $table->string('channel_name')->default('Bank BCA');
            $table->string('account_number_masked')->default('****1234');
            $table->bigInteger('amount')->default(0);
            $table->bigInteger('fee')->default(0);
            $table->bigInteger('net_amount')->default(0);
            $table->string('status')->default('pending');
            $table->string('provider')->default('mock');
            $table->string('mode')->default('sandbox');
            $table->text('failure_reason')->nullable();
            $table->timestamps();
        });

        Schema::create('withdrawals', function ($table) {
            $table->id();
            $table->foreignId('courier_id');
            $table->foreignId('wallet_id')->nullable();
            $table->string('provider')->default('dana');
            $table->string('bank_name')->default('DANA');
            $table->string('account_number')->nullable();
            $table->string('account_name')->nullable();
            $table->decimal('amount', 15, 2)->default(0);
            $table->decimal('fee', 15, 2)->default(0);
            $table->decimal('net_amount', 15, 2)->default(0);
            $table->string('status')->default('pending');
            $table->string('reference')->nullable();
            $table->text('failure_reason')->nullable();
            $table->timestamps();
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

    private function makeCustomer(string $name = 'Andi Pratama', ?string $phone = '081234567890'): User
    {
        return User::create([
            'name' => $name,
            'email' => fake()->unique()->safeEmail(),
            'password' => Hash::make('secret'),
            'phone' => $phone,
            'role' => 'customer',
        ]);
    }

    private function makeCourier(string $name = 'Kurir Rizky'): Courier
    {
        $user = User::create([
            'name' => $name,
            'email' => fake()->unique()->safeEmail(),
            'password' => Hash::make('secret'),
            'phone' => '081299990000',
            'role' => 'courier',
        ]);

        return Courier::create([
            'user_id' => $user->id,
            'phone' => '081299990000',
            'vehicle_type' => 'motor',
            'vehicle_brand' => 'Honda',
            'vehicle_model' => 'Vario',
            'vehicle_plate' => 'L 1234 AB',
            'is_verified' => true,
            'is_active' => true,
            'work_status' => 'online',
        ]);
    }

    private function baseShipmentPayload(array $overrides = []): array
    {
        return array_merge([
            'sender_phone' => '081234567890',
            'sender_address' => 'Jl. Darmo No. 10, Surabaya',
            'receiver_name' => 'Siti Rahma',
            'receiver_phone' => '081277778888',
            'receiver_address' => 'Jl. Ahmad Yani No. 25, Sidoarjo',
            'package_description' => 'Dokumen Penting',
            'package_weight' => 1.5,
            'courier_code' => 'motor',
            'courier_name' => 'Motor',
            'courier_service' => 'Instant',
            'shipping_cost' => 20000,
            'total_cost' => 20000,
            'payment_method' => 'COD',
        ], $overrides);
    }

    // ════════════════════════════════════════════════════════════════
    // A. PENGUJIAN IDENTITAS PENGIRIM (5 SKENARIO)
    // ════════════════════════════════════════════════════════════════

    public function test_sender_identity_defaults_pickup_contact_to_account_owner_when_empty(): void
    {
        $andi = $this->makeCustomer('Andi');
        Sanctum::actingAs($andi);

        $res = $this->postJson('/api/shipments', $this->baseShipmentPayload([
            'pickup_contact_name' => '',
        ]))->assertCreated();

        $res->assertJsonPath('data.customer_name', 'Andi');
        $res->assertJsonPath('data.pickup_contact_name', 'Andi');
        $res->assertJsonPath('data.sender_name', 'Andi');

        $order = Order::where('order_number', $res->json('data.shipment_number'))->first();
        $this->assertNotNull($order);
        $this->assertSame('Andi', $order->customer_name);
        $this->assertSame('Andi', $order->pickup_contact_name);
    }

    public function test_sender_identity_separates_account_owner_and_different_pickup_contact_without_mutating_user(): void
    {
        $andi = $this->makeCustomer('Andi');
        $courier = $this->makeCourier();
        Sanctum::actingAs($andi);

        $res = $this->postJson('/api/shipments', $this->baseShipmentPayload([
            'customer_name' => 'Budi', // Meskipun client mengirim nama lain, backend harus memakai nama akun login
            'pickup_contact_name' => 'Budi',
            'sender_name' => 'Budi',
        ]))->assertCreated();

        $res->assertJsonPath('data.customer_name', 'Andi');
        $res->assertJsonPath('data.pickup_contact_name', 'Budi');
        $res->assertJsonPath('data.sender_name', 'Budi');

        // Nama pemilik akun tidak berubah
        $andi->refresh();
        $this->assertSame('Andi', $andi->name);

        // Konsisten pada riwayat Customer
        $history = $this->getJson('/api/shipments')->assertOk();
        $history->assertJsonPath('data.data.0.customer_name', 'Andi');
        $history->assertJsonPath('data.data.0.pickup_contact_name', 'Budi');

        // Konsisten pada detail & riwayat Courier
        $order = Order::where('order_number', $res->json('data.shipment_number'))->firstOrFail();
        $order->update(['courier_id' => $courier->id, 'status' => 'assigned']);

        Sanctum::actingAs($courier->user);
        $courierList = $this->getJson('/api/orders')->assertOk();
        $courierList->assertJsonPath('data.data.0.customer_name', 'Andi');
        $courierList->assertJsonPath('data.data.0.pickup_contact_name', 'Budi');
        $courierList->assertJsonPath('data.data.0.sender_name', 'Budi');

        $courierDetail = $this->getJson('/api/orders/'.$order->id)->assertOk();
        $courierDetail->assertJsonPath('data.customer_name', 'Andi');
        $courierDetail->assertJsonPath('data.pickup_contact_name', 'Budi');
    }

    // ════════════════════════════════════════════════════════════════
    // B. PENGUJIAN HISTORY CUSTOMER & COURIER
    // ════════════════════════════════════════════════════════════════

    public function test_customer_and_courier_histories_are_strictly_scoped_and_filterable(): void
    {
        $andi = $this->makeCustomer('Andi', null);
        $otherCustomer = $this->makeCustomer('Rina', null);
        $courierA = $this->makeCourier('Kurir A');
        $courierB = $this->makeCourier('Kurir B');

        $shipAndiDelivered = Shipment::create([
            'user_id' => $andi->id,
            'customer_name' => 'Andi',
            'customer_phone' => '0811111111',
            'sender_name' => 'Budi',
            'pickup_contact_name' => 'Budi',
            'sender_phone' => '0811111111',
            'sender_address' => 'Jl. A',
            'receiver_name' => 'Tono',
            'receiver_phone' => '0822222222',
            'receiver_address' => 'Jl. B',
            'package_weight' => 2,
            'shipping_cost' => 30000,
            'total_cost' => 30000,
            'status' => 'delivered',
            'vehicle' => 'motor',
        ]);

        $shipAndiCancelled = Shipment::create([
            'user_id' => $andi->id,
            'customer_name' => 'Andi',
            'customer_phone' => '0811111111',
            'sender_name' => 'Andi',
            'pickup_contact_name' => 'Andi',
            'sender_phone' => '0811111111',
            'sender_address' => 'Jl. A',
            'receiver_name' => 'Tini',
            'receiver_phone' => '0822222223',
            'receiver_address' => 'Jl. C',
            'package_weight' => 1,
            'shipping_cost' => 15000,
            'total_cost' => 15000,
            'status' => 'cancelled',
            'vehicle' => 'motor',
        ]);

        // Pesanan milik customer lain tidak boleh muncul di history Andi
        Shipment::create([
            'user_id' => $otherCustomer->id,
            'customer_name' => 'Rina',
            'customer_phone' => '0899999999',
            'sender_name' => 'Rina',
            'pickup_contact_name' => 'Rina',
            'sender_phone' => '0899999999',
            'sender_address' => 'Jl. X',
            'receiver_name' => 'Yanti',
            'receiver_phone' => '0888888888',
            'receiver_address' => 'Jl. Y',
            'package_weight' => 1,
            'shipping_cost' => 12000,
            'total_cost' => 12000,
            'status' => 'delivered',
            'vehicle' => 'motor',
        ]);

        $orderA = Order::create([
            'order_number' => $shipAndiDelivered->shipment_number,
            'courier_id' => $courierA->id,
            'customer_name' => 'Andi',
            'pickup_contact_name' => 'Budi',
            'customer_phone' => '0811111111',
            'pickup_address' => 'Jl. A',
            'delivery_address' => 'Jl. B',
            'price' => 30000,
            'status' => 'delivered',
            'delivered_at' => Carbon::now('Asia/Jakarta'),
        ]);

        $orderB = Order::create([
            'order_number' => 'SHP-OTHER-COURIER',
            'courier_id' => $courierB->id,
            'customer_name' => 'Rina',
            'pickup_contact_name' => 'Rina',
            'customer_phone' => '0899999999',
            'pickup_address' => 'Jl. X',
            'delivery_address' => 'Jl. Y',
            'price' => 25000,
            'status' => 'delivered',
            'delivered_at' => Carbon::now('Asia/Jakarta'),
        ]);

        ShipmentLog::create([
            'shipment_id' => $shipAndiDelivered->id,
            'courier_id' => $courierA->id,
            'status' => 'delivered',
            'location' => 'Lokasi Penerima',
            'description' => 'Paket diterima',
        ]);

        // 1. Customer hanya menerima pesanannya sendiri & filter status bekerja
        Sanctum::actingAs($andi);
        $all = $this->getJson('/api/shipments')->assertOk();
        $this->assertCount(2, $all->json('data.data'));

        $onlyCancelled = $this->getJson('/api/shipments?status=cancelled')->assertOk();
        $this->assertCount(1, $onlyCancelled->json('data.data'));
        $onlyCancelled->assertJsonPath('data.data.0.id', $shipAndiCancelled->id);

        // 2. Courier A hanya melihat order miliknya & diblokir mengakses order Courier B
        Sanctum::actingAs($courierA->user);
        $courierOrders = $this->getJson('/api/orders')->assertOk();
        $this->assertCount(1, $courierOrders->json('data.data'));
        $courierOrders->assertJsonPath('data.data.0.id', $orderA->id);
        $courierOrders->assertJsonPath('data.data.0.courier_earning', 27000);
        $this->assertCount(1, $courierOrders->json('data.data.0.timeline'));

        $this->getJson('/api/orders/'.$orderB->id)->assertForbidden();
    }

    // ════════════════════════════════════════════════════════════════
    // C. PENGUJIAN LAPORAN PENDAPATAN COURIER
    // ════════════════════════════════════════════════════════════════

    public function test_courier_earnings_report_calculates_accurately_excludes_cancelled_and_preserves_after_withdrawal(): void
    {
        $courier = $this->makeCourier('Kurir Pendapatan');
        $otherCourier = $this->makeCourier('Kurir Lain');
        $wallet = Wallet::create([
            'user_id' => $courier->user_id,
            'courier_id' => $courier->id,
            'wallet_type' => 'courier',
            'status' => 'active',
            'available_balance' => 35000,
            'pending_balance' => 0,
            'reserved_balance' => 10000,
            'currency' => 'IDR',
        ]);

        $now = Carbon::now('Asia/Jakarta');

        // Order selesai hari ini: gross 50.000 -> komisi 5.000 -> net 45.000
        $deliveredToday = Order::create([
            'order_number' => 'SHP-TODAY-01',
            'courier_id' => $courier->id,
            'customer_name' => 'Andi',
            'customer_phone' => '0811',
            'pickup_address' => 'A',
            'delivery_address' => 'B',
            'price' => 50000,
            'status' => 'delivered',
            'delivered_at' => $now->copy()->subMinutes(10),
        ]);

        CourierEarning::create([
            'reference' => 'ERN-TODAY-01',
            'courier_id' => $courier->id,
            'wallet_id' => $wallet->id,
            'order_id' => $deliveredToday->id,
            'gross_amount' => 50000,
            'commission_rate' => 10.0,
            'commission_amount' => 5000,
            'net_amount' => 45000,
            'status' => 'available',
            'earned_at' => $now->copy()->subMinutes(10),
        ]);

        // Order dibatalkan: TIDAK boleh dihitung sebagai pendapatan
        Order::create([
            'order_number' => 'SHP-CANCEL-01',
            'courier_id' => $courier->id,
            'customer_name' => 'Budi',
            'customer_phone' => '0812',
            'pickup_address' => 'A',
            'delivery_address' => 'B',
            'price' => 100000,
            'status' => 'cancelled',
            'cancelled_at' => $now->copy()->subMinutes(5),
        ]);

        // Order selesai milik kurir lain: TIDAK boleh bocor
        Order::create([
            'order_number' => 'SHP-OTHER-01',
            'courier_id' => $otherCourier->id,
            'customer_name' => 'Cici',
            'customer_phone' => '0813',
            'pickup_address' => 'A',
            'delivery_address' => 'B',
            'price' => 999000,
            'status' => 'delivered',
            'delivered_at' => $now->copy()->subMinutes(2),
        ]);

        // Penarikan saldo berhasil (Rp 10.000): tidak boleh menghapus total pendapatan
        Withdrawal::create([
            'courier_id' => $courier->id,
            'wallet_id' => $wallet->id,
            'provider' => 'dana',
            'bank_name' => 'DANA',
            'account_number' => '0812****0000',
            'amount' => 10000,
            'fee' => 0,
            'net_amount' => 10000,
            'status' => 'completed',
            'reference' => 'WD-TEST-1',
        ]);

        Sanctum::actingAs($courier->user);

        $res = $this->getJson('/api/v1/courier/wallet/earnings-report?period=today')->assertOk();
        $res->assertJsonPath('data.summary.total_gross_earnings', 50000);
        $res->assertJsonPath('data.summary.total_commission', 5000);
        $res->assertJsonPath('data.summary.total_net_earnings', 45000);
        $res->assertJsonPath('data.summary.today_earnings', 45000);
        $res->assertJsonPath('data.summary.completed_orders_count', 1);
        $res->assertJsonPath('data.summary.earning_orders_count', 1);
        $res->assertJsonPath('data.wallet.available_balance', 35000);
        $res->assertJsonPath('data.wallet.processing_withdrawal_balance', 10000);
        $res->assertJsonPath('data.wallet.total_withdrawn', 10000);
        $res->assertJsonPath('data.has_chart_data', true);
        $this->assertCount(1, $res->json('data.earnings_history'));
        $this->assertCount(1, $res->json('data.withdrawals_history'));

        // Cek rentang custom di masa lalu yang tidak punya data -> has_chart_data harus false
        $emptyRes = $this->getJson('/api/v1/courier/wallet/earnings-report?period=custom&start_date=2025-01-01&end_date=2025-01-05')->assertOk();
        $emptyRes->assertJsonPath('data.summary.period_net_earnings', 0);
        $emptyRes->assertJsonPath('data.has_chart_data', false);
        $this->assertCount(0, $emptyRes->json('data.earnings_history'));
    }

    public function test_courier_earnings_report_supports_yearly_calendar_days_and_enriched_order_details(): void
    {
        $courier = $this->makeCourier('Kurir Tahunan');
        $wallet = Wallet::create([
            'user_id' => $courier->user_id,
            'courier_id' => $courier->id,
            'wallet_type' => 'courier',
            'status' => 'active',
            'available_balance' => 63000,
            'pending_balance' => 0,
            'reserved_balance' => 0,
            'currency' => 'IDR',
        ]);

        $now = Carbon::now('Asia/Jakarta');
        $yesterday = $now->copy()->subDay();

        $orderToday = Order::create([
            'order_number' => 'CC-DETAIL-01',
            'courier_id' => $courier->id,
            'customer_name' => 'Daniel Pratama',
            'pickup_contact_name' => 'Daniel Pratama',
            'customer_phone' => '0811111111',
            'pickup_address' => 'Jl. Ngagel Jaya No. 45, Surabaya',
            'delivery_address' => 'Jl. Bratang Gede No. 27, Surabaya',
            'price' => 20000,
            'status' => 'delivered',
            'delivered_at' => $now->copy()->subMinutes(15),
        ]);

        CourierEarning::create([
            'reference' => 'TRX-DETAIL-01',
            'courier_id' => $courier->id,
            'wallet_id' => $wallet->id,
            'order_id' => $orderToday->id,
            'gross_amount' => 20000,
            'commission_rate' => 10.0,
            'commission_amount' => 2000,
            'net_amount' => 18000,
            'status' => 'available',
            'earned_at' => $now->copy()->subMinutes(15),
        ]);

        if ($yesterday->year === $now->year) {
            $orderYesterday = Order::create([
                'order_number' => 'CC-DETAIL-02',
                'courier_id' => $courier->id,
                'customer_name' => 'Siti Aminah',
                'customer_phone' => '0822222222',
                'pickup_address' => 'Jl. Dharmahusada No. 10',
                'delivery_address' => 'Jl. Gubeng No. 5',
                'price' => 10000,
                'status' => 'delivered',
                'delivered_at' => $yesterday,
            ]);

            CourierEarning::create([
                'reference' => 'TRX-DETAIL-02',
                'courier_id' => $courier->id,
                'wallet_id' => $wallet->id,
                'order_id' => $orderYesterday->id,
                'gross_amount' => 10000,
                'commission_rate' => 10.0,
                'commission_amount' => 1000,
                'net_amount' => 9000,
                'status' => 'available',
                'earned_at' => $yesterday,
            ]);
        }

        Sanctum::actingAs($courier->user);

        // 1. Period = today: hourly chart (24 slots), enriched detail, & yesterday comparison
        $todayRes = $this->getJson('/api/v1/courier/wallet/earnings-report?period=today')->assertOk();
        $todayRes->assertJsonPath('data.period.type', 'today');
        $this->assertCount(24, $todayRes->json('data.chart'));
        $todayRes->assertJsonPath('data.earnings_history.0.sender_name', 'Daniel Pratama');
        $todayRes->assertJsonPath('data.earnings_history.0.pickup_address', 'Jl. Ngagel Jaya No. 45, Surabaya');
        $todayRes->assertJsonPath('data.earnings_history.0.delivery_address', 'Jl. Bratang Gede No. 27, Surabaya');
        $todayRes->assertJsonPath('data.earnings_history.0.gross_amount', 20000);
        $todayRes->assertJsonPath('data.earnings_history.0.commission_amount', 2000);
        $todayRes->assertJsonPath('data.earnings_history.0.net_amount', 18000);
        $todayRes->assertJsonPath('data.calendar_days.'.$now->toDateString().'.net_amount', 18000);

        if ($yesterday->year === $now->year) {
            $todayRes->assertJsonPath('data.summary.comparison_percent', 100);
            $todayRes->assertJsonPath('data.summary.comparison_label', 'dari kemarin');
        }

        // 2. Period = month: daily chart per date in month
        $monthRes = $this->getJson('/api/v1/courier/wallet/earnings-report?period=month')->assertOk();
        $this->assertCount($now->daysInMonth, $monthRes->json('data.chart'));

        // 3. Period = year: 12 monthly buckets & monthly_breakdown
        $yearRes = $this->getJson('/api/v1/courier/wallet/earnings-report?period=year')->assertOk();
        $yearRes->assertJsonPath('data.period.type', 'year');
        $this->assertCount(12, $yearRes->json('data.chart'));
        $this->assertNotEmpty($yearRes->json('data.monthly_breakdown'));
    }

    // ════════════════════════════════════════════════════════════════
    // D. PENGUJIAN REVIEW DAN RATING COURIER (7 SKENARIO)
    // ════════════════════════════════════════════════════════════════

    public function test_review_lifecycle_validation_uniqueness_authorization_and_average_rating(): void
    {
        $customer = $this->makeCustomer('Andi Wijaya');
        $otherCustomer = $this->makeCustomer('Sinta Dewi');
        $courier = $this->makeCourier('Kurir Joko');
        $otherCourier = $this->makeCourier('Kurir Lain');

        $inProgressShipment = Shipment::create([
            'user_id' => $customer->id,
            'customer_name' => $customer->name,
            'customer_phone' => $customer->phone,
            'sender_name' => $customer->name,
            'pickup_contact_name' => $customer->name,
            'sender_phone' => $customer->phone,
            'sender_address' => 'Jl. A',
            'receiver_name' => 'Budi',
            'receiver_phone' => '0822',
            'receiver_address' => 'Jl. B',
            'package_weight' => 1,
            'shipping_cost' => 15000,
            'total_cost' => 15000,
            'status' => 'delivering',
        ]);
        Order::create([
            'order_number' => $inProgressShipment->shipment_number,
            'courier_id' => $courier->id,
            'customer_name' => $customer->name,
            'customer_phone' => $customer->phone,
            'pickup_address' => 'Jl. A',
            'delivery_address' => 'Jl. B',
            'price' => 15000,
            'status' => 'delivering',
        ]);

        $completedShipment1 = Shipment::create([
            'user_id' => $customer->id,
            'customer_name' => $customer->name,
            'customer_phone' => $customer->phone,
            'sender_name' => $customer->name,
            'pickup_contact_name' => $customer->name,
            'sender_phone' => $customer->phone,
            'sender_address' => 'Jl. A',
            'receiver_name' => 'Budi',
            'receiver_phone' => '0822',
            'receiver_address' => 'Jl. B',
            'package_weight' => 1,
            'shipping_cost' => 20000,
            'total_cost' => 20000,
            'status' => 'delivered',
        ]);
        Order::create([
            'order_number' => $completedShipment1->shipment_number,
            'courier_id' => $courier->id,
            'customer_name' => $customer->name,
            'customer_phone' => $customer->phone,
            'pickup_address' => 'Jl. A',
            'delivery_address' => 'Jl. B',
            'price' => 20000,
            'status' => 'delivered',
            'delivered_at' => now(),
        ]);

        $completedShipment2 = Shipment::create([
            'user_id' => $customer->id,
            'customer_name' => $customer->name,
            'customer_phone' => $customer->phone,
            'sender_name' => $customer->name,
            'pickup_contact_name' => $customer->name,
            'sender_phone' => $customer->phone,
            'sender_address' => 'Jl. A',
            'receiver_name' => 'Dina',
            'receiver_phone' => '0823',
            'receiver_address' => 'Jl. C',
            'package_weight' => 1,
            'shipping_cost' => 25000,
            'total_cost' => 25000,
            'status' => 'delivered',
        ]);
        Order::create([
            'order_number' => $completedShipment2->shipment_number,
            'courier_id' => $courier->id,
            'customer_name' => $customer->name,
            'customer_phone' => $customer->phone,
            'pickup_address' => 'Jl. A',
            'delivery_address' => 'Jl. C',
            'price' => 25000,
            'status' => 'delivered',
            'delivered_at' => now(),
        ]);

        // 1. Pesanan belum selesai -> review ditolak 422
        Sanctum::actingAs($customer);
        $this->postJson('/api/shipments/'.$inProgressShipment->id.'/review', [
            'rating' => 5,
            'comment' => 'Belum sampai',
        ])->assertStatus(422)->assertJsonPath('error_code', 'order_not_completed');

        // 2. Validasi rating di luar 1–5 ditolak 422
        $this->postJson('/api/shipments/'.$completedShipment1->id.'/review', [
            'rating' => 6,
        ])->assertStatus(422);
        $this->postJson('/api/shipments/'.$completedShipment1->id.'/review', [
            'rating' => 0,
        ])->assertStatus(422);

        // 3. Customer lain tidak boleh mengulas pesanan milik Andi -> 403
        Sanctum::actingAs($otherCustomer);
        $this->postJson('/api/shipments/'.$completedShipment1->id.'/review', [
            'rating' => 1,
            'comment' => 'Spam',
        ])->assertForbidden();

        // 4. Customer pemilik berhasil kirim review pertama (5 bintang)
        Sanctum::actingAs($customer);
        $first = $this->postJson('/api/shipments/'.$completedShipment1->id.'/review', [
            'rating' => 5,
            'comment' => 'Kurir ramah dan sangat cepat!',
        ])->assertCreated();
        $first->assertJsonPath('data.courier_rating.rating_avg', 5);
        $first->assertJsonPath('data.courier_rating.rating_count', 1);

        // 5. Review duplikat untuk pesanan yang sama ditolak 409
        $this->postJson('/api/shipments/'.$completedShipment1->id.'/review', [
            'rating' => 2,
            'comment' => 'Coba kirim ulang',
        ])->assertStatus(409)->assertJsonPath('error_code', 'review_already_exists');

        // 6. Review kedua (4 bintang) memperbarui rata-rata menjadi 4.5
        $second = $this->postJson('/api/shipments/'.$completedShipment2->id.'/review', [
            'rating' => 4,
            'comment' => 'Bagus dan rapi.',
        ])->assertCreated();
        $second->assertJsonPath('data.courier_rating.rating_avg', 4.5);
        $second->assertJsonPath('data.courier_rating.rating_count', 2);

        // 7. Courier membuka halaman review miliknya
        Sanctum::actingAs($courier->user);
        $courierReviews = $this->getJson('/api/courier/reviews')->assertOk();
        $courierReviews->assertJsonPath('data.rating_avg', 4.5);
        $courierReviews->assertJsonPath('data.rating_count', 2);
        $courierReviews->assertJsonPath('data.distribution.5', 1);
        $courierReviews->assertJsonPath('data.distribution.4', 1);
        $courierReviews->assertJsonPath('data.distribution.1', 0);
        // Nama customer disamarkan secara aman ("Andi W.") dan tidak mengekspos nomor HP/email
        $courierReviews->assertJsonPath('data.items.0.customer_name', 'Andi W.');
        $this->assertArrayNotHasKey('customer_phone', $courierReviews->json('data.items.0'));

        // Profile kurir juga menampilkan rating aktual, bukan 4.8 statis
        $profile = $this->getJson('/api/courier/profile')->assertOk();
        $profile->assertJsonPath('data.stats.rating', '4.5');
        $profile->assertJsonPath('data.stats.total_ratings', 2);

        // 8. Courier lain tidak bisa mengakses review kurir ini (dan review miliknya sendiri kosong)
        Sanctum::actingAs($otherCourier->user);
        $this->getJson('/api/courier/reviews?courier_id='.$courier->id)->assertForbidden();
        $otherReviews = $this->getJson('/api/courier/reviews')->assertOk();
        $otherReviews->assertJsonPath('data.rating_count', 0);
        $otherReviews->assertJsonPath('data.rating_avg', null);
    }

    // ════════════════════════════════════════════════════════════════
    // E. PENGUJIAN TIMELINE STATUS, DEDUPLIKASI & KONSISTENSI CUSTOMER-COURIER
    // ════════════════════════════════════════════════════════════════

    public function test_timeline_deduplicates_repeated_delivering_and_assigns_accurate_states(): void
    {
        $customer = $this->makeCustomer('Andi Timeline');
        $courier = $this->makeCourier('Kurir Bima');

        Sanctum::actingAs($customer);
        $created = $this->postJson('/api/shipments', $this->baseShipmentPayload())->assertCreated();
        $shipment = Shipment::findOrFail($created->json('data.id'));
        $order = Order::where('order_number', $shipment->shipment_number)->firstOrFail();

        // Kurir menerima & menjalankan alur hingga delivering
        Sanctum::actingAs($courier->user);
        $this->patchJson('/api/update-status-order', [
            'order_id' => $order->id,
            'status' => 'assigned',
        ])->assertOk();
        $this->patchJson('/api/update-status-order', [
            'order_id' => $order->id,
            'status' => 'picking_up',
        ])->assertOk();
        $this->patchJson('/api/update-status-order', [
            'order_id' => $order->id,
            'status' => 'picked_up',
        ])->assertOk();
        $this->patchJson('/api/update-status-order', [
            'order_id' => $order->id,
            'status' => 'delivering',
            'latitude' => -7.2800,
            'longitude' => 112.7400,
        ])->assertOk();

        $firstDeliveringAt = $order->fresh()->delivering_at;

        // Simulasi panggilan ulang status 'delivering' (retry / refresh)
        $this->patchJson('/api/update-status-order', [
            'order_id' => $order->id,
            'status' => 'delivering',
            'latitude' => -7.2810,
            'longitude' => 112.7410,
        ])->assertOk();

        // Timestamp delivering_at awal tetap terjaga
        $this->assertEquals($firstDeliveringAt, $order->fresh()->delivering_at);

        // Simulasi data legacy di DB yang sempat menyimpan log 'delivering' duplikat 2x
        ShipmentLog::create([
            'shipment_id' => $shipment->id,
            'courier_id' => $courier->id,
            'status' => 'delivering',
            'location' => 'Segera Sampai',
            'description' => 'Kurir hampir sampai di lokasi penerima.',
        ]);

        // Pembaruan GPS tidak boleh menghasilkan event status baru
        $logsBeforeGps = ShipmentLog::where('shipment_id', $shipment->id)->count();
        $this->putJson('/api/courier/location', [
            'shipment_id' => $shipment->id,
            'latitude' => -7.2820,
            'longitude' => 112.7420,
        ])->assertOk();
        $this->assertSame($logsBeforeGps, ShipmentLog::where('shipment_id', $shipment->id)->count());

        // Cek endpoint Customer tracking: hanya 1 event 'delivering', status sebelumnya 'completed', terakhir 'active'
        Sanctum::actingAs($customer);
        $customerTracking = $this->getJson('/api/shipments/'.$shipment->tracking_number.'/tracking')->assertOk();
        $customerTimeline = $customerTracking->json('data.timeline');
        $deliveringEvents = array_values(array_filter($customerTimeline, fn ($e) => $e['status'] === 'delivering'));
        $this->assertCount(1, $deliveringEvents);
        $this->assertSame('active', $deliveringEvents[0]['timeline_state']);
        $this->assertSame('completed', $customerTimeline[0]['timeline_state']);

        // Cek endpoint Courier detail: sama-sama terdeduplikasi & memakai label berorientasi kurir
        Sanctum::actingAs($courier->user);
        $courierDetail = $this->getJson('/api/orders/'.$order->id)->assertOk();
        $courierTimeline = $courierDetail->json('data.timeline');
        $courierDeliveringEvents = array_values(array_filter($courierTimeline, fn ($e) => $e['status'] === 'delivering'));
        $this->assertCount(1, $courierDeliveringEvents);
        $this->assertSame('active', $courierDeliveringEvents[0]['timeline_state']);
        $this->assertSame('Dalam Perjalanan ke Penerima', $courierDeliveringEvents[0]['label']);

        // Setelah pesanan selesai (delivered), seluruh tahapan menjadi 'completed'
        $order->update(['status' => 'delivered', 'delivered_at' => now()]);
        $shipment->update(['status' => 'delivered']);
        app(\App\Services\TrackingService::class)->createStatusHistory($shipment, 'delivered', $courier->id);

        Sanctum::actingAs($customer);
        $completedTracking = $this->getJson('/api/shipments/'.$shipment->tracking_number.'/tracking')->assertOk();
        $completedTimeline = $completedTracking->json('data.timeline');
        foreach ($completedTimeline as $step) {
            $this->assertSame('completed', $step['timeline_state']);
        }
    }
}
