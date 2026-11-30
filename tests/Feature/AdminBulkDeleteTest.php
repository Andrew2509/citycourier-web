<?php

namespace Tests\Feature;

use App\Models\Courier;
use App\Models\Order;
use App\Models\Shipment;
use App\Models\User;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;
use Tests\Traits\CreatesPaymentWalletSchema;

class AdminBulkDeleteTest extends TestCase
{
    use CreatesPaymentWalletSchema;

    protected function setUp(): void
    {
        parent::setUp();
        $this->runPaymentWalletMigrations();
        $this->setUpSpatiePermissionsForAdminTests();

        foreach (config('admin_menus.menus', []) as $menu) {
            foreach ($menu['actions'] ?? [] as $action) {
                Permission::firstOrCreate([
                    'name' => $menu['id'] . '.' . $action,
                    'guard_name' => 'web',
                ]);
            }
        }

        app(\Spatie\Permission\PermissionRegistrar::class)->forgetCachedPermissions();
    }

    private function adminWithPermissions(array $permissions): User
    {
        $role = Role::firstOrCreate([
            'name' => 'bulk-admin-' . Str::lower(Str::random(8)),
            'guard_name' => 'web',
        ]);

        $role->syncPermissions(array_map(function (string $name): Permission {
            return Permission::firstOrCreate(['name' => $name, 'guard_name' => 'web']);
        }, $permissions));

        $user = User::create([
            'name' => 'Bulk Admin',
            'email' => Str::lower(Str::random(8)) . '@city.test',
            'role' => 'staff',
        ]);
        $user->assignRole($role);

        return $user;
    }

    private function createOrder(string $number): Order
    {
        return Order::create([
            'order_number' => $number,
            'customer_name' => 'Customer ' . $number,
            'customer_phone' => '081234567890',
            'pickup_address' => 'Jl. Darmo No. 1',
            'delivery_address' => 'Jl. Ahmad Yani No. 2',
            'status' => 'pending',
        ]);
    }

    private function createCourier(string $email): Courier
    {
        $user = User::create([
            'name' => 'Courier ' . $email,
            'email' => $email,
            'role' => 'courier',
        ]);

        return Courier::create([
            'user_id' => $user->id,
            'vehicle_type' => 'motor',
            'is_verified' => true,
            'is_active' => true,
        ]);
    }

    private function createShipment(string $number): Shipment
    {
        return Shipment::create([
            'shipment_number' => $number,
            'customer_name' => 'Customer ' . $number,
            'customer_phone' => '081234567890',
            'sender_name' => 'Sender',
            'sender_phone' => '081234567891',
            'receiver_name' => 'Receiver',
            'receiver_phone' => '081234567892',
            'status' => 'pending',
        ]);
    }

    public function test_orders_page_shows_bulk_delete_button_only_with_orders_delete(): void
    {
        $this->actingAs($this->adminWithPermissions(['orders.view']))
            ->get(route('admin.orders'))
            ->assertStatus(200)
            ->assertDontSee('Hapus Semua');

        $this->actingAs($this->adminWithPermissions(['orders.view', 'orders.delete']))
            ->get(route('admin.orders'))
            ->assertStatus(200)
            ->assertSee('Hapus Semua')
            ->assertSee(route('admin.orders.destroy-all'), false)
            ->assertSee('HAPUS SEMUA');
    }

    public function test_admin_can_delete_all_orders(): void
    {
        $this->createOrder('ORD-BULK-1');
        $this->createOrder('ORD-BULK-2');

        $this->actingAs($this->adminWithPermissions(['orders.view', 'orders.delete']))
            ->delete(route('admin.orders.destroy-all'), ['confirmation' => 'HAPUS SEMUA'])
            ->assertRedirect(route('admin.orders'))
            ->assertSessionHas('success', 'Semua data pesanan berhasil dihapus.');

        $this->assertSame(0, Order::count());
    }

