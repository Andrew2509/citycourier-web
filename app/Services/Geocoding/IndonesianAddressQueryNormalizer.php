<?php

namespace App\Services\Geocoding;

/**
 * Normalizer, pembentuk variasi query pencarian alamat Indonesia,
 * deduplikator multi-provider, dan scorer relevansi/kelengkapan.
 */
class IndonesianAddressQueryNormalizer
{
    private const STOPWORDS = [
        'indonesia', 'jawa', 'kota', 'kabupaten', 'kecamatan', 'kelurahan',
        'desa', 'no', 'nomor', 'rt', 'rw', 'blok', 'block', 'jalan', 'gang',
        'perumahan', 'kompleks', 'dusun', 'kampung',
    ];

    /**
     * Normalisasi query input tanpa menghilangkan angka jalan, nomor gang,
     * nomor rumah, atau angka Romawi (I, II, III, IV, dst.).
     */
    public function normalize(string $raw): string
    {
        $text = trim($raw);
        if ($text === '') {
            return '';
        }

        // Rapikan koma dan spasi berlebih sambil menjaga titik pada nomor/kata terlebih dulu
        $text = preg_replace('/\s*,\s*/u', ', ', $text) ?? $text;
        $text = preg_replace('/\s+/u', ' ', $text) ?? $text;

        // Ekspansi singkatan alamat Indonesia (case-insensitive, word boundary)
        $replacements = [
            '/\bjl\.?(?=\s|$)/iu' => 'Jalan',
            '/\bjln\.?(?=\s|$)/iu' => 'Jalan',
            '/\bgg\.?(?=\s|$)/iu' => 'Gang',
            '/\bperum\.?(?=\s|$)/iu' => 'Perumahan',
            '/\bkomp\.?(?=\s|$)/iu' => 'Kompleks',
            '/\bkomplek\b/iu' => 'Kompleks',
            '/\bkel\.?(?=\s|$)/iu' => 'Kelurahan',
            '/\bkec\.?(?=\s|$)/iu' => 'Kecamatan',
            '/\bkab\.?(?=\s|$)/iu' => 'Kabupaten',
            '/\bkp\.?(?=\s|$)/iu' => 'Kampung',
            '/\bds\.?(?=\s|$)/iu' => 'Desa',
            '/\bdsn\.?(?=\s|$)/iu' => 'Dusun',
            '/\bbl\.?(?=\s+\w)/iu' => 'Blok',
            '/\bno\.(?=\s*\d)/iu' => 'No.',
        ];

        foreach ($replacements as $pattern => $replacement) {
            $text = preg_replace($pattern, $replacement, $text) ?? $text;
        }

        // Bersihkan koma berlebih di awal/akhir
        $text = preg_replace('/\s+,/u', ',', $text) ?? $text;
        $text = preg_replace('/,{2,}/u', ',', $text) ?? $text;
        $text = preg_replace('/\s+/u', ' ', $text) ?? $text;

        return trim($text, " \t\n\r\0\x0B,");
    }

