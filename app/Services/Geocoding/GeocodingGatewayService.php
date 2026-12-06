<?php

namespace App\Services\Geocoding;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Multi-provider OpenStreetMap geocoding gateway (Photon, Nominatim, optional Pelias).
 *
 * - Tanpa API key di client Flutter
 * - Query normalization & ekspansi singkatan Indonesia (Jl., Gg., Perum., dll.)
 * - Location bias lembut tanpa mengunci pencarian lintas kota/provinsi
 * - Deduplikasi & perankingan relevansi + kelengkapan informasi alamat
 * - Cache & penanganan timeout/kegagalan provider
 */
class GeocodingGatewayService
{
    private const SEARCH_CACHE_TTL = 300;
    private const REVERSE_CACHE_TTL = 600;

    public function __construct(
        private readonly IndonesianAddressQueryNormalizer $normalizer = new IndonesianAddressQueryNormalizer(),
    ) {
    }

    /**
     * Pencarian alamat / autocomplete multi-provider dengan normalisasi query dan location bias.
     *
     * @return array{success: bool, data: array<int, array<string, mixed>>, source: string|null, normalized_query: string, network_error: bool}
     */
    public function search(
        string $rawQuery,
        ?float $lat = null,
        ?float $lng = null,
        int $limit = 6,
        bool $autocomplete = false
    ): array {
        $limit = max(1, min($limit, 15));
        $normalized = $this->normalizer->normalize($rawQuery);
        $variants = $this->normalizer->buildSearchVariants($rawQuery);
        $categoryIntent = $this->normalizer->detectCategoryIntent($rawQuery);
        $prefersNearby = $this->normalizer->prefersNearby($rawQuery);

        if ($normalized === '' || empty($variants)) {
            return [
                'success' => true,
                'data' => [],
                'alternatives' => [],
                'source' => null,
                'normalized_query' => '',
                'network_error' => false,
            ];
        }

        $biasLatKey = $lat !== null ? (string) round($lat, 3) : 'none';
        $biasLngKey = $lng !== null ? (string) round($lng, 3) : 'none';
        $mode = $autocomplete ? 'auto' : 'search';
        $cacheKey = 'geo_v4_' . md5("{$mode}|{$normalized}|{$biasLatKey}|{$biasLngKey}|{$limit}");

        $cached = Cache::get($cacheKey);
        if (is_array($cached)) {
            return [
                'success' => true,
                'data' => $cached['data'] ?? [],
                'alternatives' => $cached['alternatives'] ?? [],
                'source' => 'cache',
                'normalized_query' => $normalized,
                'network_error' => false,
            ];
        }

        $fetchLimit = min(14, max($limit * 2, 10));
        $candidates = [];
        $sourcesUsed = [];
        $hadSuccessResponse = false;
        $hadFailure = false;
        $isGenericCategory = !empty($categoryIntent['is_generic']);
        $biasScale = ($prefersNearby || $isGenericCategory) ? '0.6' : '0.15';
        // Hanya kirim osm_tag ke Photon saat user mencari kategori generik (mis. "universitas terdekat").
        // Untuk nama tempat spesifik ("Universitas Indonesia", "Bandara Juanda"), jangan batasi single osm_tag.
        $osmTags = $isGenericCategory ? ($categoryIntent['osm_tags'] ?? []) : [];

        // 1) Photon (utama untuk autocomplete cepat dan nama tempat/POI OSM)
        foreach (array_slice($variants, 0, 3) as $variant) {
            $photon = $this->photonSearch($variant, $fetchLimit, $lat, $lng, $biasScale, $osmTags);
            if ($photon['ok']) {
                $hadSuccessResponse = true;
                if (!empty($photon['items'])) {
                    $candidates = array_merge($candidates, $photon['items']);
                    $sourcesUsed['photon'] = true;
                    $currentRanked = $this->normalizer->filterAndRank(
                        $this->normalizer->deduplicateAndEnrich($candidates),
                        $rawQuery,
                        $lat,
                        $lng,
                        $limit
                    );
                    if ($this->normalizer->hasHighConfidenceMatch($currentRanked, $rawQuery)) {
                        break;
                    }
                }
            } else {
                $hadFailure = true;
                break;
            }
        }

        $dedupedSoFar = $this->normalizer->deduplicateAndEnrich($candidates);
        $rankedSoFar = $this->normalizer->filterAndRank($dedupedSoFar, $rawQuery, $lat, $lng, $limit);
        $hasHighConfidence = $this->normalizer->hasHighConfidenceMatch($rankedSoFar, $rawQuery);

        // Jika pencarian dengan bias lokal belum menemukan POI spesifik yang cocok (mis. pencarian lintas kota),
        // uji Photon tanpa location bias sebelum beralih ke Nominatim.
        if (!$hasHighConfidence && $lat !== null && $lng !== null && !$prefersNearby && !$isGenericCategory) {
            $unbiasedPhoton = $this->photonSearch($variants[0], $fetchLimit, null, null, '0.15', []);
            if ($unbiasedPhoton['ok']) {
                $hadSuccessResponse = true;
                if (!empty($unbiasedPhoton['items'])) {
                    $candidates = array_merge($candidates, $unbiasedPhoton['items']);
                    $sourcesUsed['photon'] = true;
                    $dedupedSoFar = $this->normalizer->deduplicateAndEnrich($candidates);
                    $rankedSoFar = $this->normalizer->filterAndRank($dedupedSoFar, $rawQuery, $lat, $lng, $limit);
                    $hasHighConfidence = $this->normalizer->hasHighConfidenceMatch($rankedSoFar, $rawQuery);
                }
            }
        }

        $hasStreetHit = $this->hasStreetMatch($rankedSoFar);
        $needsFallbackOrEnrichment = count($rankedSoFar) < min(3, $limit)
            || !$hasHighConfidence
            || ($this->normalizer->isStreetOrDetailedQuery($rawQuery) && !$hasStreetHit);

        // 2) Nominatim (kanonikal kampus/RS/bandara/mall, gang, jalan kecil, dan wilayah administratif lengkap)
        if ($needsFallbackOrEnrichment || !$autocomplete) {
            $variantsToTry = !$hasHighConfidence ? array_slice($variants, 0, 2) : [reset($variants)];
            foreach ($variantsToTry as $variant) {
                $nominatim = $this->nominatimSearch($variant, $fetchLimit, $lat, $lng);
                if ($nominatim['ok']) {
                    $hadSuccessResponse = true;
                    if (!empty($nominatim['items'])) {
                        $candidates = array_merge($candidates, $nominatim['items']);
                        $sourcesUsed['nominatim'] = true;
                        $checkNom = $this->normalizer->filterAndRank(
                            $this->normalizer->deduplicateAndEnrich($candidates),
                            $rawQuery,
                            $lat,
                            $lng,
                            $limit
                        );
                        if ($this->normalizer->hasHighConfidenceMatch($checkNom, $rawQuery)) {
                            break;
                        }
                    }
                } else {
                    $hadFailure = true;
                    break;
                }
            }

            // Fallback sinonim kategori HANYA untuk pencarian kategori generik (mis. "minimarket terdekat")
            if (empty($candidates) && $categoryIntent !== null && $isGenericCategory && !empty($categoryIntent['synonym_queries'])) {
                $synonymQuery = $categoryIntent['synonym_queries'][0];
                $photonSyn = $this->photonSearch($synonymQuery, $fetchLimit, $lat, $lng, $biasScale, $osmTags);
                if ($photonSyn['ok'] && !empty($photonSyn['items'])) {
                    $hadSuccessResponse = true;
                    $candidates = array_merge($candidates, $photonSyn['items']);
                    $sourcesUsed['photon_category'] = true;
                }
            }
        }

        // 3) Pelias / Geoapify (opsional bila dikonfigurasi di server/.env)
        $afterNom = $this->normalizer->filterAndRank(
            $this->normalizer->deduplicateAndEnrich($candidates),
            $rawQuery,
            $lat,
            $lng,
            $limit
        );
        if ((empty($afterNom) || !$this->normalizer->hasHighConfidenceMatch($afterNom, $rawQuery)) && $this->isPeliasConfigured()) {
            $pelias = $this->peliasSearch($variants[0], $fetchLimit, $lat, $lng, $autocomplete);
            if ($pelias['ok']) {
                $hadSuccessResponse = true;
                if (!empty($pelias['items'])) {
                    $candidates = array_merge($candidates, $pelias['items']);
                    $sourcesUsed['pelias'] = true;
                }
            } else {
                $hadFailure = true;
            }
        }
        if ((empty($afterNom) || !$this->normalizer->hasHighConfidenceMatch($afterNom, $rawQuery)) && $this->isGeoapifyConfigured()) {
            $geoapify = $this->geoapifySearch($variants[0], $fetchLimit, $lat, $lng);
            if ($geoapify['ok']) {
                $hadSuccessResponse = true;
                if (!empty($geoapify['items'])) {
                    $candidates = array_merge($candidates, $geoapify['items']);
                    $sourcesUsed['geoapify'] = true;
                }
            }
        }

        $merged = $this->normalizer->deduplicateAndEnrich($candidates);
        $bundle = $this->normalizer->filterAndRankWithAlternatives($merged, $rawQuery, $lat, $lng, $limit);
        $ranked = $bundle['results'];
        $alternatives = $bundle['alternatives'];

        if (!$hadSuccessResponse && $hadFailure) {
            return [
                'success' => false,
                'data' => [],
                'alternatives' => [],
                'source' => null,
                'normalized_query' => $normalized,
                'network_error' => true,
            ];
        }

        $sourceLabel = !empty($sourcesUsed) ? implode('+', array_keys($sourcesUsed)) : null;

        if (!empty($ranked) || !empty($alternatives)) {
            Cache::put($cacheKey, [
                'data' => $ranked,
                'alternatives' => $alternatives,
                'source' => $sourceLabel,
            ], self::SEARCH_CACHE_TTL);
        }

        return [
            'success' => true,
            'data' => $ranked,
            'alternatives' => $alternatives,
            'source' => $sourceLabel,
            'normalized_query' => $normalized,
            'network_error' => false,
        ];
    }

