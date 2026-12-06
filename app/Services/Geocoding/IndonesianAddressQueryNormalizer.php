<?php

namespace App\Services\Geocoding;

/**
 * Normalizer, pembentuk variasi query pencarian alamat & POI Indonesia
 * (termasuk singkatan universitas/fasilitas umum, kategori, koreksi typo fuzzy),
 * deduplikator multi-provider, dan scorer relevansi/kelengkapan.
 */
class IndonesianAddressQueryNormalizer
{
    private const STOPWORDS = [
        'jawa', 'kota', 'kabupaten', 'kecamatan', 'kelurahan',
        'desa', 'no', 'nomor', 'rt', 'rw', 'blok', 'block', 'jalan', 'gang',
        'perumahan', 'kompleks', 'dusun', 'kampung', 'terdekat', 'sekitar',
        'dekat', 'sini', 'di', 'ke', 'dan', 'atau', 'yang',
    ];

    /**
     * Kata kategori generik yang tidak boleh menjadi satu-satunya dasar "exact/strong" match
     * ketika pengguna menulis nama tempat spesifik (mis. "Universitas Indonesia", "RS Dr. Soetomo").
     */
    private const GENERIC_CATEGORY_TOKENS = [
        'universitas', 'institut', 'politeknik', 'kampus', 'sekolah', 'akademi', 'stikes',
        'sma', 'smk', 'smp', 'sd', 'negeri', 'swasta', 'tinggi', 'perguruan',
        'rumah', 'sakit', 'umum', 'daerah', 'rs', 'rsu', 'rsud', 'klinik', 'puskesmas', 'apotek',
        'kantor', 'pemerintah', 'pemerintahan', 'kecamatan', 'kelurahan', 'desa', 'balai',
        'pos', 'polsek', 'polres', 'pemkot', 'pemkab',
        'terminal', 'stasiun', 'bandara', 'bandar', 'udara', 'internasional', 'pelabuhan', 'halte',
        'mall', 'mal', 'plaza', 'supermarket', 'minimarket', 'pasar', 'toko', 'pusat', 'perbelanjaan',
        'hotel', 'wisma', 'penginapan', 'resort', 'apartemen', 'perumahan', 'kompleks',
        'restoran', 'rumah', 'makan', 'warung', 'kafe', 'cafe',
        'masjid', 'gereja', 'pura', 'vihara', 'klenteng',
        'wisata', 'taman', 'museum', 'monumen', 'kebun', 'pantai', 'objek',
        'gedung', 'menara', 'perkantoran', 'bank', 'atm',
        'gudang', 'warehouse', 'industri', 'pabrik',
        'jalan', 'gang', 'blok', 'no', 'nomor',
    ];