    /**
     * Hasilkan daftar variasi query yang terurut dari paling spesifik ke fallback wajar.
     *
     * @return array<int, string>
     */
    public function buildSearchVariants(string $raw): array
    {
        $normalized = $this->normalize($raw);
        if ($normalized === '') {
            return [];
        }

        $variants = [$normalized];

        // Variasi 2: Hapus "No. 45" / "Nomor 45" agar pencarian nama jalan di OSM tetap kena
        // saat nomor rumah spesifik belum terpetakan di database OSM.
        $withoutHouseNo = preg_replace('/\b(?:No\.?|Nomor)\s*\d+[A-Za-z]?(?:-\d+[A-Za-z]?)?\b/iu', '', $normalized) ?? $normalized;
        $withoutHouseNo = $this->cleanPunctuation($withoutHouseNo);
        if ($withoutHouseNo !== '' && strcasecmp($withoutHouseNo, $normalized) !== 0) {
            $variants[] = $withoutHouseNo;
        }

        // Variasi 3: Hilangkan prefix administratif (Kelurahan/Kecamatan/Kabupaten) yang
        // di indeks OSM sering tersimpan tanpa kata awalan tersebut.
        $parts = array_values(array_filter(array_map('trim', explode(',', $withoutHouseNo)), fn ($p) => $p !== ''));
        if (count($parts) >= 2) {
            $cleanParts = array_map(function (string $part) {
                $stripped = preg_replace('/\b(?:Kelurahan|Kecamatan|Kabupaten|Kota|Desa|Dusun)\s+/iu', '', $part) ?? $part;
                return trim($stripped);
            }, $parts);
            $cleanParts = array_values(array_filter($cleanParts, fn ($p) => $p !== ''));
            if (!empty($cleanParts)) {
                $adminClean = implode(', ', $cleanParts);
                if (!in_array(strtolower($adminClean), array_map('strtolower', $variants), true)) {
                    $variants[] = $adminClean;
                }
            }

            // Variasi 4: Bagian utama jalan/gang/perumahan + bagian wilayah terakhir
            if (count($cleanParts) >= 3) {
                $compact = $cleanParts[0] . ', ' . $cleanParts[count($cleanParts) - 1];
                if (!in_array(strtolower($compact), array_map('strtolower', $variants), true)) {
                    $variants[] = $compact;
                }
            }
        }

        return array_slice($variants, 0, 3);
    }

    public function isStreetOrDetailedQuery(string $raw): bool
    {
        $normalized = strtolower($this->normalize($raw));

        return (bool) preg_match(
            '/\b(jalan|gang|perumahan|kompleks|dusun|kampung|blok|kavling|no\.?|nomor|[ivx]{2,4})\b|\d+/iu',
            $normalized
        );
    }

    /**
     * Ekstrak token bermakna untuk penilaian relevansi.
     *
     * @return array<int, string>
     */
    public function extractMeaningfulTokens(string $raw): array
    {
        $normalized = strtolower($this->normalize($raw));
        $tokens = preg_split('/[\s,.\-\/]+/u', $normalized, -1, PREG_SPLIT_NO_EMPTY) ?: [];

        $meaningful = [];
        foreach ($tokens as $token) {
            if (strlen($token) < 2 && !is_numeric($token)) {
                continue;
            }
            if (in_array($token, self::STOPWORDS, true)) {
                continue;
            }
            $meaningful[] = $token;
        }

        return array_values(array_unique($meaningful));
    }

    /**
     * Gabungkan duplikat hasil pencarian lintas provider dan perkaya field kosong.
     *
     * @param  array<int, array<string, mixed>>  $candidates
     * @return array<int, array<string, mixed>>
     */
    public function deduplicateAndEnrich(array $candidates): array
    {
        $buckets = [];

        foreach ($candidates as $candidate) {
            $lat = (float) ($candidate['latitude'] ?? 0);
            $lng = (float) ($candidate['longitude'] ?? 0);
            if ($lat === 0.0 && $lng === 0.0) {
                continue;
            }

            $osmKey = (!empty($candidate['osm_type']) && !empty($candidate['osm_id']))
                ? strtolower((string) $candidate['osm_type']) . ':' . (string) $candidate['osm_id']
                : null;

            $nameKey = strtolower(trim((string) ($candidate['street_name'] ?? $candidate['poi_name'] ?? '')));
            $coordKey = round($lat, 4) . ',' . round($lng, 4) . '|' . $nameKey;

            $matchedIndex = null;
            foreach ($buckets as $idx => $existing) {
                if ($osmKey !== null && ($existing['_osm_key'] ?? null) === $osmKey) {
                    $matchedIndex = $idx;
                    break;
                }
                if ($existing['_coord_key'] === $coordKey) {
                    $matchedIndex = $idx;
                    break;
                }
                // Cocok jika jarak < ~35m dan nama jalan/POI sama atau salah satunya kosong
                if ($this->haversineKm($lat, $lng, (float) $existing['latitude'], (float) $existing['longitude']) < 0.035) {
                    $existingName = strtolower(trim((string) ($existing['street_name'] ?? $existing['poi_name'] ?? '')));
                    if ($existingName === '' || $nameKey === '' || $existingName === $nameKey) {
                        $matchedIndex = $idx;
                        break;
                    }
                }
            }

            if ($matchedIndex === null) {
                $candidate['_osm_key'] = $osmKey;
                $candidate['_coord_key'] = $coordKey;
                $buckets[] = $candidate;
            } else {
                $buckets[$matchedIndex] = $this->mergeAddressFields($buckets[$matchedIndex], $candidate);
            }
        }

        return array_map(function (array $item) {
            unset($item['_osm_key'], $item['_coord_key']);
            return $item;
        }, $buckets);
    }