    /**
     * Reverse geocoding koordinat -> alamat & wilayah administratif terdekat.
     * Tidak pernah mengarang nama jalan apabila data peta tidak memiliki nama jalan.
     *
     * @return array{success: bool, data: array<string, mixed>|null, source: string|null, network_error: bool}
     */
    public function reverse(float $lat, float $lng): array
    {
        $cacheKey = 'geo_reverse_v2_' . round($lat, 5) . '_' . round($lng, 5);
        $cached = Cache::get($cacheKey);
        if (is_array($cached) && !empty($cached['data'])) {
            return [
                'success' => true,
                'data' => $cached['data'],
                'source' => 'cache',
                'network_error' => false,
            ];
        }

        $hadSuccessResponse = false;
        $hadFailure = false;

        $nominatim = $this->nominatimReverse($lat, $lng);
        if ($nominatim['ok']) {
            $hadSuccessResponse = true;
            if ($nominatim['item'] !== null) {
                Cache::put($cacheKey, ['data' => $nominatim['item']], self::REVERSE_CACHE_TTL);
                return [
                    'success' => true,
                    'data' => $nominatim['item'],
                    'source' => 'nominatim',
                    'network_error' => false,
                ];
            }
        } else {
            $hadFailure = true;
        }

        $photon = $this->photonReverse($lat, $lng);
        if ($photon['ok']) {
            $hadSuccessResponse = true;
            if ($photon['item'] !== null) {
                Cache::put($cacheKey, ['data' => $photon['item']], self::REVERSE_CACHE_TTL);
                return [
                    'success' => true,
                    'data' => $photon['item'],
                    'source' => 'photon',
                    'network_error' => false,
                ];
            }
        } else {
            $hadFailure = true;
        }

        if ($this->isPeliasConfigured()) {
            $pelias = $this->peliasReverse($lat, $lng);
            if ($pelias['ok']) {
                $hadSuccessResponse = true;
                if ($pelias['item'] !== null) {
                    Cache::put($cacheKey, ['data' => $pelias['item']], self::REVERSE_CACHE_TTL);
                    return [
                        'success' => true,
                        'data' => $pelias['item'],
                        'source' => 'pelias',
                        'network_error' => false,
                    ];
                }
            } else {
                $hadFailure = true;
            }
        }

        if (!$hadSuccessResponse && $hadFailure) {
            return [
                'success' => false,
                'data' => null,
                'source' => null,
                'network_error' => true,
            ];
        }

        return [
            'success' => true,
            'data' => null,
            'source' => null,
            'network_error' => false,
        ];
    }