    /**
     * Singkatan instansi/kampus/fasilitas yang diekspansi agar mudah ditemukan di OSM.
     */
    private const INSTITUTION_ABBREVIATIONS = [
        '/\buntag\b/iu' => 'Universitas 17 Agustus 1945',
        '/\bits\b/iu' => 'Institut Teknologi Sepuluh Nopember',
        '/\bunair\b/iu' => 'Universitas Airlangga',
        '/\bunesa\b/iu' => 'Universitas Negeri Surabaya',
        '/\bupn\b/iu' => 'Universitas Pembangunan Nasional Veteran',
        '/\bugm\b/iu' => 'Universitas Gadjah Mada',
        '/\bitb\b/iu' => 'Institut Teknologi Bandung',
        '/\bunej\b/iu' => 'Universitas Jember',
        '/\bumm\b/iu' => 'Universitas Muhammadiyah Malang',
        '/\bpens\b/iu' => 'Politeknik Elektronika Negeri Surabaya',
        '/\bppns\b/iu' => 'Politeknik Perkapalan Negeri Surabaya',
        '/(?<!blok\s)(?<!gg\.?\s)(?<!gang\s)(?<!no\.?\s)\bub\b/iu' => 'Universitas Brawijaya',
        '/(?:(?<=^)|(?<=\s))ui(?=\s+(?:depok|salemba|kampus)|\s*$)/iu' => 'Universitas Indonesia',
        '/\bkampus\s+ui\b/iu' => 'Universitas Indonesia',
        '/\bundip\b/iu' => 'Universitas Diponegoro',
        '/\bunpad\b/iu' => 'Universitas Padjadjaran',
        '/\buns\b/iu' => 'Universitas Sebelas Maret',
        '/\busu\b/iu' => 'Universitas Sumatera Utara',
        '/\bunhas\b/iu' => 'Universitas Hasanuddin',
        '/\buny\b/iu' => 'Universitas Negeri Yogyakarta',
        '/\bupi\b/iu' => 'Universitas Pendidikan Indonesia',
        '/\bunud\b/iu' => 'Universitas Udayana',
        '/\bunram\b/iu' => 'Universitas Mataram',
        '/\bunand\b/iu' => 'Universitas Andalas',
        '/\bunsri\b/iu' => 'Universitas Sriwijaya',
        '/\bunri\b/iu' => 'Universitas Riau',
        '/\buntan\b/iu' => 'Universitas Tanjungpura',
        '/\bunmul\b/iu' => 'Universitas Mulawarman',
        '/\b(?:unlam|ulm)\b/iu' => 'Universitas Lambung Mangkurat',
        '/\buinsa\b/iu' => 'Universitas Islam Negeri Sunan Ampel',
        '/\bipb\b/iu' => 'Institut Pertanian Bogor',
        '/\bbinus\b/iu' => 'Universitas Bina Nusantara',
        '/\bukp\b/iu' => 'Universitas Kristen Petra',
        '/\bubaya\b/iu' => 'Universitas Surabaya',
        '/\buht\b/iu' => 'Universitas Hang Tuah',
        '/\bum\s+malang\b/iu' => 'Universitas Negeri Malang',
        '/\buniv\.?(?=\s|$)/iu' => 'Universitas',
        '/\bpoltek\.?(?=\s|$)/iu' => 'Politeknik',
        '/\bsman\b/iu' => 'SMA Negeri',
        '/\bsmkn\b/iu' => 'SMK Negeri',
        '/\bsmpn\b/iu' => 'SMP Negeri',
        '/\bsdn\b/iu' => 'SD Negeri',
        '/\brsu\b/iu' => 'Rumah Sakit Umum',
        '/\brs\.?(?=\s+[a-z])/iu' => 'Rumah Sakit',
        '/\bpkm\b/iu' => 'Puskesmas',
        '/\bkantor\s+camat\b/iu' => 'Kantor Kecamatan',
        '/\bkantor\s+lurah\b/iu' => 'Kantor Kelurahan',
        '/\bbalai\s+desa\b/iu' => 'Kantor Desa',
        '/\bpom\s+bensin\b/iu' => 'SPBU Pertamina',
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

        $text = preg_replace('/\s*,\s*/u', ', ', $text) ?? $text;
        $text = preg_replace('/\s+/u', ' ', $text) ?? $text;

        // Hapus qualifier maksud pencarian ("terdekat", "di sekitar", "dekat sini")
        $text = preg_replace('/\b(?:terdekat|dekat\s+sini|di\s+sekitar|sekitar)\b/iu', '', $text) ?? $text;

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

        foreach (self::INSTITUTION_ABBREVIATIONS as $pattern => $replacement) {
            $text = preg_replace($pattern, $replacement, $text) ?? $text;
        }

        return $this->cleanPunctuation($text);
    }

    public function prefersNearby(string $raw): bool
    {
        return (bool) preg_match('/\b(?:terdekat|dekat\s+sini|di\s+sekitar|sekitar)\b/iu', $raw);
    }