    /**
     * Filter hasil yang tidak relevan dan urutkan berdasarkan relevansi, kelengkapan,
     * serta bias lokasi tanpa mengunci wilayah lain.
     *
     * @param  array<int, array<string, mixed>>  $candidates
     * @return array<int, array<string, mixed>>
     */
    public function filterAndRank(
        array $candidates,
        string $rawQuery,
        ?float $biasLat,
        ?float $biasLng,
        int $limit
    ): array {
        $normalizedQuery = strtolower($this->normalize($rawQuery));
        $tokens = $this->extractMeaningfulTokens($rawQuery);
        $wantsStreet = $this->isStreetOrDetailedQuery($rawQuery);

        $scored = [];
        foreach ($candidates as $candidate) {
            $score = $this->scoreCandidate($candidate, $normalizedQuery, $tokens, $wantsStreet, $biasLat, $biasLng);
            if ($score === null) {
                continue;
            }
            $candidate['_score'] = $score;
            $scored[] = $candidate;
        }

        usort($scored, fn (array $a, array $b) => ($b['_score'] <=> $a['_score']));

        $result = [];
        foreach (array_slice($scored, 0, $limit) as $item) {
            unset($item['_score']);
            $result[] = $item;
        }

        return $result;
    }

    /**
     * Hitung skor relevansi kandidat, atau null jika sama sekali tidak cocok dengan kata kunci.
     *
     * @param  array<string, mixed>  $candidate
     * @param  array<int, string>  $tokens
     */
    private function scoreCandidate(
        array $candidate,
        string $normalizedQuery,
        array $tokens,
        bool $wantsStreet,
        ?float $biasLat,
        ?float $biasLng
    ): ?float {
        $street = strtolower((string) ($candidate['street_name'] ?? ''));
        $poi = strtolower((string) ($candidate['poi_name'] ?? ''));
        $house = strtolower((string) ($candidate['house_number'] ?? ''));
        $neighbourhood = strtolower((string) ($candidate['neighbourhood'] ?? ''));
        $village = strtolower((string) ($candidate['village'] ?? ''));
        $district = strtolower((string) ($candidate['district'] ?? ''));
        $city = strtolower((string) ($candidate['city'] ?? ''));
        $province = strtolower((string) ($candidate['province'] ?? ''));
        $postal = strtolower((string) ($candidate['postal_code'] ?? ''));
        $formatted = strtolower((string) ($candidate['formatted_address'] ?? ''));

        $haystack = trim(implode(' ', array_filter([
            $street, $poi, $house, $neighbourhood, $village, $district, $city, $province, $postal, $formatted,
        ])));

        if ($haystack === '') {
            return null;
        }

        $score = 0.0;

        // Pastikan kandidat benar-benar relevan terhadap token bermakna
        if (!empty($tokens)) {
            $matchedTokens = 0;
            $streetOrPoiMatched = 0;

            foreach ($tokens as $token) {
                $inHaystack = str_contains($haystack, $token);
                if ($inHaystack) {
                    $matchedTokens++;
                }
                if (
                    ($street !== '' && str_contains($street, $token)) ||
                    ($poi !== '' && str_contains($poi, $token)) ||
                    ($neighbourhood !== '' && str_contains($neighbourhood, $token))
                ) {
                    $streetOrPoiMatched++;
                }
            }

            if ($matchedTokens === 0) {
                return null;
            }

            $ratio = $matchedTokens / count($tokens);
            $score += $ratio * 60.0;
            $score += $streetOrPoiMatched * 18.0;

            // Prioritaskan hasil yang memang memiliki nama jalan/gang/perumahan saat user mencari jalan
            if ($wantsStreet && $street !== '') {
                $score += 20.0;
            }
            if ($house !== '' && in_array($house, $tokens, true)) {
                $score += 15.0;
            }
        }

        // Exact / prefix match bonus
        $primaryLabel = $street !== '' ? $street : $poi;
        if ($primaryLabel !== '' && $normalizedQuery !== '') {
            if ($primaryLabel === $normalizedQuery) {
                $score += 35.0;
            } elseif (str_starts_with($primaryLabel, $normalizedQuery) || str_contains($normalizedQuery, $primaryLabel)) {
                $score += 20.0;
            }
        }

        // Kelengkapan informasi wilayah
        foreach (['street_name', 'village', 'district', 'city', 'province', 'postal_code'] as $field) {
            if (!empty($candidate[$field])) {
                $score += 2.5;
            }
        }

        // Prioritaskan hasil di Indonesia jika informasi country tersedia
        $country = strtolower((string) ($candidate['country'] ?? ''));
        if ($country === '' || str_contains($country, 'indonesia')) {
            $score += 10.0;
        } else {
            $score -= 25.0;
        }

        // Location bias lembut berdasarkan posisi peta/pengguna (tanpa membatasi kota lain)
        if ($biasLat !== null && $biasLng !== null) {
            $lat = (float) ($candidate['latitude'] ?? 0);
            $lng = (float) ($candidate['longitude'] ?? 0);
            if ($lat !== 0.0 || $lng !== 0.0) {
                $distanceKm = $this->haversineKm($biasLat, $biasLng, $lat, $lng);
                $score += 15.0 / (1.0 + ($distanceKm / 15.0));
            }
        }

        return $score;
    }