    /**
     * Ambil detail lokasi berdasarkan OSM type/id atau koordinat fallback.
     *
     * @return array{success: bool, data: array<string, mixed>|null, source: string|null, network_error: bool}
     */
    public function details(
        ?string $osmType = null,
        ?string $osmId = null,
        ?float $lat = null,
        ?float $lng = null
    ): array {
        $prefix = match (strtolower(trim((string) $osmType))) {
            'n', 'node' => 'N',
            'w', 'way' => 'W',
            'r', 'relation' => 'R',
            default => null,
        };

        if ($prefix !== null && !empty($osmId) && ctype_digit((string) $osmId)) {
            $osmParam = $prefix . $osmId;
            $cacheKey = 'geo_details_v2_' . $osmParam;
            $cached = Cache::get($cacheKey);
            if (is_array($cached) && !empty($cached['data'])) {
                return [
                    'success' => true,
                    'data' => $cached['data'],
                    'source' => 'cache',
                    'network_error' => false,
                ];
            }

            try {
                $response = Http::timeout($this->timeout())
                    ->withHeaders([
                        'User-Agent' => $this->userAgent(),
                        'Accept-Language' => 'id,en',
                    ])
                    ->get($this->nominatimBase() . '/lookup', [
                        'osm_ids' => $osmParam,
                        'format' => 'json',
                        'addressdetails' => '1',
                        'namedetails' => '1',
                    ]);

                if ($response->successful()) {
                    $items = $response->json();
                    if (is_array($items) && !empty($items[0])) {
                        $mapped = $this->mapNominatim($items[0]);
                        Cache::put($cacheKey, ['data' => $mapped], self::REVERSE_CACHE_TTL);
                        return [
                            'success' => true,
                            'data' => $mapped,
                            'source' => 'nominatim_lookup',
                            'network_error' => false,
                        ];
                    }
                }
            } catch (\Throwable $e) {
                Log::warning('Geocoding Nominatim lookup failed: ' . $e->getMessage());
                if ($lat === null || $lng === null) {
                    return [
                        'success' => false,
                        'data' => null,
                        'source' => null,
                        'network_error' => true,
                    ];
                }
            }
        }

        if ($lat !== null && $lng !== null) {
            return $this->reverse($lat, $lng);
        }

        return [
            'success' => true,
            'data' => null,
            'source' => null,
            'network_error' => false,
        ];
    }

    // ── Provider Requests ────────────────────────────────────────