    /**
     * Deteksi apakah query merupakan pencarian kategori fasilitas/POI beserta tag OSM yang sesuai.
     * Membedakan pencarian kategori generik ("universitas terdekat") dari nama tempat spesifik ("Universitas Indonesia")
     * agar filter osm_tag tidak membuang POI dengan tag OSM berbeda (mis. building:university / aeroway:aerodrome).
     *
     * @return array{category_label: string, osm_tags: array<int, string>, synonym_queries: array<int, string>, is_generic: bool}|null
     */
    public function detectCategoryIntent(string $raw): ?array
    {
        $normalized = $this->normalize($raw);
        $lower = strtolower($normalized);
        $isGeneric = empty($this->extractDistinctiveTokens($normalized));

        $rules = [
            '/\b(universitas|kampus|institut|politeknik|perguruan tinggi|akademi|stikes)\b/iu' => [
                'category_label' => 'KAMPUS / PENDIDIKAN',
                'osm_tags' => ['amenity:university', 'amenity:college'],
                'synonym_queries' => ['Universitas', 'Kampus'],
            ],
            '/\b(sekolah|sma negeri|smk negeri|smp negeri|sd negeri|\bsma\b|\bsmk\b|\bsmp\b|\bsd\b)\b/iu' => [
                'category_label' => 'KAMPUS / PENDIDIKAN',
                'osm_tags' => ['amenity:school'],
                'synonym_queries' => ['Sekolah'],
            ],
            '/\b(rumah sakit|rsud|rs\b|klinik|puskesmas|apotek)\b/iu' => [
                'category_label' => 'KESEHATAN',
                'osm_tags' => ['amenity:hospital', 'amenity:clinic', 'amenity:pharmacy'],
                'synonym_queries' => ['Rumah Sakit', 'Puskesmas', 'Klinik'],
            ],
            '/\b(kantor pemerintahan|kantor kecamatan|kantor kelurahan|kantor desa|balai kota|pemkot|pemkab|kantor pos|polsek|polres|kantor bupati|kantor gubernur)\b/iu' => [
                'category_label' => 'PEMERINTAHAN & PUBLIK',
                'osm_tags' => ['office:government', 'amenity:townhall', 'amenity:post_office', 'amenity:police'],
                'synonym_queries' => ['Kantor Kecamatan', 'Kantor Kelurahan', 'Kantor Pemerintah'],
            ],
            '/\b(bandara|bandar udara)\b/iu' => [
                'category_label' => 'TRANSPORTASI',
                'osm_tags' => ['aeroway:aerodrome', 'aeroway:terminal'],
                'synonym_queries' => ['Bandar Udara', 'Bandara'],
            ],
            '/\b(stasiun)\b/iu' => [
                'category_label' => 'TRANSPORTASI',
                'osm_tags' => ['railway:station'],
                'synonym_queries' => ['Stasiun'],
            ],
            '/\b(terminal|halte)\b/iu' => [
                'category_label' => 'TRANSPORTASI',
                'osm_tags' => ['amenity:bus_station'],
                'synonym_queries' => ['Terminal'],
            ],
            '/\b(pelabuhan)\b/iu' => [
                'category_label' => 'TRANSPORTASI',
                'osm_tags' => ['amenity:ferry_terminal'],
                'synonym_queries' => ['Pelabuhan'],
            ],
            '/\b(hotel|penginapan|wisma|resort)\b/iu' => [
                'category_label' => 'PERHOTELAN & PENGINAPAN',
                'osm_tags' => ['tourism:hotel', 'tourism:guest_house'],
                'synonym_queries' => ['Hotel', 'Penginapan'],
            ],
            '/\b(masjid|gereja|pura|vihara|klenteng)\b/iu' => [
                'category_label' => 'TEMPAT IBADAH',
                'osm_tags' => ['amenity:place_of_worship'],
                'synonym_queries' => ['Masjid', 'Gereja'],
            ],
            '/\b(wisata|museum|kebun binatang|monumen|taman kota|alun-alun|pantai)\b/iu' => [
                'category_label' => 'WISATA & REKREASI',
                'osm_tags' => ['tourism:attraction', 'tourism:museum', 'tourism:zoo', 'leisure:park'],
                'synonym_queries' => ['Tempat Wisata', 'Museum', 'Taman'],
            ],
            '/\batm\b/iu' => [
                'category_label' => 'PERKANTORAN & BISNIS',
                'osm_tags' => ['amenity:atm', 'amenity:bank'],
                'synonym_queries' => ['ATM', 'Bank'],
            ],
            '/\b(mall|mal|plaza|pusat perbelanjaan|minimarket|supermarket|pasar|toko)\b/iu' => [
                'category_label' => 'PERBELANJAAN & RETAIL',
                'osm_tags' => ['shop:mall', 'shop:supermarket', 'shop:convenience', 'amenity:marketplace'],
                'synonym_queries' => ['Mall', 'Supermarket', 'Alfamart', 'Indomaret', 'Pasar'],
            ],
            '/\b(restoran|rumah makan|warung|cafe|kafe)\b/iu' => [
                'category_label' => 'KULINER',
                'osm_tags' => ['amenity:restaurant', 'amenity:fast_food', 'amenity:cafe'],
                'synonym_queries' => ['Restoran', 'Rumah Makan'],
            ],
            '/\b(perkantoran|gedung|menara)\b/iu' => [
                'category_label' => 'PERKANTORAN & BISNIS',
                'osm_tags' => ['office:company', 'building:commercial'],
                'synonym_queries' => ['Gedung Perkantoran'],
            ],
            '/\b(gudang|warehouse|kawasan industri|pabrik|ekspedisi)\b/iu' => [
                'category_label' => 'INDUSTRI & GUDANG',
                'osm_tags' => ['building:warehouse', 'landuse:industrial'],
                'synonym_queries' => ['Gudang', 'Kawasan Industri'],
            ],
        ];

        foreach ($rules as $pattern => $config) {
            if (preg_match($pattern, $lower)) {
                $config['is_generic'] = $isGeneric;
                return $config;
            }
        }

        return null;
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

        // Jika query berisi "Rumah Sakit", tambahkan variasi "RSUD" / "RS" karena banyak RSUD di OSM memakai awalan RSUD
        if (preg_match('/\brumah\s+sakit\b/iu', $normalized)) {
            $asRsud = trim(preg_replace('/\brumah\s+sakit(?:\s+umum\s+daerah|\s+umum)?\b/iu', 'RSUD', $normalized) ?? '');
            if ($asRsud !== '' && !$this->containsIgnoreCase($variants, $asRsud)) {
                $variants[] = $asRsud;
            }
            $asRs = trim(preg_replace('/\brumah\s+sakit\b/iu', 'RS', $normalized) ?? '');
            if ($asRs !== '' && !$this->containsIgnoreCase($variants, $asRs)) {
                $variants[] = $asRs;
            }
        }

        // Jika masih ada kata "RSUD" -> tambahkan variasi "Rumah Sakit Umum Daerah"
        if (preg_match('/\brsud\b/iu', $normalized)) {
            $expandedRsud = trim(preg_replace('/\brsud\b/iu', 'Rumah Sakit Umum Daerah', $normalized) ?? '');
            if ($expandedRsud !== '' && !$this->containsIgnoreCase($variants, $expandedRsud)) {
                $variants[] = $expandedRsud;
            }
        }

        // Jika query berisi "Bandara", tambahkan variasi resmi OSM "Bandar Udara Internasional" & "Bandar Udara"
        if (preg_match('/\bbandara\b/iu', $normalized)) {
            $intlAirport = trim(preg_replace('/\bbandara\b/iu', 'Bandar Udara Internasional', $normalized) ?? '');
            if ($intlAirport !== '' && !$this->containsIgnoreCase($variants, $intlAirport)) {
                $variants[] = $intlAirport;
            }
            $airport = trim(preg_replace('/\bbandara\b/iu', 'Bandar Udara', $normalized) ?? '');
            if ($airport !== '' && !$this->containsIgnoreCase($variants, $airport)) {
                $variants[] = $airport;
            }
        }

        // Hapus "No. 45" / "Nomor 45" agar pencarian nama jalan di OSM tetap kena
        $withoutHouseNo = preg_replace('/\b(?:No\.?|Nomor)\s*\d+[A-Za-z]?(?:-\d+[A-Za-z]?)?\b/iu', '', $normalized) ?? $normalized;
        $withoutHouseNo = $this->cleanPunctuation($withoutHouseNo);
        if ($withoutHouseNo !== '' && !$this->containsIgnoreCase($variants, $withoutHouseNo)) {
            $variants[] = $withoutHouseNo;
        }

        // Hilangkan prefix administratif ("Kelurahan", "Kecamatan", "Kabupaten", dll.)
        $parts = array_values(array_filter(array_map('trim', explode(',', $withoutHouseNo)), fn ($p) => $p !== ''));
        if (count($parts) >= 2) {
            $cleanParts = array_map(function (string $part) {
                $stripped = preg_replace('/\b(?:Kelurahan|Kecamatan|Kabupaten|Kota|Desa|Dusun)\s+/iu', '', $part) ?? $part;
                return trim($stripped);
            }, $parts);
            $cleanParts = array_values(array_filter($cleanParts, fn ($p) => $p !== ''));
            if (!empty($cleanParts)) {
                $adminClean = implode(', ', $cleanParts);
                if (!$this->containsIgnoreCase($variants, $adminClean)) {
                    $variants[] = $adminClean;
                }
            }

            if (count($cleanParts) >= 3) {
                $compact = $cleanParts[0] . ', ' . $cleanParts[count($cleanParts) - 1];
                if (!$this->containsIgnoreCase($variants, $compact)) {
                    $variants[] = $compact;
                }
            }
        }

        // Untuk query singkatan kampus/kantor, tambah juga query pendek asli tanpa qualifier
        $trimmedRaw = $this->cleanPunctuation(preg_replace('/\b(?:terdekat|dekat\s+sini|di\s+sekitar|sekitar)\b/iu', '', $raw) ?? $raw);
        if ($trimmedRaw !== '' && !$this->containsIgnoreCase($variants, $trimmedRaw)) {
            $variants[] = $trimmedRaw;
        }

        return array_slice($variants, 0, 5);
    }

