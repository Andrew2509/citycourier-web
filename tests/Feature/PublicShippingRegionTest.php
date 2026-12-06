<?php

namespace Tests\Feature;

use App\Models\Setting;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class PublicShippingRegionTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        if (! Schema::hasTable('settings')) {
            Schema::create('settings', function (Blueprint $table) {
                $table->id();
                $table->string('key')->unique();
                $table->text('value')->nullable();
                $table->string('group')->default('general');
                $table->timestamps();
            });
        }

        Setting::set('rajaongkir_enabled', '1', 'shipping');
        Setting::set('rajaongkir_provider', 'komerce', 'shipping');
        Setting::set('rajaongkir_api_key', 'test-rajaongkir-key', 'shipping');
    }

    public function test_guest_can_access_public_region_endpoints_and_calculate_cost_without_authentication(): void
    {
        Http::fake([
            'https://rajaongkir.komerce.id/api/v1/destination/province' => Http::response([
                'meta' => ['status' => 'success'],
                'data' => [
                    ['id' => 11, 'name' => 'Jawa Timur'],
                ],
            ], 200),
            'https://rajaongkir.komerce.id/api/v1/destination/city/11' => Http::response([
                'meta' => ['status' => 'success'],
                'data' => [
                    ['id' => 444, 'name' => 'Surabaya', 'province_id' => 11, 'province_name' => 'Jawa Timur', 'type' => 'Kota', 'postal_code' => '60111'],
                ],
            ], 200),
            'https://rajaongkir.komerce.id/api/v1/destination/district/444' => Http::response([
                'meta' => ['status' => 'success'],
                'data' => [
                    ['id' => 3550, 'name' => 'Sukolilo', 'city_id' => 444],
                ],
            ], 200),
            'https://rajaongkir.komerce.id/api/v1/destination/sub-district/3550' => Http::response([
                'meta' => ['status' => 'success'],
                'data' => [
                    ['id' => 7001, 'name' => 'Menur Pumpungan', 'district_id' => 3550, 'zip_code' => '60118'],
                ],
            ], 200),
            'https://rajaongkir.komerce.id/api/v1/calculate/district/domestic-cost' => Http::response([
                'meta' => ['status' => 'success'],
                'data' => [
                    ['courier_code' => 'jne', 'courier_name' => 'JNE', 'service' => 'REG', 'cost' => 12000, 'etd' => '1-2 hari'],
                ],
            ], 200),
        ]);

        $this->getJson('/api/shipping/provinces')
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.0.province_id', '11')
            ->assertJsonPath('data.0.province', 'Jawa Timur');

        $this->getJson('/api/shipping/cities?province_id=11')
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.0.city_id', '444')
            ->assertJsonPath('data.0.city_name', 'Surabaya');

        $this->getJson('/api/shipping/districts?city_id=444')
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.0.subdistrict_id', '3550')
            ->assertJsonPath('data.0.subdistrict_name', 'Sukolilo');

        $this->getJson('/api/shipping/subdistricts?district_id=3550')
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.0.id', '7001')
            ->assertJsonPath('data.0.name', 'Menur Pumpungan');

        $this->postJson('/api/shipping/cost', [
            'origin' => '3550',
            'destination' => '3551',
            'weight' => 1000,
            'courier' => 'jne',
        ])
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.0.code', 'jne');
    }

    public function test_public_region_endpoints_still_respect_admin_provider_toggle(): void
    {
        Setting::set('rajaongkir_enabled', '0', 'shipping');

        $this->getJson('/api/shipping/provinces')
            ->assertStatus(503)
            ->assertJsonPath('error_code', 'PROVIDER_DISABLED');

        $this->getJson('/api/shipping/cities?province_id=11')
            ->assertStatus(503)
            ->assertJsonPath('error_code', 'PROVIDER_DISABLED');

        $this->getJson('/api/shipping/districts?city_id=444')
            ->assertStatus(503)
            ->assertJsonPath('error_code', 'PROVIDER_DISABLED');

        $this->getJson('/api/shipping/subdistricts?district_id=3550')
            ->assertStatus(503)
            ->assertJsonPath('error_code', 'PROVIDER_DISABLED');

        $this->postJson('/api/shipping/cost', [
            'origin' => '3550',
            'destination' => '3551',
            'weight' => 1000,
            'courier' => 'jne',
        ])
            ->assertStatus(503)
            ->assertJsonPath('error_code', 'PROVIDER_DISABLED');
    }

    public function test_rajaongkir_service_defaults_to_komerce_and_supports_runtime_override(): void
    {
        Setting::where('key', 'rajaongkir_provider')->delete();

        $defaultService = new \App\Services\RajaOngkirService();
        $this->assertSame('komerce', $defaultService->getProvider());
        $this->assertSame('https://rajaongkir.komerce.id/api/v1', $defaultService->getBaseUrl());

        Http::fake([
            'https://rajaongkir.komerce.id/api/v1/destination/province' => Http::response([
                'meta' => ['code' => 200, 'status' => 'success'],
                'data' => [
                    ['id' => 11, 'name' => 'Jawa Timur'],
                ],
            ], 200),
        ]);

        $overrideService = new \App\Services\RajaOngkirService([
            'api_key' => '  custom-komerce-key  ',
            'provider' => 'komerce',
        ]);
        $result = $overrideService->getProvinces();

        $this->assertSame('success', $result['meta']['status'] ?? null);
        Http::assertSent(function ($request) {
            return $request->url() === 'https://rajaongkir.komerce.id/api/v1/destination/province'
                && $request->hasHeader('key', 'custom-komerce-key');
        });
    }

    public function test_match_region_and_cost_resolve_komerce_district_ids_and_real_courier_names(): void
    {
        \Illuminate\Support\Facades\Cache::flush();

        Http::fake([
            'https://rajaongkir.komerce.id/api/v1/destination/domestic-destination*' => function ($request) {
                $q = strtolower((string) $request->url());
                if (str_contains($q, 'baratajaya')) {
                    return Http::response([
                        'meta' => ['status' => 'success'],
                        'data' => [[
                            'id' => 69242,
                            'subdistrict_name' => 'BARATAJAYA',
                            'district_name' => 'GUBENG',
                            'city_name' => 'SURABAYA',
                            'province_name' => 'JAWA TIMUR',
                            'zip_code' => '60284',
                        ]],
                    ], 200);
                }

                return Http::response([
                    'meta' => ['status' => 'success'],
                    'data' => [[
                        'id' => 69315,
                        'subdistrict_name' => 'GEBANG PUTIH',
                        'district_name' => 'SUKOLILO',
                        'city_name' => 'SURABAYA',
                        'province_name' => 'JAWA TIMUR',
                        'zip_code' => '60117',
                    ]],
                ], 200);
            },
            'https://rajaongkir.komerce.id/api/v1/destination/province' => Http::response([
                'meta' => ['status' => 'success'],
                'data' => [
                    ['id' => 18, 'name' => 'JAWA TIMUR'],
                ],
            ], 200),
            'https://rajaongkir.komerce.id/api/v1/destination/city/18' => Http::response([
                'meta' => ['status' => 'success'],
                'data' => [
                    ['id' => 577, 'name' => 'SURABAYA'],
                ],
            ], 200),
            'https://rajaongkir.komerce.id/api/v1/destination/district/577' => Http::response([
                'meta' => ['status' => 'success'],
                'data' => [
                    ['id' => 5895, 'name' => 'SUKOLILO'],
                    ['id' => 5880, 'name' => 'GUBENG'],
                ],
            ], 200),
            'https://rajaongkir.komerce.id/api/v1/calculate/district/domestic-cost' => Http::response([
                'meta' => ['status' => 'success'],
                'data' => [
                    ['code' => 'jne', 'name' => 'Jalur Nugraha Ekakurir (JNE)', 'service' => 'CTC', 'description' => 'JNE City Courier', 'cost' => 90000, 'etd' => '1-2 day'],
                    ['code' => 'sicepat', 'name' => 'SiCepat Express', 'service' => 'GOKIL', 'description' => 'Cargo Kilat', 'cost' => 31400, 'etd' => '3-5 day'],
                ],
            ], 200),
        ]);

        // 1. match-region menyelesaikan District ID Komerce (5895 dan 5880) bukan hanya village ID (69315 / 69242)
        $originMatch = $this->postJson('/api/shipping/match-region', [
            'lat' => -7.2912,
            'lng' => 112.7912,
            'district' => 'Sukolilo',
            'city' => 'Surabaya',
            'province' => 'Jawa Timur',
        ]);
        $originMatch->assertOk()
            ->assertJsonPath('matched', true)
            ->assertJsonPath('rajaongkir_region_id', '5895')
            ->assertJsonPath('rajaongkir_district_id', '5895')
            ->assertJsonPath('rajaongkir_city_id', '577');

        $destMatch = $this->postJson('/api/shipping/match-region', [
            'lat' => -7.2903,
            'lng' => 112.7582,
            'village' => 'Baratajaya',
            'district' => 'Gubeng',
            'city' => 'Surabaya',
            'province' => 'Jawa Timur',
        ]);
        $destMatch->assertOk()
            ->assertJsonPath('matched', true)
            ->assertJsonPath('rajaongkir_region_id', '5880')
            ->assertJsonPath('rajaongkir_district_id', '5880')
            ->assertJsonPath('postal_code', '60284');

        // 2. Hitung tarif memakai code & name asli Komerce (bukan UNKNOWN)
        $costResp = $this->postJson('/api/shipping/cost', [
            'origin' => '5895',
            'destination' => '5880',
            'weight' => 10000,
            'courier' => 'jne:pos:tiki:sicepat:jnt',
        ]);
        $costResp->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.0.code', 'jne')
            ->assertJsonPath('data.0.name', 'Jalur Nugraha Ekakurir (JNE)')
            ->assertJsonPath('data.1.code', 'sicepat');
    }

    public function test_calculate_cost_validates_weight_handles_empty_services_timeout_and_invalid_key(): void
    {
        // Berat nol / negatif / terlalu besar ditolak 422
        $this->postJson('/api/shipping/cost', [
            'origin' => '5895',
            'destination' => '5880',
            'weight' => 0,
            'courier' => 'jne',
        ])->assertStatus(422)->assertJsonPath('error_code', 'VALIDATION_ERROR');

        $this->postJson('/api/shipping/cost', [
            'origin' => '5895',
            'destination' => '5880',
            'weight' => 2000000,
            'courier' => 'jne',
        ])->assertStatus(422)->assertJsonPath('error_code', 'VALIDATION_ERROR');

        // Daftar layanan kosong mengembalikan NO_SERVICES_AVAILABLE (HTTP 200)
        Http::fake([
            'https://rajaongkir.komerce.id/api/v1/calculate/district/domestic-cost' => Http::response([
                'meta' => ['status' => 'success'],
                'data' => [],
            ], 200),
        ]);
        $this->postJson('/api/shipping/cost', [
            'origin' => '5895',
            'destination' => '5880',
            'weight' => 1000,
            'courier' => 'jne',
        ])->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('error_code', 'NO_SERVICES_AVAILABLE');
    }

    public function test_calculate_cost_returns_structured_401_on_invalid_api_key(): void
    {
        Http::fake([
            'https://rajaongkir.komerce.id/api/v1/calculate/district/domestic-cost' => Http::response([
                'meta' => ['message' => 'Invalid API key'],
            ], 401),
        ]);
        $this->postJson('/api/shipping/cost', [
            'origin' => '5895',
            'destination' => '5880',
            'weight' => 1000,
            'courier' => 'jne',
        ])->assertStatus(401)->assertJsonPath('error_code', 'API_KEY_INVALID');
    }

    public function test_calculate_cost_returns_structured_504_on_timeout(): void
    {
        Http::fake([
            '*' => function () {
                throw new \Illuminate\Http\Client\ConnectionException('Connection timed out');
            },
        ]);
        $this->postJson('/api/shipping/cost', [
            'origin' => '5895',
            'destination' => '5880',
            'weight' => 1000,
            'courier' => 'jne',
        ])->assertStatus(504)->assertJsonPath('error_code', 'PROVIDER_TIMEOUT');
    }
}