    /**
     * @param  array<int, string>  $osmTags
     * @return array{ok: bool, items: array<int, array<string, mixed>>}
     */
    private function photonSearch(
        string $query,
        int $limit,
        ?float $lat,
        ?float $lng,
        string $biasScale = '0.35',
        array $osmTags = []
    ): array {
        try {
            $params = [
                'q' => $query,
                'limit' => (string) $limit,
            ];
            if ($lat !== null && $lng !== null) {
                $params['lat'] = (string) $lat;
                $params['lon'] = (string) $lng;
                $params['location_bias_scale'] = $biasScale;
            }

            $queryString = http_build_query($params);
            if (!empty($osmTags)) {
                $queryString .= '&osm_tag=' . urlencode($osmTags[0]);
            }

            $response = Http::timeout($this->timeout())
                ->withHeaders([
                    'User-Agent' => $this->userAgent(),
                    'Accept' => 'application/json',
                ])
                ->get($this->photonBase() . '/api?' . $queryString);

            if ($response->successful()) {
                $data = $response->json();
                $features = is_array($data['features'] ?? null) ? $data['features'] : [];
                return [
                    'ok' => true,
                    'items' => array_map([$this, 'mapPhoton'], $features),
                ];
            }

            Log::warning('Geocoding Photon search non-2xx: HTTP ' . $response->status());
            return ['ok' => $response->status() === 400 || $response->status() === 404, 'items' => []];
        } catch (\Throwable $e) {
            Log::warning('Geocoding Photon search failed: ' . $e->getMessage());
            return ['ok' => false, 'items' => []];
        }
    }

    /**
     * @return array{ok: bool, item: array<string, mixed>|null}
     */
    private function photonReverse(float $lat, float $lng): array
    {
        try {
            $response = Http::timeout($this->timeout())
                ->withHeaders([
                    'User-Agent' => $this->userAgent(),
                    'Accept' => 'application/json',
                ])
                ->get($this->photonBase() . '/reverse', [
                    'lat' => (string) $lat,
                    'lon' => (string) $lng,
                ]);

            if ($response->successful()) {
                $data = $response->json();
                $features = $data['features'] ?? [];
                return [
                    'ok' => true,
                    'item' => !empty($features[0]) ? $this->mapPhoton($features[0]) : null,
                ];
            }

            return ['ok' => $response->status() === 404, 'item' => null];
        } catch (\Throwable $e) {
            Log::warning('Geocoding Photon reverse failed: ' . $e->getMessage());
            return ['ok' => false, 'item' => null];
        }
    }

    /**
     * @return array{ok: bool, items: array<int, array<string, mixed>>}
     */
    private function nominatimSearch(string $query, int $limit, ?float $lat, ?float $lng): array
    {
        try {
            $params = [
                'q' => $query,
                'format' => 'json',
                'addressdetails' => '1',
                'namedetails' => '1',
                'dedupe' => '1',
                'countrycodes' => 'id',
                'limit' => (string) $limit,
            ];

            if ($lat !== null && $lng !== null) {
                $delta = 0.30;
                $params['viewbox'] = sprintf(
                    '%s,%s,%s,%s',
                    $lng - $delta,
                    $lat + $delta,
                    $lng + $delta,
                    $lat - $delta
                );
                // Biarkan bounded=0 agar wilayah/kota lain di Indonesia tetap bisa ditemukan
                $params['bounded'] = '0';
            }

            $response = Http::timeout($this->timeout())
                ->withHeaders([
                    'User-Agent' => $this->userAgent(),
                    'Accept' => 'application/json',
                    'Accept-Language' => 'id,en',
                ])
                ->get($this->nominatimBase() . '/search', $params);

            if ($response->successful()) {
                $data = $response->json();
                return [
                    'ok' => true,
                    'items' => is_array($data) ? array_map([$this, 'mapNominatim'], $data) : [],
                ];
            }

            Log::warning('Geocoding Nominatim search non-2xx: HTTP ' . $response->status());
            return ['ok' => false, 'items' => []];
        } catch (\Throwable $e) {
            Log::warning('Geocoding Nominatim search failed: ' . $e->getMessage());
            return ['ok' => false, 'items' => []];
        }
    }

    /**
     * @return array{ok: bool, item: array<string, mixed>|null}
     */
    private function nominatimReverse(float $lat, float $lng): array
    {
        try {
            $response = Http::timeout($this->timeout())
                ->withHeaders([
                    'User-Agent' => $this->userAgent(),
                    'Accept' => 'application/json',
                    'Accept-Language' => 'id,en',
                ])
                ->get($this->nominatimBase() . '/reverse', [
                    'lat' => (string) $lat,
                    'lon' => (string) $lng,
                    'format' => 'json',
                    'addressdetails' => '1',
                    'namedetails' => '1',
                    'zoom' => '18',
                ]);

            if ($response->successful()) {
                $data = $response->json();
                if (!is_array($data) || isset($data['error'])) {
                    return ['ok' => true, 'item' => null];
                }
                return ['ok' => true, 'item' => $this->mapNominatim($data)];
            }

            return ['ok' => false, 'item' => null];
        } catch (\Throwable $e) {
            Log::warning('Geocoding Nominatim reverse failed: ' . $e->getMessage());
            return ['ok' => false, 'item' => null];
        }
    }