    public function isStreetOrDetailedQuery(string $raw): bool
    {
        $normalized = strtolower($this->normalize($raw));

        return (bool) preg_match(
            '/\b(jalan|gang|perumahan|kompleks|dusun|kampung|blok|kavling|no\.?|nomor|[ivx]{2,4})\b|\d+/iu',
            $normalized
        );
    }

    public function hasValidCoordinates(float $lat, float $lng): bool
    {
        if (!is_finite($lat) || !is_finite($lng)) {
            return false;
        }
        if ($lat === 0.0 && $lng === 0.0) {
            return false;
        }

        return $lat >= -90.0 && $lat <= 90.0 && $lng >= -180.0 && $lng <= 180.0;
    }

    /**
     * Ekstrak token bermakna untuk penilaian relevansi.
     *
     * @return array<int, string>
     */
    public function extractMeaningfulTokens(string $raw): array
    {
        $normalized = strtolower($this->normalize($raw));
        // Hanya buang "Indonesia" bila ditulis sebagai akhiran negara ", indonesia" (jangan buang pada "Universitas Indonesia")
        $normalized = preg_replace('/,\s*indonesia\s*$/iu', '', $normalized) ?? $normalized;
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
     * Ekstrak token pembeda (nama institusi, jalan, wilayah) di luar kata kategori generik.
     *
     * @return array<int, string>
     */
    public function extractDistinctiveTokens(string $raw): array
    {
        $tokens = $this->extractMeaningfulTokens($raw);
        $distinctive = [];
        foreach ($tokens as $token) {
            if (in_array($token, self::GENERIC_CATEGORY_TOKENS, true)) {
                continue;
            }
            $distinctive[] = $token;
        }
        return $distinctive;
    }

    /**
     * Periksa apakah hasil saat ini sudah memiliki kandidat kuat yang judul/jalannya
     * cocok dengan seluruh kata kunci pembeda query pengguna.
     *
     * @param  array<int, array<string, mixed>>  $results
     */
    public function hasHighConfidenceMatch(array $results, string $rawQuery): bool
    {
        if (empty($results)) {
            return false;
        }

        $distinctive = $this->extractDistinctiveTokens($rawQuery);
        $normalizedQuery = strtolower($this->normalize($rawQuery));
        $variants = array_map('strtolower', $this->buildSearchVariants($rawQuery));
        $categoryIntent = $this->detectCategoryIntent($rawQuery);

        foreach (array_slice($results, 0, 3) as $item) {
            $poi = strtolower(trim((string) ($item['poi_name'] ?? '')));
            $street = strtolower(trim((string) ($item['street_name'] ?? '')));
            $primary = trim($poi . ' ' . $street);
            if ($primary === '') {
                continue;
            }

            if ($normalizedQuery !== '' && $poi !== '' && ($poi === $normalizedQuery || in_array($poi, $variants, true))) {
                return true;
            }

            if ($poi !== '' && $normalizedQuery !== '' && (str_starts_with($poi, $normalizedQuery) || str_contains($poi, $normalizedQuery))) {
                if ($categoryIntent === null || count($results) >= 2) {
                    return true;
                }
            }

            if (empty($distinctive)) {
                if ($categoryIntent !== null && strcasecmp((string) ($item['category'] ?? ''), $categoryIntent['category_label']) === 0) {
                    return true;
                }
                continue;
            }

            $matchedCount = 0;
            foreach ($distinctive as $token) {
                if (str_contains($primary, $token)) {
                    $matchedCount++;
                }
            }

            if ($matchedCount >= count($distinctive) && ($categoryIntent === null || count($results) >= 2)) {
                return true;
            }
        }

        return false;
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
            if (!$this->hasValidCoordinates($lat, $lng)) {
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
     * Filter hasil yang relevan (termasuk toleransi typo) dan urutkan berdasarkan skor.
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
        $bundle = $this->filterAndRankWithAlternatives($candidates, $rawQuery, $biasLat, $biasLng, $limit);
        return $bundle['results'];
    }

    /**
     * Kembalikan hasil utama beserta alternatif terdekat jika hasil tepat belum mencukupi.
     *
     * @param  array<int, array<string, mixed>>  $candidates
     * @return array{results: array<int, array<string, mixed>>, alternatives: array<int, array<string, mixed>>}
     */
    public function filterAndRankWithAlternatives(
        array $candidates,
        string $rawQuery,
        ?float $biasLat,
        ?float $biasLng,
        int $limit
    ): array {
        $normalizedQuery = strtolower($this->normalize($rawQuery));
        $variantQueries = array_map('strtolower', $this->buildSearchVariants($rawQuery));
        $tokens = $this->extractMeaningfulTokens($rawQuery);
        $distinctiveTokens = $this->extractDistinctiveTokens($rawQuery);
        $wantsStreet = $this->isStreetOrDetailedQuery($rawQuery);
        $categoryIntent = $this->detectCategoryIntent($rawQuery);
        $prefersNearby = $this->prefersNearby($rawQuery);

        $exactOrStrong = [];
        $relaxed = [];

        foreach ($candidates as $candidate) {
            $scored = $this->evaluateCandidate(
                $candidate,
                $normalizedQuery,
                $variantQueries,
                $tokens,
                $distinctiveTokens,
                $wantsStreet,
                $categoryIntent,
                $prefersNearby,
                $biasLat,
                $biasLng
            );
            if ($scored === null) {
                continue;
            }

            $item = $candidate;
            $item['_score'] = $scored['score'];
            if ($scored['is_strong']) {
                $exactOrStrong[] = $item;
            } else {
                $item['is_approximate_match'] = true;
                $relaxed[] = $item;
            }
        }

        usort($exactOrStrong, fn (array $a, array $b) => ($b['_score'] <=> $a['_score']));
        usort($relaxed, fn (array $a, array $b) => ($b['_score'] <=> $a['_score']));

        $stripScore = function (array $items) use ($limit): array {
            $out = [];
            foreach (array_slice($items, 0, $limit) as $item) {
                unset($item['_score'], $item['osm_hint']);
                $out[] = $item;
            }
            return $out;
        };

        return [
            'results' => $stripScore($exactOrStrong),
            'alternatives' => empty($exactOrStrong) ? $stripScore($relaxed) : [],
        ];
    }

    /**
     * Evaluasi kecocokan kandidat terhadap kata kunci dengan dukungan exact, prefix, dan fuzzy Levenshtein.
     *
     * @param  array<string, mixed>  $candidate
     * @param  array<int, string>  $variantQueries
     * @param  array<int, string>  $tokens
     * @param  array<int, string>  $distinctiveTokens
     * @param  array{category_label: string, osm_tags: array<int, string>, synonym_queries: array<int, string>, is_generic?: bool}|null  $categoryIntent
     * @return array{score: float, is_strong: bool}|null
     */
    private function evaluateCandidate(
        array $candidate,
        string $normalizedQuery,
        array $variantQueries,
        array $tokens,
        array $distinctiveTokens,
        bool $wantsStreet,
        ?array $categoryIntent,
        bool $prefersNearby,
        ?float $biasLat,
        ?float $biasLng
    ): ?array {
        $lat = (float) ($candidate['latitude'] ?? 0);
        $lng = (float) ($candidate['longitude'] ?? 0);
        if (!$this->hasValidCoordinates($lat, $lng)) {
            return null;
        }

        $street = strtolower((string) ($candidate['street_name'] ?? ''));
        $poi = strtolower((string) ($candidate['poi_name'] ?? ''));
        $house = strtolower((string) ($candidate['house_number'] ?? ''));
        $neighbourhood = strtolower((string) ($candidate['neighbourhood'] ?? ''));
        $village = strtolower((string) ($candidate['village'] ?? ''));
        $district = strtolower((string) ($candidate['district'] ?? ''));
        $city = strtolower((string) ($candidate['city'] ?? ''));
        $province = strtolower((string) ($candidate['province'] ?? ''));
        $postal = strtolower((string) ($candidate['postal_code'] ?? ''));
        $category = strtolower((string) ($candidate['category'] ?? ''));
        $formatted = strtolower(preg_replace('/,\s*indonesia\s*$/iu', '', (string) ($candidate['formatted_address'] ?? '')) ?? '');

        $haystack = trim(implode(' ', array_filter([
            $street, $poi, $house, $neighbourhood, $village, $district, $city, $province, $postal, $category, $formatted,
        ])));

        if ($haystack === '') {
            return null;
        }

        $haystackWords = preg_split('/[\s,.\-\/()]+/u', $haystack, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $score = 0.0;
        $exactMatches = 0;
        $fuzzyMatches = 0;
        $distinctiveExact = 0;
        $distinctiveFuzzy = 0;
        $distinctiveInPoi = 0;
        $categoryMatched = $categoryIntent !== null
            && $category !== ''
            && strcasecmp($category, $categoryIntent['category_label']) === 0;

        if (!empty($tokens)) {
            $weightedMatched = 0.0;
            $primaryMatched = 0;

            foreach ($tokens as $token) {
                $isDistinctive = in_array($token, $distinctiveTokens, true);
                $tokenWeight = 0.0;
                if (str_contains($haystack, $token)) {
                    $tokenWeight = 1.0;
                    $exactMatches++;
                    if ($isDistinctive) {
                        $distinctiveExact++;
                    }
                } else {
                    $tokenWeight = $this->bestFuzzyWordMatch($token, $haystackWords);
                    if ($tokenWeight > 0.0) {
                        $fuzzyMatches++;
                        if ($isDistinctive) {
                            $distinctiveFuzzy++;
                        }
                    }
                }

                $weightedMatched += $tokenWeight;

                $inPoiOrStreet = ($poi !== '' && $this->containsOrFuzzy($poi, $token))
                    || ($street !== '' && $this->containsOrFuzzy($street, $token));
                if (
                    $tokenWeight > 0.0 && (
                        $inPoiOrStreet ||
                        ($neighbourhood !== '' && $this->containsOrFuzzy($neighbourhood, $token))
                    )
                ) {
                    $primaryMatched++;
                    if ($isDistinctive && $poi !== '' && $this->containsOrFuzzy($poi, $token)) {
                        $distinctiveInPoi++;
                    }
                }
            }

            if ($weightedMatched <= 0.0) {
                if ($categoryMatched && empty($distinctiveTokens)) {
                    $score += 45.0;
                } elseif ($categoryIntent !== null && $category !== '' && empty($distinctiveTokens)) {
                    $score += 20.0;
                } else {
                    return null;
                }
            } elseif ($categoryMatched) {
                $score += 24.0;
            }

            $ratio = $weightedMatched / count($tokens);
            $score += $ratio * 65.0;
            $score += $primaryMatched * 16.0;

            if (!empty($distinctiveTokens)) {
                $distinctiveMatched = $distinctiveExact + ($distinctiveFuzzy * 0.75);
                $distinctiveRatio = $distinctiveMatched / count($distinctiveTokens);
                $score += $distinctiveRatio * 75.0;
                $score += ($distinctiveInPoi / count($distinctiveTokens)) * 40.0;
            }

            if ($wantsStreet && $street !== '') {
                $score += 20.0;
            }
            if ($house !== '' && in_array($house, $tokens, true)) {
                $score += 15.0;
            }
        }

        // Exact / prefix / substring bonus pada judul POI utama atau nama jalan
        $primaryLabel = $poi !== '' ? $poi : $street;
        if ($primaryLabel !== '' && $normalizedQuery !== '') {
            $matchedVariant = false;
            foreach ($variantQueries as $vq) {
                if ($vq !== '' && (str_starts_with($primaryLabel, $vq) || str_contains($primaryLabel, $vq))) {
                    $matchedVariant = true;
                    break;
                }
            }
            if ($primaryLabel === $normalizedQuery || in_array($primaryLabel, $variantQueries, true)) {
                $score += 80.0;
            } elseif (str_starts_with($primaryLabel, $normalizedQuery) || str_contains($primaryLabel, $normalizedQuery) || $matchedVariant) {
                $score += 45.0;
            } elseif (str_contains($normalizedQuery, $primaryLabel)) {
                $score += 25.0;
            }
        }

        // Prioritaskan entitas POI utama dan turunkan sub-fasilitas minor (ATM / halte / bank)
        $osmHint = strtolower((string) ($candidate['osm_hint'] ?? ''));
        $isPrimaryEntityOsm = str_contains($osmHint, 'amenity:university')
            || str_contains($osmHint, 'building:university')
            || str_contains($osmHint, 'amenity:hospital')
            || str_contains($osmHint, 'aeroway:aerodrome')
            || str_contains($osmHint, 'aeroway:terminal')
            || str_contains($osmHint, 'railway:station')
            || str_contains($osmHint, 'shop:mall')
            || str_contains($osmHint, 'tourism:hotel')
            || str_contains($osmHint, 'amenity:place_of_worship')
            || str_contains($osmHint, 'amenity:townhall');
        if ($isPrimaryEntityOsm && $categoryIntent !== null && !($categoryIntent['is_generic'] ?? false)) {
            $score += 35.0;
        }

        $isMinorSubPoi = $poi !== '' && (
            preg_match('/^(?:atm|bank|halte|pos\s+|parkir|lounge|toilet|pintu|gerbang)\b/i', $poi)
            || str_contains($osmHint, 'amenity:atm')
            || str_contains($osmHint, 'highway:bus_stop')
        );
        if ($categoryIntent !== null && !($categoryIntent['is_generic'] ?? false) && $isMinorSubPoi) {
            if (!preg_match('/\b(atm|bank|halte|bus|parkir)\b/i', $normalizedQuery)) {
                $score -= 80.0;
            }
        }

        foreach (['street_name', 'poi_name', 'village', 'district', 'city', 'province', 'postal_code'] as $field) {
            if (!empty($candidate[$field])) {
                $score += 2.0;
            }
        }

        $country = strtolower((string) ($candidate['country'] ?? ''));
        if ($country === '' || str_contains($country, 'indonesia')) {
            $score += 10.0;
        } else {
            $score -= 25.0;
        }

        if ($biasLat !== null && $biasLng !== null) {
            $distanceKm = $this->haversineKm($biasLat, $biasLng, $lat, $lng);
            $proxScale = $prefersNearby ? 25.0 : 12.0;
            // Untuk pencarian nama tempat spesifik, bonus jarak hanya penuh jika nama pembeda benar-benar cocok
            if (!empty($distinctiveTokens) && !$prefersNearby) {
                $dMatchRatio = ($distinctiveExact + $distinctiveFuzzy) / count($distinctiveTokens);
                $proxScale *= min(1.0, $dMatchRatio);
            }
            $score += $proxScale / (1.0 + ($distanceKm / 15.0));
        }

        if (!empty($distinctiveTokens)) {
            $distinctiveHits = $distinctiveExact + $distinctiveFuzzy;
            $isStrong = $distinctiveExact > 0
                || ($distinctiveHits / count($distinctiveTokens) >= 0.5);
        } else {
            $isStrong = $categoryMatched
                || ($exactMatches > 0)
                || ($fuzzyMatches > 0 && count($tokens) <= 2)
                || ($fuzzyMatches / max(1, count($tokens)) >= 0.5);
        }

        return [
            'score' => $score,
            'is_strong' => $isStrong,
        ];
    }

    /**
     * @param  array<int, string>  $words
     */
    private function bestFuzzyWordMatch(string $token, array $words): float
    {
        $len = strlen($token);
        if ($len < 3) {
            return 0.0;
        }

        $maxDist = $len >= 8 ? 2 : ($len >= 4 ? 1 : 0);
        $best = 0.0;

        foreach ($words as $word) {
            if ($word === '') {
                continue;
            }
            if (str_starts_with($word, $token) || (strlen($word) >= 3 && str_starts_with($token, $word))) {
                $best = max($best, 0.85);
                continue;
            }
            if ($maxDist > 0 && abs(strlen($word) - $len) <= $maxDist) {
                $dist = levenshtein($token, $word);
                if ($dist <= $maxDist) {
                    $best = max($best, $dist === 1 ? 0.75 : 0.65);
                }
            }
        }

        return $best;
    }

    private function containsOrFuzzy(string $field, string $token): bool
    {
        if (str_contains($field, $token)) {
            return true;
        }
        $words = preg_split('/[\s,.\-\/()]+/u', $field, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        return $this->bestFuzzyWordMatch($token, $words) > 0.0;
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

    /**
     * @param  array<int, string>  $list
     */
    private function containsIgnoreCase(array $list, string $target): bool
    {
        foreach ($list as $item) {
            if (strcasecmp($item, $target) === 0) {
                return true;
            }
        }
        return false;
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