    public function test_order_bulk_delete_rejects_wrong_confirmation(): void
    {
        $this->createOrder('ORD-BULK-3');
        $this->createOrder('ORD-BULK-4');

        $this->actingAs($this->adminWithPermissions(['orders.view', 'orders.delete']))
            ->delete(route('admin.orders.destroy-all'), ['confirmation' => 'hapus semua'])
            ->assertSessionHas('error', 'Konfirmasi harus HAPUS SEMUA.');

        $this->assertSame(2, Order::count());
    }

    public function test_user_without_orders_delete_cannot_delete_all_orders(): void
    {
        $this->createOrder('ORD-BULK-5');
        $this->createOrder('ORD-BULK-6');

        $this->actingAs($this->adminWithPermissions(['orders.view']))
            ->delete(route('admin.orders.destroy-all'), ['confirmation' => 'HAPUS SEMUA'])
            ->assertRedirect(route('admin.dashboard'))
            ->assertSessionHas('error', 'Anda tidak memiliki izin untuk mengakses halaman ini.');

        $this->assertSame(2, Order::count());
    }

    public function test_couriers_page_shows_bulk_delete_button_only_with_couriers_edit(): void
    {
        $this->actingAs($this->adminWithPermissions(['couriers.view']))
            ->get(route('admin.couriers'))
            ->assertStatus(200)
            ->assertDontSee('Hapus Semua');

        $this->actingAs($this->adminWithPermissions(['couriers.view', 'couriers.edit']))
            ->get(route('admin.couriers'))
            ->assertStatus(200)
            ->assertSee('Hapus Semua')
            ->assertSee(route('admin.couriers.destroy-all'), false)
            ->assertSee('HAPUS SEMUA');
    }

    public function test_admin_can_delete_all_couriers(): void
    {
        $courier1 = $this->createCourier('courier-bulk-1@city.test');
        $courier2 = $this->createCourier('courier-bulk-2@city.test');
        $userIds = [$courier1->user_id, $courier2->user_id];

        $this->actingAs($this->adminWithPermissions(['couriers.view', 'couriers.edit']))
            ->delete(route('admin.couriers.destroy-all'), ['confirmation' => 'HAPUS SEMUA'])
            ->assertRedirect(route('admin.couriers'))
            ->assertSessionHas('success', 'Semua data kurir berhasil dihapus.');

        $this->assertSame(0, Courier::count());
        $this->assertSame(2, User::whereIn('id', $userIds)->count());
    }

    public function test_courier_bulk_delete_rejects_wrong_confirmation(): void
    {
        $this->createCourier('courier-bulk-3@city.test');
        $this->createCourier('courier-bulk-4@city.test');

        $this->actingAs($this->adminWithPermissions(['couriers.view', 'couriers.edit']))
            ->delete(route('admin.couriers.destroy-all'), ['confirmation' => 'HAPUS SEMUA '])
            ->assertSessionHas('error', 'Konfirmasi harus HAPUS SEMUA.');

        $this->assertSame(2, Courier::count());
    }

    public function test_user_without_couriers_edit_cannot_delete_all_couriers(): void
    {
        $this->createCourier('courier-bulk-5@city.test');
        $this->createCourier('courier-bulk-6@city.test');

        $this->actingAs($this->adminWithPermissions(['couriers.view']))
            ->delete(route('admin.couriers.destroy-all'), ['confirmation' => 'HAPUS SEMUA'])
            ->assertRedirect(route('admin.dashboard'))
            ->assertSessionHas('error', 'Anda tidak memiliki izin untuk mengakses halaman ini.');

        $this->assertSame(2, Courier::count());
    }

    public function test_shipments_page_shows_bulk_delete_button_only_with_shipments_delete(): void
    {
        $this->actingAs($this->adminWithPermissions(['shipments.view']))
            ->get(route('admin.shipments.index'))
            ->assertStatus(200)
            ->assertDontSee('Hapus Semua');

        $this->actingAs($this->adminWithPermissions(['shipments.view', 'shipments.delete']))
            ->get(route('admin.shipments.index'))
            ->assertStatus(200)
            ->assertSee('Hapus Semua')
            ->assertSee(route('admin.shipments.destroy-all'), false)
            ->assertSee('HAPUS SEMUA');
    }

