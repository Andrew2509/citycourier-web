<?php

namespace Tests\Feature;

use App\Models\SavedAddress;
use App\Models\User;
use App\Services\Geocoding\IndonesianAddressQueryNormalizer;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class DetailedAddressGeocodingTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config()->set('database.default', 'sqlite');
        config()->set('database.connections.sqlite.database', ':memory:');
        config()->set('cache.default', 'array');
        $this->app['db']->purge('sqlite');
        Cache::flush();

        Schema::create('users', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('email')->unique();
            $table->string('phone')->nullable();
            $table->timestamp('phone_verified_at')->nullable();
            $table->text('address')->nullable();
            $table->string('password');
            $table->string('role')->default('customer');
            $table->rememberToken();
            $table->timestamps();
        });

        Schema::create('settings', function (Blueprint $table) {
            $table->id();
            $table->string('key')->unique();
            $table->text('value')->nullable();
            $table->string('group')->nullable();
            $table->string('type')->nullable();
            $table->timestamps();
        });

        Schema::create('saved_addresses', function (Blueprint $table) {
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
            $table->string('location_source', 40)->nullable();
            $table->boolean('is_manual_address')->default(false);
            $table->boolean('is_favorite')->default(false);
            $table->boolean('is_default')->default(false);
            $table->boolean('is_profile_home')->default(false);
            $table->decimal('latitude', 10, 8)->nullable();
            $table->decimal('longitude', 11, 8)->nullable();
            $table->timestamps();
        });
    }

    public function test_query_normalizer_expands_indonesian_abbreviations_and_keeps_roman_numerals_and_numbers(): void
    {
        $normalizer = new IndonesianAddressQueryNormalizer();

        $this->assertSame('Jalan Semolowaru', $normalizer->normalize('  jl.   Semolowaru '));
        $this->assertSame('Gang Melati, Sukolilo', $normalizer->normalize('gg. Melati ,  Sukolilo'));
        $this->assertSame('Jalan Nginden Baru III', $normalizer->normalize('Jl Nginden Baru III'));
        $this->assertSame('Perumahan Wisma Waru Indah', $normalizer->normalize('Perum. Wisma Waru Indah'));
        $this->assertSame(
            'Jalan Kanjinan I No. 12, Kecamatan Genteng, Surabaya',
            $normalizer->normalize('Jl. Kanjinan I No. 12, Kec. Genteng, Surabaya')
        );

        $variants = $normalizer->buildSearchVariants('Jl. Semolowaru No. 45, Kec. Sukolilo, Surabaya');
        $this->assertContains('Jalan Semolowaru No. 45, Kecamatan Sukolilo, Surabaya', $variants);
        $this->assertContains('Jalan Semolowaru, Kecamatan Sukolilo, Surabaya', $variants);
        $this->assertContains('Jalan Semolowaru, Sukolilo, Surabaya', $variants);
    }

    public function test_photon_requests_omit_unsupported_lang_id_and_return_complete_street_details(): void
    {
        Http::fake([
            'https://photon.komoot.io/api*' => Http::response([
                'features' => [
                    [
                        'geometry' => ['coordinates' => [112.767175, -7.298285]],
                        'properties' => [
                            'osm_id' => 1001,
                            'osm_type' => 'W',
                            'osm_key' => 'highway',
                            'type' => 'street',
                            'name' => 'Jalan Semolowaru',
                            'locality' => 'Semolowaru',
                            'district' => 'Sukolilo',
                            'city' => 'Surabaya',
                            'state' => 'Jawa Timur',
                            'postcode' => '60119',
                            'country' => 'Indonesia',
                        ],
                    ],
                ],
            ], 200),
            'https://nominatim.openstreetmap.org/search*' => Http::response([
                [
                    'place_id' => 991,
                    'osm_type' => 'way',
                    'osm_id' => 1001,
                    'lat' => '-7.298285',
                    'lon' => '112.767175',
                    'display_name' => 'Jalan Semolowaru, Semolowaru, Sukolilo, Surabaya, Jawa Timur, 60119, Indonesia',
                    'address' => [
                        'road' => 'Jalan Semolowaru',
                        'village' => 'Semolowaru',
                        'district' => 'Sukolilo',
                        'city' => 'Surabaya',
                        'state' => 'Jawa Timur',
                        'postcode' => '60119',
                        'country' => 'Indonesia',
                    ],
                ],
            ], 200),
        ]);

        $response = $this->getJson('/api/geocoding/autocomplete?q=' . urlencode('Jl. Semolowaru') . '&lat=-7.2575&lng=112.7521&limit=5');

        $response->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('normalized_query', 'Jalan Semolowaru')
            ->assertJsonPath('data.0.street_name', 'Jalan Semolowaru')
            ->assertJsonPath('data.0.village', 'Semolowaru')
            ->assertJsonPath('data.0.district', 'Sukolilo')
            ->assertJsonPath('data.0.city', 'Surabaya')
            ->assertJsonPath('data.0.province', 'Jawa Timur')
            ->assertJsonPath('data.0.postal_code', '60119');

        Http::assertSent(function ($request) {
            if (!str_starts_with($request->url(), 'https://photon.komoot.io/api')) {
                return false;
            }
            $query = [];
            parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);
            return ($query['q'] ?? '') === 'Jalan Semolowaru'
                && !array_key_exists('lang', $query)
                && isset($query['lat'], $query['lon']);
        });
    }

    public function test_search_falls_back_to_nominatim_when_photon_fails_or_lacks_gang_street_hits(): void
    {
        Http::fake([
            'https://photon.komoot.io/api*' => Http::response([], 500),
            'https://nominatim.openstreetmap.org/search*' => Http::response([
                [
                    'place_id' => 2002,
                    'osm_type' => 'way',
                    'osm_id' => 7788,
                    'lat' => '-7.2912',
                    'lon' => '112.7751',
                    'display_name' => 'Gang Melati, Semolowaru, Sukolilo, Surabaya, Jawa Timur, Indonesia',
                    'address' => [
                        'alley' => 'Gang Melati',
                        'village' => 'Semolowaru',
                        'municipality' => 'Sukolilo',
                        'city' => 'Surabaya',
                        'state' => 'Jawa Timur',
                        'postcode' => '60119',
                        'country' => 'Indonesia',
                    ],
                ],
            ], 200),
        ]);

        $response = $this->getJson('/api/geocoding/search?q=' . urlencode('Gg. Melati, Sukolilo'));

        $response->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('source', 'nominatim')
            ->assertJsonPath('data.0.street_name', 'Gang Melati')
            ->assertJsonPath('data.0.district', 'Sukolilo')
            ->assertJsonPath('data.0.has_street_name', true);
    }

    public function test_cross_city_search_is_not_locked_to_user_location_bias(): void
    {
        Http::fake([
            'https://photon.komoot.io/api*' => Http::response([
                'features' => [
                    [
                        'geometry' => ['coordinates' => [107.619123, -6.903890]],
                        'properties' => [
                            'osm_id' => 3001,
                            'osm_type' => 'W',
                            'type' => 'street',
                            'name' => 'Jalan Diponegoro',
                            'locality' => 'Citarum',
                            'district' => 'Bandung Wetan',
                            'city' => 'Bandung',
                            'state' => 'Jawa Barat',
                            'postcode' => '40115',
                            'country' => 'Indonesia',
                        ],
                    ],
                ],
            ], 200),
            'https://nominatim.openstreetmap.org/search*' => Http::response([], 200),
        ]);

        // Bias diarahkan ke Surabaya, tetapi mencari jalan di Bandung
        $response = $this->getJson('/api/geocoding/search?q=' . urlencode('Jl. Diponegoro Bandung') . '&lat=-7.2575&lng=112.7521');

        $response->assertOk()
            ->assertJsonPath('data.0.street_name', 'Jalan Diponegoro')
            ->assertJsonPath('data.0.city', 'Bandung')
            ->assertJsonPath('data.0.province', 'Jawa Barat');
    }

    public function test_reverse_geocoding_never_fabricates_street_name_when_road_missing(): void
    {
        Http::fake([
            'https://nominatim.openstreetmap.org/reverse*' => Http::response([
                'place_id' => 4001,
                'osm_type' => 'relation',
                'osm_id' => 4444,
                'lat' => '-7.301234',
                'lon' => '112.789012',
                'display_name' => 'Keputih, Sukolilo, Surabaya, Jawa Timur, 60111, Indonesia',
                'address' => [
                    'village' => 'Keputih',
                    'municipality' => 'Sukolilo',
                    'city' => 'Surabaya',
                    'state' => 'Jawa Timur',
                    'postcode' => '60111',
                    'country' => 'Indonesia',
                ],
            ], 200),
        ]);

        $response = $this->getJson('/api/geocoding/reverse?lat=-7.301234&lng=112.789012');

        $response->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.street_name', null)
            ->assertJsonPath('data.has_street_name', false)
            ->assertJsonPath('data.village', 'Keputih')
            ->assertJsonPath('data.district', 'Sukolilo')
            ->assertJsonPath('data.city', 'Surabaya');
    }

    public function test_returns_503_provider_unreachable_when_all_geocoding_providers_fail(): void
    {
        Http::fake([
            '*' => function () {
                throw new \Illuminate\Http\Client\ConnectionException('Network timeout');
            },
        ]);

        $response = $this->getJson('/api/geocoding/search?q=' . urlencode('Jalan Semolowaru'));

        $response->assertStatus(503)
            ->assertJsonPath('success', false)
            ->assertJsonPath('error_code', 'PROVIDER_UNREACHABLE');
    }

    public function test_manual_address_endpoint_stores_user_street_and_coordinates_distinct_from_provider(): void
    {
        $user = User::create([
            'name' => 'Budi Santoso',
            'email' => 'budi@city.test',
            'phone' => '081234567899',
            'password' => Hash::make('secret123'),
            'role' => 'customer',
        ]);
        Sanctum::actingAs($user);

        $response = $this->postJson('/api/addresses/manual', [
            'label' => 'Rumah',
            'street_name' => 'Gang Mawar III',
            'house_number' => '18B',
            'address_detail' => 'RT 03 RW 05, Blok B',
            'notes' => 'Cat pagar hijau sebelah musala',
            'village_name' => 'Keputih',
            'subdistrict_name' => 'Sukolilo',
            'city_name' => 'Surabaya',
            'province_name' => 'Jawa Timur',
            'postal_code' => '60111',
            'latitude' => -7.291234,
            'longitude' => 112.791234,
            'is_favorite' => true,
        ]);

        $response->assertStatus(201)
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.street_name', 'Gang Mawar III')
            ->assertJsonPath('data.house_number', '18B')
            ->assertJsonPath('data.location_source', 'manual_user')
            ->assertJsonPath('data.is_manual_address', true);

        $saved = SavedAddress::first();
        $this->assertNotNull($saved);
        $this->assertSame('manual_user', $saved->location_source);
        $this->assertTrue($saved->is_manual_address);
        $this->assertEqualsWithDelta(-7.291234, (float) $saved->latitude, 0.0001);
        $this->assertEqualsWithDelta(112.791234, (float) $saved->longitude, 0.0001);
    }

    public function test_search_matches_campus_abbreviations_government_and_hospital_categories(): void
    {
        $campusQuerySeen = null;

        Http::fake([
            'https://photon.komoot.io/api*' => function ($request) use (&$campusQuerySeen) {
                $q = (string) ($request->data()['q'] ?? '');
                if (str_contains(strtolower($q), '17 agustus')) {
                    $campusQuerySeen = $q;

                    return Http::response([
                        'features' => [
                            [
                                'geometry' => ['coordinates' => [112.767175, -7.298285]],
                                'properties' => [
                                    'osm_id' => 9101,
                                    'osm_type' => 'W',
                                    'osm_key' => 'amenity',
                                    'osm_value' => 'university',
                                    'name' => 'Universitas 17 Agustus 1945 Surabaya',
                                    'street' => 'Jalan Semolowaru',
                                    'housenumber' => '45',
                                    'locality' => 'Menur Pumpungan',
                                    'district' => 'Sukolilo',
                                    'city' => 'Surabaya',
                                    'state' => 'Jawa Timur',
                                    'postcode' => '60118',
                                    'country' => 'Indonesia',
                                ],
                            ],
                        ],
                    ], 200);
                }

                if (str_contains(strtolower($q), 'kecamatan kalianget')) {
                    return Http::response([
                        'features' => [
                            [
                                'geometry' => ['coordinates' => [113.9371, -7.0522]],
                                'properties' => [
                                    'osm_id' => 9102,
                                    'osm_type' => 'N',
                                    'osm_key' => 'office',
                                    'osm_value' => 'government',
                                    'name' => 'Kantor Kecamatan Kalianget',
                                    'street' => 'Jalan Raya Kalianget',
                                    'city' => 'Sumenep',
                                    'state' => 'Jawa Timur',
                                    'country' => 'Indonesia',
                                ],
                            ],
                        ],
                    ], 200);
                }

                return Http::response(['features' => []], 200);
            },
            'https://nominatim.openstreetmap.org/search*' => Http::response([], 200),
        ]);

        $campusResp = $this->getJson('/api/geocoding/search?q=' . urlencode('UNTAG Surabaya'));
        $campusResp->assertOk()
            ->assertJsonPath('data.0.poi_name', 'Universitas 17 Agustus 1945 Surabaya')
            ->assertJsonPath('data.0.category', 'KAMPUS / PENDIDIKAN')
            ->assertJsonPath('data.0.street_name', 'Jalan Semolowaru');
        $this->assertNotNull($campusQuerySeen);

        $govResp = $this->getJson('/api/geocoding/search?q=' . urlencode('Kantor Camat Kalianget'));
        $govResp->assertOk()
            ->assertJsonPath('data.0.poi_name', 'Kantor Kecamatan Kalianget')
            ->assertJsonPath('data.0.category', 'PEMERINTAHAN & PUBLIK')
            ->assertJsonPath('data.0.city', 'Sumenep');
    }

    public function test_search_category_nearby_forwards_osm_tag_and_higher_bias_scale_to_photon(): void
    {
        $capturedParams = [];

        Http::fake([
            'https://photon.komoot.io/api*' => function ($request) use (&$capturedParams) {
                $capturedParams = $request->data();

                return Http::response([
                    'features' => [
                        [
                            'geometry' => ['coordinates' => [112.794445, -7.282356]],
                            'properties' => [
                                'osm_id' => 9201,
                                'osm_type' => 'W',
                                'osm_key' => 'amenity',
                                'osm_value' => 'university',
                                'name' => 'Institut Teknologi Sepuluh Nopember (ITS)',
                                'street' => 'Jalan Raya ITS',
                                'locality' => 'Keputih',
                                'district' => 'Sukolilo',
                                'city' => 'Surabaya',
                                'state' => 'Jawa Timur',
                                'country' => 'Indonesia',
                            ],
                        ],
                    ],
                ], 200);
            },
            'https://nominatim.openstreetmap.org/search*' => Http::response([], 200),
        ]);

        $response = $this->getJson('/api/geocoding/search?q=' . urlencode('universitas terdekat') . '&lat=-7.285&lng=112.78');

        $response->assertOk()
            ->assertJsonPath('data.0.poi_name', 'Institut Teknologi Sepuluh Nopember (ITS)')
            ->assertJsonPath('data.0.category', 'KAMPUS / PENDIDIKAN');
        $this->assertSame('0.6', (string) ($capturedParams['location_bias_scale'] ?? ''));
        $this->assertSame('amenity:university', (string) ($capturedParams['osm_tag'] ?? ''));
    }

    public function test_search_tolerates_minor_typos_and_exposes_alternatives_when_exact_miss(): void
    {
        Http::fake([
            'https://photon.komoot.io/api*' => function ($request) {
                $q = strtolower((string) ($request->data()['q'] ?? ''));
                if (str_contains($q, 'semolowrau') || str_contains($q, 'semolowaru')) {
                    return Http::response([
                        'features' => [
                            [
                                'geometry' => ['coordinates' => [112.767, -7.298]],
                                'properties' => [
                                    'osm_id' => 9301,
                                    'osm_type' => 'W',
                                    'type' => 'street',
                                    'name' => 'Jalan Semolowaru',
                                    'district' => 'Sukolilo',
                                    'city' => 'Surabaya',
                                    'state' => 'Jawa Timur',
                                    'country' => 'Indonesia',
                                ],
                            ],
                        ],
                    ], 200);
                }

                return Http::response([
                    'features' => [
                        [
                            'geometry' => ['coordinates' => [112.752, -7.257]],
                            'properties' => [
                                'osm_id' => 9302,
                                'osm_type' => 'W',
                                'type' => 'street',
                                'name' => 'Jalan Pahlawan',
                                'city' => 'Surabaya',
                                'state' => 'Jawa Timur',
                                'country' => 'Indonesia',
                            ],
                        ],
                    ],
                ], 200);
            },
            'https://nominatim.openstreetmap.org/search*' => Http::response([], 200),
        ]);

        // Typo toleration without city name ("Semolowrau" vs "Jalan Semolowaru")
        $typoResp = $this->getJson('/api/geocoding/search?q=' . urlencode('Jalan Semolowrau'));
        $typoResp->assertOk()
            ->assertJsonPath('data.0.street_name', 'Jalan Semolowaru');

        // Unmatched query yields empty strict results while still exposing alternatives key
        $missResp = $this->getJson('/api/geocoding/search?q=' . urlencode('Gang Tidak Pernah Ada 999'));
        $missResp->assertOk()
            ->assertJsonStructure(['success', 'data', 'alternatives', 'source', 'normalized_query']);
    }

    public function test_named_campus_hospital_and_airport_queries_do_not_send_restrictive_osm_tag_and_rank_exact_poi_first(): void
    {
        $photonQueries = [];

        Http::fake([
            'https://photon.komoot.io/api*' => function ($request) use (&$photonQueries) {
                $data = $request->data();
                $photonQueries[] = $data;
                $q = strtolower((string) ($data['q'] ?? ''));

                if (str_contains($q, 'universitas indonesia') && isset($data['lat'])) {
                    // Simulasi bias Surabaya yang mengembalikan kampus Surabaya
                    return Http::response([
                        'features' => [
                            [
                                'geometry' => ['coordinates' => [112.785, -7.266]],
                                'properties' => [
                                    'osm_id' => 7001,
                                    'osm_type' => 'W',
                                    'osm_key' => 'amenity',
                                    'osm_value' => 'university',
                                    'name' => 'Kampus C Universitas Airlangga',
                                    'street' => 'Jl. Mulyorejo',
                                    'city' => 'Surabaya',
                                    'state' => 'Jawa Timur',
                                    'country' => 'Indonesia',
                                ],
                            ],
                        ],
                    ], 200);
                }

                if (str_contains($q, 'universitas indonesia') && !isset($data['lat'])) {
                    // Tanpa bias lokal -> UI Depok
                    return Http::response([
                        'features' => [
                            [
                                'geometry' => ['coordinates' => [106.8272, -6.3606]],
                                'properties' => [
                                    'osm_id' => 7002,
                                    'osm_type' => 'R',
                                    'osm_key' => 'amenity',
                                    'osm_value' => 'university',
                                    'name' => 'Universitas Indonesia',
                                    'street' => 'Jalan Prof. Dr. Sudjono D Pusponegoro',
                                    'city' => 'Depok',
                                    'state' => 'Jawa Barat',
                                    'country' => 'Indonesia',
                                ],
                            ],
                        ],
                    ], 200);
                }

                if (str_contains($q, 'rsud dr. soetomo')) {
                    return Http::response([
                        'features' => [
                            [
                                'geometry' => ['coordinates' => [112.7582, -7.2681]],
                                'properties' => [
                                    'osm_id' => 7003,
                                    'osm_type' => 'W',
                                    'osm_key' => 'amenity',
                                    'osm_value' => 'hospital',
                                    'name' => 'RSUD Dr. Soetomo',
                                    'street' => 'Jalan Dharmawangsa',
                                    'city' => 'Surabaya',
                                    'state' => 'Jawa Timur',
                                    'country' => 'Indonesia',
                                ],
                            ],
                        ],
                    ], 200);
                }

                if (str_contains($q, 'bandar udara internasional juanda')) {
                    return Http::response([
                        'features' => [
                            [
                                'geometry' => ['coordinates' => [112.7869, -7.3798]],
                                'properties' => [
                                    'osm_id' => 7004,
                                    'osm_type' => 'W',
                                    'osm_key' => 'aeroway',
                                    'osm_value' => 'aerodrome',
                                    'name' => 'Bandar Udara Internasional Juanda',
                                    'street' => 'Jalan Insinyur Haji Juanda',
                                    'city' => 'Sidoarjo',
                                    'state' => 'Jawa Timur',
                                    'country' => 'Indonesia',
                                ],
                            ],
                        ],
                    ], 200);
                }

                return Http::response(['features' => []], 200);
            },
            'https://nominatim.openstreetmap.org/search*' => Http::response([], 200),
        ]);

        // 1. UI Depok tidak kalah oleh kampus Surabaya saat user berada di Surabaya
        $uiResp = $this->getJson('/api/geocoding/autocomplete?q=' . urlencode('Universitas Indonesia') . '&lat=-7.2575&lng=112.7521');
        $uiResp->assertOk()
            ->assertJsonPath('data.0.poi_name', 'Universitas Indonesia')
            ->assertJsonPath('data.0.city', 'Depok');

        // 2. Rumah Sakit Dr. Soetomo otomatis menemukan RSUD Dr. Soetomo
        $rsResp = $this->getJson('/api/geocoding/search?q=' . urlencode('Rumah Sakit Dr. Soetomo') . '&lat=-7.2575&lng=112.7521');
        $rsResp->assertOk()
            ->assertJsonPath('data.0.poi_name', 'RSUD Dr. Soetomo')
            ->assertJsonPath('data.0.category', 'KESEHATAN');

        // 3. Bandara Juanda tidak terkunci ke amenity:bus_station dan menemukan Bandar Udara Internasional Juanda
        $airportResp = $this->getJson('/api/geocoding/search?q=' . urlencode('Bandara Juanda') . '&lat=-7.2575&lng=112.7521');
        $airportResp->assertOk()
            ->assertJsonPath('data.0.poi_name', 'Bandar Udara Internasional Juanda')
            ->assertJsonPath('data.0.category', 'TRANSPORTASI');

        // Pastikan tidak ada request named POI yang membawa osm_tag
        foreach ($photonQueries as $sent) {
            $this->assertArrayNotHasKey('osm_tag', $sent);
        }
    }
}