    /**
     * @return array{ok: bool, items: array<int, array<string, mixed>>}
     */
    private function peliasSearch(string $query, int $limit, ?float $lat, ?float $lng, bool $autocomplete): array
    {
        $baseUrl = (string) config('services.geocoding.pelias.base_url', '');
        if ($baseUrl === '') {
            return ['ok' => true, 'items' => []];
        }

        try {
            $endpoint = $autocomplete ? '/v1/autocomplete' : '/v1/search';
            $params = [
                'text' => $query,
                'size' => (string) $limit,
                'boundary.country' => 'IDN',
            ];
            if ($lat !== null && $lng !== null) {
                $params['focus.point.lat'] = (string) $lat;
                $params['focus.point.lon'] = (string) $lng;
            }
            $apiKey = (string) config('services.geocoding.pelias.api_key', '');
            if ($apiKey !== '') {
                $params['api_key'] = $apiKey;
            }

            $response = Http::timeout($this->timeout())
                ->withHeaders([
                    'User-Agent' => $this->userAgent(),
                    'Accept' => 'application/json',
                ])
                ->get($baseUrl . $endpoint, $params);

            if ($response->successful()) {
                $data = $response->json();
                $features = is_array($data['features'] ?? null) ? $data['features'] : [];
                return [
                    'ok' => true,
                    'items' => array_map([$this, 'mapPelias'], $features),
                ];
            }

            return ['ok' => false, 'items' => []];
        } catch (\Throwable $e) {
            Log::warning('Geocoding Pelias search failed: ' . $e->getMessage());
            return ['ok' => false, 'items' => []];
        }
    }

    /**
     * @return array{ok: bool, item: array<string, mixed>|null}
     */
    private function peliasReverse(float $lat, float $lng): array
    {
        $baseUrl = (string) config('services.geocoding.pelias.base_url', '');
        if ($baseUrl === '') {
            return ['ok' => true, 'item' => null];
        }

        try {
            $params = [
                'point.lat' => (string) $lat,
                'point.lon' => (string) $lng,
                'size' => '1',
            ];
            $apiKey = (string) config('services.geocoding.pelias.api_key', '');
            if ($apiKey !== '') {
                $params['api_key'] = $apiKey;
            }

            $response = Http::timeout($this->timeout())
                ->withHeaders([
                    'User-Agent' => $this->userAgent(),
                    'Accept' => 'application/json',
                ])
                ->get($baseUrl . '/v1/reverse', $params);

            if ($response->successful()) {
                $data = $response->json();
                $features = $data['features'] ?? [];
                return [
                    'ok' => true,
                    'item' => !empty($features[0]) ? $this->mapPelias($features[0]) : null,
                ];
            }

            return ['ok' => false, 'item' => null];
        } catch (\Throwable $e) {
            Log::warning('Geocoding Pelias reverse failed: ' . $e->getMessage());
            return ['ok' => false, 'item' => null];
        }
    }

    // ── Mappers ──────────────────────────────────────────────────

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function mapNominatim(array $data): array
    {
        $addr = is_array($data['address'] ?? null) ? $data['address'] : [];

        $province = $addr['state'] ?? $addr['province'] ?? null;
        $county = $addr['county'] ?? null;
        $district = $addr['municipality']
            ?? $addr['city_district']
            ?? $addr['district']
            ?? $addr['subdistrict']
            ?? $addr['suburb']
            ?? null;
        $city = $addr['city'] ?? $addr['town'] ?? $county ?? null;

        if (!empty($county) && !empty($district) && !empty($city) && strcasecmp((string) $city, (string) $district) === 0) {
            $city = $county;
        }
        if (empty($city) && !empty($county)) {
            $city = $county;
        }

        $village = $addr['village']
            ?? $addr['suburb']
            ?? $addr['quarter']
            ?? $addr['hamlet']
            ?? $addr['neighbourhood']
            ?? null;

        $neighbourhood = $addr['neighbourhood'] ?? $addr['residential'] ?? $addr['quarter'] ?? null;

        // Tangkap nama jalan utama, jalan kecil, gang, jalan perumahan, atau pedestrian
        $street = $addr['road']
            ?? $addr['pedestrian']
            ?? $addr['living_street']
            ?? $addr['footway']
            ?? $addr['path']
            ?? $addr['alley']
            ?? $addr['residential']
            ?? null;

        $rawName = $data['name']
            ?? $addr['university']
            ?? $addr['college']
            ?? $addr['school']
            ?? $addr['hospital']
            ?? $addr['clinic']
            ?? $addr['townhall']
            ?? $addr['government']
            ?? $addr['aeroway']
            ?? $addr['tourism']
            ?? $addr['leisure']
            ?? $addr['railway']
            ?? $addr['mall']
            ?? $addr['amenity']
            ?? $addr['building']
            ?? $addr['shop']
            ?? $addr['office']
            ?? null;

        $poiName = null;
        if (is_string($rawName) && trim($rawName) !== '') {
            if ($street === null || strcasecmp(trim($rawName), trim((string) $street)) !== 0) {
                $poiName = trim($rawName);
            }
        }

        $houseNumber = $addr['house_number'] ?? null;
        $postalCode = $addr['postcode'] ?? null;
        $country = $addr['country'] ?? 'Indonesia';
        $osmClass = (string) ($data['class'] ?? '');
        $osmTypeTag = (string) ($data['type'] ?? '');
        $osmHint = trim("{$osmClass}:{$osmTypeTag}", ':');

        $formatted = $this->composeFormattedAddress(
            poiName: $poiName,
            street: $street,
            houseNumber: $houseNumber,
            neighbourhood: $neighbourhood,
            village: $village,
            district: $district,
            city: $city,
            province: $province,
            postalCode: $postalCode,
            fallback: (string) ($data['display_name'] ?? '')
        );

        return [
            'place_id' => isset($data['place_id']) ? (string) $data['place_id'] : null,
            'osm_type' => $data['osm_type'] ?? null,
            'osm_id' => isset($data['osm_id']) ? (string) $data['osm_id'] : null,
            'formatted_address' => $formatted,
            'house_number' => $houseNumber,
            'street_name' => $street,
            'neighbourhood' => $neighbourhood,
            'village' => $village,
            'district' => $district,
            'city' => $city,
            'province' => $province,
            'postal_code' => $postalCode,
            'country' => $country,
            'latitude' => (float) ($data['lat'] ?? 0),
            'longitude' => (float) ($data['lon'] ?? 0),
            'location_source' => 'provider',
            'has_street_name' => !empty($street),
            'poi_name' => $poiName,
            'osm_hint' => $osmHint,
            'category' => $this->detectCategory($poiName, trim("{$osmTypeTag} {$osmClass}")),
        ];
    }