    public function test_admin_can_delete_all_shipments_through_existing_endpoint(): void
    {
        $this->createShipment('SHP-BULK-1');
        $this->createShipment('SHP-BULK-2');

        $this->actingAs($this->adminWithPermissions(['shipments.view', 'shipments.delete']))
            ->delete(route('admin.shipments.destroy-all'), ['confirmation' => 'HAPUS SEMUA'])
            ->assertRedirect(route('admin.shipments.index'))
            ->assertSessionHas('success', 'Semua data pengiriman berhasil dihapus.');

        $this->assertSame(0, Shipment::count());
    }

    public function test_user_without_shipments_delete_cannot_delete_all_shipments(): void
    {
        $this->createShipment('SHP-BULK-3');
        $this->createShipment('SHP-BULK-4');

        $this->actingAs($this->adminWithPermissions(['shipments.view']))
            ->delete(route('admin.shipments.destroy-all'))
            ->assertRedirect(route('admin.dashboard'))
            ->assertSessionHas('error', 'Anda tidak memiliki izin untuk mengakses halaman ini.');

        $this->assertSame(2, Shipment::count());
    }

    public function test_order_bulk_delete_rejects_missing_or_empty_confirmation(): void
    {
        $this->createOrder('ORD-BULK-7');
        $this->createOrder('ORD-BULK-8');

        $admin = $this->adminWithPermissions(['orders.view', 'orders.delete']);

        $this->actingAs($admin)
            ->delete(route('admin.orders.destroy-all'), [])
            ->assertSessionHas('error', 'Konfirmasi harus HAPUS SEMUA.');

        $this->actingAs($admin)
            ->delete(route('admin.orders.destroy-all'), ['confirmation' => ''])
            ->assertSessionHas('error', 'Konfirmasi harus HAPUS SEMUA.');

        $this->assertSame(2, Order::count());
    }

    public function test_courier_bulk_delete_rejects_missing_or_empty_confirmation(): void
    {
        $this->createCourier('courier-bulk-7@city.test');
        $this->createCourier('courier-bulk-8@city.test');

        $admin = $this->adminWithPermissions(['couriers.view', 'couriers.edit']);

        $this->actingAs($admin)
            ->delete(route('admin.couriers.destroy-all'), [])
            ->assertSessionHas('error', 'Konfirmasi harus HAPUS SEMUA.');

        $this->actingAs($admin)
            ->delete(route('admin.couriers.destroy-all'), ['confirmation' => ''])
            ->assertSessionHas('error', 'Konfirmasi harus HAPUS SEMUA.');

        $this->assertSame(2, Courier::count());
    }

    public function test_shipment_bulk_delete_rejects_wrong_confirmation(): void
    {
        $this->createShipment('SHP-BULK-5');
        $this->createShipment('SHP-BULK-6');

        $this->actingAs($this->adminWithPermissions(['shipments.view', 'shipments.delete']))
            ->delete(route('admin.shipments.destroy-all'), ['confirmation' => 'hapus semua'])
            ->assertSessionHas('error', 'Konfirmasi harus HAPUS SEMUA.');

        $this->assertSame(2, Shipment::count());
    }

    public function test_shipment_bulk_delete_rejects_missing_or_empty_confirmation(): void
    {
        $this->createShipment('SHP-BULK-7');
        $this->createShipment('SHP-BULK-8');

        $admin = $this->adminWithPermissions(['shipments.view', 'shipments.delete']);

        $this->actingAs($admin)
            ->delete(route('admin.shipments.destroy-all'), [])
            ->assertSessionHas('error', 'Konfirmasi harus HAPUS SEMUA.');

        $this->actingAs($admin)
            ->delete(route('admin.shipments.destroy-all'), ['confirmation' => ''])
            ->assertSessionHas('error', 'Konfirmasi harus HAPUS SEMUA.');

        $this->assertSame(2, Shipment::count());
    }
}
