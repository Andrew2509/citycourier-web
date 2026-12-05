<?php

namespace Tests\Feature;

use App\Models\SavedAddress;
use App\Models\User;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class CustomerPrimaryHomeAddressTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config()->set('database.default', 'sqlite');
        config()->set('database.connections.sqlite.database', ':memory:');
        $this->app['db']->purge('sqlite');

        Schema::create('users', function ($table) {
            $table->id();
            $table->string('name');
            $table->string('email')->unique();
            $table->string('phone')->nullable();
            $table->timestamp('phone_verified_at')->nullable();
            $table->text('address')->nullable();
            $table->string('password');
            $table->string('role')->default('customer');
            $table->string('firebase_uid')->nullable();
            $table->string('avatar')->nullable();
            $table->string('transaction_pin')->nullable();
            $table->timestamp('transaction_pin_updated_at')->nullable();
            $table->boolean('biometric_enabled')->default(false);
            $table->boolean('security_alerts_enabled')->default(true);
            $table->rememberToken();
            $table->timestamps();
        });

        Schema::create('saved_addresses', function ($table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('label', 50)->nullable();
            $table->string('name');
            $table->string('phone')->nullable();
            $table->text('address')->nullable();
            $table->string('street_name', 255)->nullable();
            $table->string('house_number', 50)->nullable();
            $table->string('village_name', 120)->nullable();
            $table->string('province_id')->nullable();
            $table->string('province_name')->nullable();
            $table->string('city_id')->nullable();
            $table->string('city_name')->nullable();
            $table->string('subdistrict_id')->nullable();
            $table->string('subdistrict_name')->nullable();
            $table->string('postal_code', 20)->nullable();
            $table->text('notes')->nullable();
            $table->boolean('is_favorite')->default(false);
            $table->boolean('is_default')->default(false);
            $table->boolean('is_profile_home')->default(false);
            $table->decimal('latitude', 10, 8)->nullable();
            $table->decimal('longitude', 11, 8)->nullable();
            $table->timestamps();
        });

        Schema::create('couriers', function ($table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('phone')->nullable();
            $table->boolean('is_verified')->default(false);
            $table->boolean('is_active')->default(false);
            $table->timestamps();
        });
    }

    private function makeCustomer(string $name, string $email, string $phone = '081234567890'): User
    {
        return User::create([
            'name' => $name,
            'email' => $email,
            'phone' => $phone,
            'phone_verified_at' => now(),
            'password' => Hash::make('secret123'),
            'role' => 'customer',
        ]);
    }

    public function test_condition_a_b_c_profile_address_auto_creates_and_idempotently_updates_rumah_primary_favorite(): void
    {
        $customer = $this->makeCustomer('Andi Pratama', 'andi@example.com');
        Sanctum::actingAs($customer);

        // Kondisi A: Customer baru mengisi alamat lengkap pada Edit Profil
        $first = $this->postJson('/api/profile/update', [
            'name' => 'Andi Pratama',
            'address' => 'Jl. Raya Darmo No. 12, Dr. Soetomo, Kec. Tegalsari, Surabaya, Jawa Timur, 60264',
            'street_name' => 'Jl. Raya Darmo',
            'house_number' => '12',
            'village_name' => 'Dr. Soetomo',
            'subdistrict_name' => 'Tegalsari',
            'city_name' => 'Surabaya',
            'province_name' => 'Jawa Timur',
            'postal_code' => '60264',
            'notes' => 'Pagar hitam sebelah apotek',
            'latitude' => -7.2819,
            'longitude' => 112.7385,
        ])->assertOk();

        $first->assertJsonPath('success', true);
        $first->assertJsonPath('data.primary_address.label', 'Rumah');
        $first->assertJsonPath('data.primary_address.is_default', true);
        $first->assertJsonPath('data.primary_address.is_favorite', true);
        $first->assertJsonPath('data.primary_address.is_profile_home', true);
        $first->assertJsonPath('data.primary_address.city_name', 'Surabaya');
        $first->assertJsonPath('data.primary_address.subdistrict_name', 'Tegalsari');
        $first->assertJsonPath('data.primary_address.notes', 'Pagar hitam sebelah apotek');

        $homeId = $first->json('data.primary_address.id');
        $this->assertNotNull($homeId);
        $this->assertSame(1, SavedAddress::where('user_id', $customer->id)->count());

        // Kondisi B: Customer menyimpan profil kembali -> TIDAK membuat duplikat, ID dipertahankan
        $second = $this->postJson('/api/profile/update', [
            'name' => 'Andi Pratama',
            'address' => 'Jl. Raya Darmo No. 12, Dr. Soetomo, Kec. Tegalsari, Surabaya, Jawa Timur, 60264',
        ])->assertOk();

        $this->assertSame($homeId, $second->json('data.primary_address.id'));
        $this->assertSame(1, SavedAddress::where('user_id', $customer->id)->count());
        // Koordinat lama tetap terjaga walau request ulang hanya mengirim teks alamat
        $saved = SavedAddress::findOrFail($homeId);
        $this->assertEqualsWithDelta(-7.2819, (float) $saved->latitude, 0.0001);
        $this->assertEqualsWithDelta(112.7385, (float) $saved->longitude, 0.0001);

        // Kondisi C: Customer mengubah alamat Rumah di Edit Profil -> perbarui record yang sama
        $third = $this->postJson('/api/profile/update', [
            'name' => 'Andi Pratama',
            'address' => 'Jl. Pemuda No. 39, Embong Kaliasin, Kec. Genteng, Surabaya, Jawa Timur, 60271',
            'street_name' => 'Jl. Pemuda',
            'house_number' => '39',
            'subdistrict_name' => 'Genteng',
            'city_name' => 'Surabaya',
            'latitude' => -7.2650,
            'longitude' => 112.7480,
        ])->assertOk();

        $this->assertSame($homeId, $third->json('data.primary_address.id'));
        $this->assertSame(1, SavedAddress::where('user_id', $customer->id)->count());
        $third->assertJsonPath('data.primary_address.subdistrict_name', 'Genteng');

        // Login dari perangkat lain: GET /api/profile & GET /api/addresses mengembalikan alamat Rumah
        $profileRes = $this->getJson('/api/profile')->assertOk();
        $profileRes->assertJsonPath('data.user.primary_address.id', $homeId);
        $profileRes->assertJsonPath('data.user.primary_address.label', 'Rumah');

        $listRes = $this->getJson('/api/addresses')->assertOk();
        $listRes->assertJsonCount(1, 'data');
        $listRes->assertJsonPath('data.0.id', $homeId);
        $listRes->assertJsonPath('data.0.is_default', true);
    }

    public function test_condition_d_preserves_other_favorite_addresses_and_isolates_users(): void
    {
        $customerA = $this->makeCustomer('Sinta Dewi', 'sinta@example.com', '081200001111');
        $customerB = $this->makeCustomer('Rudi Hartono', 'rudi@example.com', '081200002222');

        // Customer A sudah punya alamat favorit Kantor sebelumnya
        $office = SavedAddress::create([
            'user_id' => $customerA->id,
            'label' => 'Kantor',
            'name' => 'Kantor Sinta',
            'phone' => '081200001111',
            'address' => 'Jl. Basuki Rahmat No. 100, Surabaya',
            'city_name' => 'Surabaya',
            'is_favorite' => true,
            'is_default' => false,
            'is_profile_home' => false,
            'latitude' => -7.2620,
            'longitude' => 112.7410,
        ]);

        Sanctum::actingAs($customerA);
        $res = $this->postJson('/api/profile/update', [
            'name' => 'Sinta Dewi',
            'address' => 'Jl. Ketintang Baru No. 8, Kec. Gayungan, Surabaya',
            'subdistrict_name' => 'Gayungan',
            'city_name' => 'Surabaya',
            'latitude' => -7.3150,
            'longitude' => 112.7280,
        ])->assertOk();

        $homeId = $res->json('data.primary_address.id');
        $this->assertNotEquals($office->id, $homeId);

        // Kedua alamat ada; alamat Kantor tetap favorit & TIDAK dihapus, alamat Rumah di urutan teratas sebagai Alamat Utama
        $list = $this->getJson('/api/addresses')->assertOk();
        $list->assertJsonCount(2, 'data');
        $list->assertJsonPath('data.0.id', $homeId);
        $list->assertJsonPath('data.0.label', 'Rumah');
        $list->assertJsonPath('data.0.is_default', true);
        $list->assertJsonPath('data.0.is_favorite', true);
        $list->assertJsonPath('data.1.id', $office->id);
        $list->assertJsonPath('data.1.is_favorite', true);
        $list->assertJsonPath('data.1.is_default', false);

        // Isolasi akun: Customer B tidak boleh mengakses atau mengubah alamat Customer A
        Sanctum::actingAs($customerB);
        $this->patchJson('/api/addresses/'.$homeId.'/default')->assertForbidden();
        $this->putJson('/api/addresses/'.$homeId, ['address' => 'Coba ubah'])->assertForbidden();
        $this->deleteJson('/api/addresses/'.$homeId)->assertForbidden();
        $this->getJson('/api/addresses')->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_condition_e_rejects_incomplete_address_and_never_creates_empty_favorite(): void
    {
        $customer = $this->makeCustomer('Dina Sari', 'dina@example.com', '081200003333');
        Sanctum::actingAs($customer);

        // Alamat terlalu singkat -> 422 INCOMPLETE_ADDRESS, tidak ada row di saved_addresses
        $this->postJson('/api/profile/update', [
            'name' => 'Dina Sari',
            'address' => 'Jl A',
        ])->assertStatus(422)->assertJsonPath('code', 'INCOMPLETE_ADDRESS');

        $this->assertSame(0, SavedAddress::where('user_id', $customer->id)->count());

        // Alamat kosong -> profil tetap tersimpan tanpa membuat alamat favorit kosong
        $this->postJson('/api/profile/update', [
            'name' => 'Dina Sari',
            'address' => '',
        ])->assertOk()->assertJsonPath('data.primary_address', null);

        $this->assertSame(0, SavedAddress::where('user_id', $customer->id)->count());
    }
}