    /**
     * @param  array<string, mixed>  $feature
     * @return array<string, mixed>
     */
    private function mapPhoton(array $feature): array
    {
        $props = is_array($feature['properties'] ?? null) ? $feature['properties'] : [];
        $coords = is_array($feature['geometry']['coordinates'] ?? null) ? $feature['geometry']['coordinates'] : [0, 0];

        $longitude = isset($coords[0]) ? (float) $coords[0] : 0.0;
        $latitude = isset($coords[1]) ? (float) $coords[1] : 0.0;

        $name = $this->cleanString($props['name'] ?? null);
        $street = $this->cleanString($props['street'] ?? null);
        $houseNumber = $this->cleanString($props['housenumber'] ?? null);
        $osmValue = $this->cleanString($props['osm_value'] ?? ($props['type'] ?? null));

        // Pada hasil Photon bertipe jalan/highway/street, `name` kerap berisi nama jalan sementara `street` null
        $typeLower = strtolower((string) ($props['type'] ?? ''));
        $osmKeyLower = strtolower((string) ($props['osm_key'] ?? ''));
        if ($street === null && $name !== null && ($typeLower === 'street' || $osmKeyLower === 'highway' || $this->looksLikeRoadName($name))) {
            $street = $name;
        }

        $neighbourhood = $this->cleanString($props['neighbourhood'] ?? null);
        $village = $this->cleanString($props['locality'] ?? ($props['village'] ?? ($props['suburb'] ?? $neighbourhood)));
        $district = $this->cleanString($props['district'] ?? null);
        $county = $this->cleanString($props['county'] ?? null);
        $city = $this->cleanString($props['city'] ?? ($props['town'] ?? $county));
        if ($county !== null && $district !== null && $city !== null && strcasecmp($city, $district) === 0) {
            $city = $county;
        }
        if ($city === null && $county !== null) {
            $city = $county;
        }
        $province = $this->cleanString($props['state'] ?? null);
        $postalCode = $this->cleanString($props['postcode'] ?? null);
        $country = $this->cleanString($props['country'] ?? null) ?? 'Indonesia';

        $poiName = null;
        if ($name !== null && ($street === null || strcasecmp($name, $street) !== 0)) {
            $poiName = $name;
        }

        $formatted = $this->composeFormattedAddress(
            poiName: $poiName,
            street: $street,
            houseNumber: $houseNumber,
            neighbourhood: $neighbourhood,
            village: $village,
            district: $district,
            city: $city,
            province: $province,
            postalCode: $postalCode,
            fallback: $name ?? 'Titik Lokasi'
        );

        return [
            'place_id' => isset($props['osm_id']) ? (string) $props['osm_id'] : null,
            'osm_type' => $props['osm_type'] ?? null,
            'osm_id' => isset($props['osm_id']) ? (string) $props['osm_id'] : null,
            'formatted_address' => $formatted,
            'house_number' => $houseNumber,
            'street_name' => $street,
            'neighbourhood' => $neighbourhood,
            'village' => $village,
            'district' => $district,
            'city' => $city,
            'province' => $province,
            'postal_code' => $postalCode,
            'country' => $country,
            'latitude' => $latitude,
            'longitude' => $longitude,
            'location_source' => 'provider',
            'has_street_name' => $street !== null,
            'poi_name' => $poiName,
            'osm_hint' => trim("{$osmKeyLower}:" . strtolower((string) ($osmValue ?? '')), ':'),
            'category' => $this->detectCategory($poiName, trim(($osmValue ?? '') . ' ' . $osmKeyLower)),
        ];
    }