    /**
     * @param  array<string, mixed>  $base
     * @param  array<string, mixed>  $incoming
     * @return array<string, mixed>
     */
    private function mergeAddressFields(array $base, array $incoming): array
    {
        $fields = [
            'place_id', 'osm_type', 'osm_id', 'house_number', 'street_name',
            'neighbourhood', 'village', 'district', 'city', 'province',
            'postal_code', 'country', 'poi_name', 'category',
        ];

        foreach ($fields as $field) {
            if (empty($base[$field]) && !empty($incoming[$field])) {
                $base[$field] = $incoming[$field];
            }
        }

        $baseFormatted = (string) ($base['formatted_address'] ?? '');
        $incomingFormatted = (string) ($incoming['formatted_address'] ?? '');
        if (strlen($incomingFormatted) > strlen($baseFormatted)) {
            $base['formatted_address'] = $incomingFormatted;
        }

        $base['has_street_name'] = !empty($base['street_name']);

        return $base;
    }

    private function cleanPunctuation(string $value): string
    {
        $value = preg_replace('/\s*,\s*/u', ', ', $value) ?? $value;
        $value = preg_replace('/,{2,}/u', ',', $value) ?? $value;
        $value = preg_replace('/\s+/u', ' ', $value) ?? $value;

        return trim($value, " \t\n\r\0\x0B,");
    }

    private function haversineKm(float $lat1, float $lng1, float $lat2, float $lng2): float
    {
        $earthRadiusKm = 6371.0;
        $dLat = deg2rad($lat2 - $lat1);
        $dLng = deg2rad($lng2 - $lng1);

        $a = sin($dLat / 2) ** 2 +
            cos(deg2rad($lat1)) * cos(deg2rad($lat2)) * sin($dLng / 2) ** 2;

        return 2 * $earthRadiusKm * asin(min(1.0, sqrt($a)));
    }
}