    /**
     * @param  array<string, mixed>  $feature
     * @return array<string, mixed>
     */
    private function mapPelias(array $feature): array
    {
        $props = is_array($feature['properties'] ?? null) ? $feature['properties'] : [];
        $coords = is_array($feature['geometry']['coordinates'] ?? null) ? $feature['geometry']['coordinates'] : [0, 0];

        $street = $this->cleanString($props['street'] ?? null);
        $name = $this->cleanString($props['name'] ?? null);
        if ($street === null && $name !== null && $this->looksLikeRoadName($name)) {
            $street = $name;
        }

        $houseNumber = $this->cleanString($props['housenumber'] ?? null);
        $neighbourhood = $this->cleanString($props['neighbourhood'] ?? null);
        $village = $this->cleanString($props['locality'] ?? $neighbourhood);
        $district = $this->cleanString($props['localadmin'] ?? ($props['borough'] ?? null));
        $city = $this->cleanString($props['county'] ?? ($props['locality'] ?? null));
        $province = $this->cleanString($props['region'] ?? null);
        $postalCode = $this->cleanString($props['postalcode'] ?? null);
        $country = $this->cleanString($props['country'] ?? null) ?? 'Indonesia';
        $poiName = ($name !== null && ($street === null || strcasecmp($name, $street) !== 0)) ? $name : null;

        return [
            'place_id' => $this->cleanString($props['id'] ?? null),
            'osm_type' => null,
            'osm_id' => null,
            'formatted_address' => $this->cleanString($props['label'] ?? null) ?? $this->composeFormattedAddress(
                $poiName, $street, $houseNumber, $neighbourhood, $village, $district, $city, $province, $postalCode, $name ?? ''
            ),
            'house_number' => $houseNumber,
            'street_name' => $street,
            'neighbourhood' => $neighbourhood,
            'village' => $village,
            'district' => $district,
            'city' => $city,
            'province' => $province,
            'postal_code' => $postalCode,
            'country' => $country,
            'latitude' => isset($coords[1]) ? (float) $coords[1] : 0.0,
            'longitude' => isset($coords[0]) ? (float) $coords[0] : 0.0,
            'location_source' => 'provider',
            'has_street_name' => $street !== null,
            'poi_name' => $poiName,
            'category' => $this->detectCategory($poiName, (string) ($props['layer'] ?? '')),
        ];
    }

    // ── Helpers ──────────────────────────────────────────────────

    /**
     * @param  array<int, array<string, mixed>>  $results
     */
    private function hasStreetMatch(array $results): bool
    {
        foreach ($results as $item) {
            if (!empty($item['street_name'])) {
                return true;
            }
        }
        return false;
    }

    private function looksLikeRoadName(string $name): bool
    {
        return (bool) preg_match('/^(?:jl\.?|jln\.?|jalan|gg\.?|gang|perum\.?|perumahan|komp\.?|kompleks|blok)\b/iu', trim($name));
    }

    private function composeFormattedAddress(
        ?string $poiName,
        ?string $street,
        ?string $houseNumber,
        ?string $neighbourhood,
        ?string $village,
        ?string $district,
        ?string $city,
        ?string $province,
        ?string $postalCode,
        string $fallback
    ): string {
        $parts = [];

        if ($poiName !== null && $poiName !== '') {
            $parts[] = $poiName;
        }

        if ($street !== null && $street !== '') {
            $streetLine = ($houseNumber !== null && $houseNumber !== '' && !str_contains(strtolower($street), 'no.'))
                ? "{$street} No. {$houseNumber}"
                : $street;
            $parts[] = $streetLine;
        }

        if ($neighbourhood !== null && $neighbourhood !== '' && strcasecmp($neighbourhood, (string) $village) !== 0) {
            $parts[] = $neighbourhood;
        }

        if ($village !== null && $village !== '') {
            $parts[] = $village;
        }

        if ($district !== null && $district !== '') {
            $parts[] = str_starts_with(strtolower($district), 'kec') ? $district : "Kec. {$district}";
        }

        if ($city !== null && $city !== '') {
            $parts[] = $city;
        }

        if ($province !== null && $province !== '') {
            $parts[] = $province;
        }

        if ($postalCode !== null && $postalCode !== '') {
            $parts[] = $postalCode;
        }

        $uniqueParts = [];
        foreach ($parts as $p) {
            $already = false;
            foreach ($uniqueParts as $u) {
                if (strcasecmp($u, $p) === 0) {
                    $already = true;
                    break;
                }
            }
            if (!$already) {
                $uniqueParts[] = $p;
            }
        }

        return !empty($uniqueParts) ? implode(', ', $uniqueParts) : $fallback;
    }

    private function detectCategory(?string $poiName, string $hint): ?string
    {
        $catHint = strtolower(trim($hint . ' ' . ($poiName ?? '')));
        if ($catHint === '') {
            return null;
        }

        if (preg_match('/universitas|kampus|institut|sekolah|politeknik|untag|akademi|stikes|university|college|school|\bsman?\b|\bsmkn?\b|\bsmpn?\b|\bsdn?\b/', $catHint)) {
            return 'KAMPUS / PENDIDIKAN';
        }
        if (preg_match('/hospital|rumah sakit|rsud|klinik|puskesmas|apotek|clinic|pharmacy|doctors/', $catHint)) {
            return 'KESEHATAN';
        }
        if (preg_match('/government|townhall|courthouse|post_office|police|kantor kecamatan|kantor kelurahan|kantor desa|balai desa|balai kota|kantor pos|polsek|polres|balaikota|pemkot|pemkab|kecamatan|kelurahan/', $catHint)) {
            return 'PEMERINTAHAN & PUBLIK';
        }
        if (preg_match('/bus_station|train_station|station|aerodrome|ferry_terminal|bus_stop|terminal|stasiun|bandara|bandar udara|pelabuhan|halte/', $catHint)) {
            return 'TRANSPORTASI';
        }
        if (preg_match('/warehouse|industrial|gudang|kawasan industri|pabrik|ekspedisi|logistik/', $catHint)) {
            return 'INDUSTRI & GUDANG';
        }
        if (preg_match('/mall|plaza|department_store|supermarket|convenience|market|pasar|alfamart|indomaret|minimarket|toko|shop/', $catHint)) {
            return 'PERBELANJAAN & RETAIL';
        }
        if (preg_match('/hotel|guest_house|resort|hostel|penginapan|wisma/', $catHint)) {
            return 'PERHOTELAN & PENGINAPAN';
        }
        if (preg_match('/attraction|museum|zoo|theme_park|wisata|monumen|kebun binatang|alun-alun|park|pantai/', $catHint)) {
            return 'WISATA & REKREASI';
        }
        if (preg_match('/restaurant|fast_food|cafe|restoran|rumah makan|warung|kafe/', $catHint)) {
            return 'KULINER';
        }
        if (preg_match('/office|commercial|gedung|kantor|menara|\bbank\b|\batm\b/', $catHint)) {
            return 'PERKANTORAN & BISNIS';
        }
        if (preg_match('/mosque|church|place_of_worship|masjid|gereja|pura|vihara|klenteng/', $catHint)) {
            return 'TEMPAT IBADAH';
        }
        if (preg_match('/apartemen|apartments|residence|perumahan|kompleks|residential/', $catHint)) {
            return 'HUNIAN / PERUMAHAN';
        }

        return $poiName !== null ? 'TEMPAT / POI' : null;
    }

    /**
     * @return array{ok: bool, items: array<int, array<string, mixed>>}
     */
    private function geoapifySearch(string $query, int $limit, ?float $lat, ?float $lng): array
    {
        $apiKey = (string) config('services.geocoding.geoapify.api_key', '');
        if ($apiKey === '') {
            return ['ok' => true, 'items' => []];
        }

        try {
            $params = [
                'text' => $query,
                'limit' => (string) $limit,
                'filter' => 'countrycode:id',
                'lang' => 'id',
                'apiKey' => $apiKey,
            ];
            if ($lat !== null && $lng !== null) {
                $params['bias'] = "proximity:{$lng},{$lat}";
            }

            $response = Http::timeout($this->timeout())
                ->get('https://api.geoapify.com/v1/geocode/autocomplete', $params);

            if ($response->successful()) {
                $data = $response->json();
                $features = is_array($data['features'] ?? null) ? $data['features'] : [];
                $items = [];
                foreach ($features as $feature) {
                    $props = is_array($feature['properties'] ?? null) ? $feature['properties'] : [];
                    $fLat = isset($props['lat']) ? (float) $props['lat'] : 0.0;
                    $fLng = isset($props['lon']) ? (float) $props['lon'] : 0.0;
                    if (!$this->normalizer->hasValidCoordinates($fLat, $fLng)) {
                        continue;
                    }
                    $name = $this->cleanString($props['name'] ?? null);
                    $street = $this->cleanString($props['street'] ?? null);
                    $poiName = ($name !== null && ($street === null || strcasecmp($name, $street) !== 0)) ? $name : null;
                    $items[] = [
                        'place_id' => $this->cleanString($props['place_id'] ?? null),
                        'osm_type' => null,
                        'osm_id' => null,
                        'formatted_address' => $this->cleanString($props['formatted'] ?? null) ?? ($name ?? ''),
                        'house_number' => $this->cleanString($props['housenumber'] ?? null),
                        'street_name' => $street,
                        'neighbourhood' => $this->cleanString($props['suburb'] ?? null),
                        'village' => $this->cleanString($props['village'] ?? ($props['suburb'] ?? null)),
                        'district' => $this->cleanString($props['district'] ?? ($props['city_district'] ?? null)),
                        'city' => $this->cleanString($props['city'] ?? ($props['county'] ?? null)),
                        'province' => $this->cleanString($props['state'] ?? null),
                        'postal_code' => $this->cleanString($props['postcode'] ?? null),
                        'country' => $this->cleanString($props['country'] ?? null) ?? 'Indonesia',
                        'latitude' => $fLat,
                        'longitude' => $fLng,
                        'location_source' => 'provider',
                        'has_street_name' => $street !== null,
                        'poi_name' => $poiName,
                        'category' => $this->detectCategory($poiName, (string) ($props['result_type'] ?? '')),
                    ];
                }
                return ['ok' => true, 'items' => $items];
            }

            return ['ok' => false, 'items' => []];
        } catch (\Throwable $e) {
            Log::warning('Geocoding Geoapify search failed: ' . $e->getMessage());
            return ['ok' => false, 'items' => []];
        }
    }

    private function isGeoapifyConfigured(): bool
    {
        return (bool) config('services.geocoding.geoapify.enabled', false)
            && (string) config('services.geocoding.geoapify.api_key', '') !== '';
    }

    private function cleanString(mixed $value): ?string
    {
        if (!is_string($value)) {
            return null;
        }
        $trimmed = trim($value);
        return $trimmed !== '' ? $trimmed : null;
    }

    private function isPeliasConfigured(): bool
    {
        return (bool) config('services.geocoding.pelias.enabled', false)
            && (string) config('services.geocoding.pelias.base_url', '') !== '';
    }

    private function nominatimBase(): string
    {
        return rtrim((string) config('services.geocoding.nominatim_base_url', 'https://nominatim.openstreetmap.org'), '/');
    }

    private function photonBase(): string
    {
        return rtrim((string) config('services.geocoding.photon_base_url', 'https://photon.komoot.io'), '/');
    }

    private function userAgent(): string
    {
        return (string) config('services.geocoding.user_agent', 'CityCourierBackend/1.0 (https://www.neonflux.my.id)');
    }

    private function timeout(): int
    {
        return max(3, (int) config('services.geocoding.timeout_seconds', 15));
    }
}
