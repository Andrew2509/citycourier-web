<?php

namespace App\Support;

/**
 * Konfigurasi kapasitas & validasi armada kendaraan internal City Courier.
 *
 * Sinkron dengan `VehicleCapacityConfig` di aplikasi Flutter (`CityCourier-App`).
 * Catatan asumsi operasional awal untuk Pickup Truck, Box Truck, dan Large Truck:
 * - motor        : <= 20 kg,   40 x 40 x 50 cm
 * - mobil        : <= 100 kg,  100 x 100 x 80 cm
 * - pickup_truck : <= 800 kg,  220 x 150 x 120 cm
 * - box_truck    : <= 2000 kg, 310 x 170 x 170 cm
 * - large_truck  : <= 5000 kg, 420 x 200 x 200 cm
 */
final class VehicleCapacity
{
    public const ALL_KEYS = [
        'motor',
        'mobil',
        'pickup_truck',
        'box_truck',
        'large_truck',
    ];

    /**
     * Definisi spesifikasi armada diurutkan dari kapasitas terkecil ke terbesar.
     *
     * @return array<string, array{key: string, name: string, max_weight_kg: float, max_length_cm: float, max_width_cm: float, max_height_cm: float}>
     */
    public static function specs(): array
    {
        return [
            'motor' => [
                'key'           => 'motor',
                'name'          => 'Motor',
                'max_weight_kg' => 20.0,
                'max_length_cm' => 40.0,
                'max_width_cm'  => 40.0,
                'max_height_cm' => 50.0,
            ],
            'mobil' => [
                'key'           => 'mobil',
                'name'          => 'Mobil',
                'max_weight_kg' => 100.0,
                'max_length_cm' => 100.0,
                'max_width_cm'  => 100.0,
                'max_height_cm' => 80.0,
            ],
            'pickup_truck' => [
                'key'           => 'pickup_truck',
                'name'          => 'Pickup Truck',
                'max_weight_kg' => 800.0,
                'max_length_cm' => 220.0,
                'max_width_cm'  => 150.0,
                'max_height_cm' => 120.0,
            ],
            'box_truck' => [
                'key'           => 'box_truck',
                'name'          => 'Box Truck',
                'max_weight_kg' => 2000.0,
                'max_length_cm' => 310.0,
                'max_width_cm'  => 170.0,
                'max_height_cm' => 170.0,
            ],
            'large_truck' => [
                'key'           => 'large_truck',
                'name'          => 'Large Truck',
                'max_weight_kg' => 5000.0,
                'max_length_cm' => 420.0,
                'max_width_cm'  => 200.0,
                'max_height_cm' => 200.0,
            ],
        ];
    }

    /**
     * Normalisasi string/alias kendaraan menjadi canonical key atau null jika bukan armada internal.
     */
    public static function normalize(?string $raw): ?string
    {
        if ($raw === null) {
            return null;
        }

        $key = strtolower(trim($raw));
        if ($key === '') {
            return null;
        }

        $compact = str_replace(['-', ' '], '_', $key);

        return match ($compact) {
            'motor', 'sepeda_motor', 'motorcycle', 'bike' => 'motor',
            'mobil', 'car', 'sedan', 'mpv', 'suv' => 'mobil',
            'pickup_truck', 'pickup', 'pick_up' => 'pickup_truck',
            'box_truck', 'box', 'mobil_box' => 'box_truck',
            'large_truck', 'large', 'truck', 'truk', 'truk_besar' => 'large_truck',
            default => null,
        };
    }

    /**
     * Normalisasi dengan fallback aman ke 'motor' untuk tampilan/kompatibilitas lama.
     */
    public static function resolve(?string $raw, string $fallback = 'motor'): string
    {
        return self::normalize($raw) ?? $fallback;
    }

    /**
     * Mengambil nama tampilan kendaraan.
     */
    public static function displayName(?string $raw): string
    {
        $normalized = self::normalize($raw);
        if ($normalized === null) {
            return 'Motor';
        }

        return self::specs()[$normalized]['name'];
    }

    /**
     * Memeriksa apakah nilai kendaraan/kurir termasuk salah satu armada City Courier.
     */
    public static function isVehicleKey(?string $raw): bool
    {
        return self::normalize($raw) !== null;
    }

    /**
     * Mengambil daftar string valid untuk aturan `in:...` Laravel validator.
     */
    public static function validationTokens(): array
    {
        return [
            'motor',
            'mobil',
            'car',
            'pickup_truck',
            'pickup',
            'box_truck',
            'box',
            'large_truck',
            'truck',
        ];
    }

    /**
     * Menghitung berat pengiriman efektif (kg): max(berat aktual, berat volumetrik P*L*T/6000).
     */
    public static function effectiveShippingWeight(
        float $actualWeightKg,
        float $lengthCm = 0.0,
        float $widthCm = 0.0,
        float $heightCm = 0.0,
    ): float {
        $volumetric = ($lengthCm > 0 && $widthCm > 0 && $heightCm > 0)
            ? (($lengthCm * $widthCm * $heightCm) / 6000.0)
            : 0.0;

        return max($actualWeightKg, $volumetric);
    }

    /**
     * Menentukan kendaraan terkecil yang mampu menampung berat & dimensi barang, atau null jika melebihi semua armada.
     */
    public static function recommend(
        float $actualWeightKg,
        float $lengthCm = 0.0,
        float $widthCm = 0.0,
        float $heightCm = 0.0,
    ): ?array {
        $shippingWeight = self::effectiveShippingWeight($actualWeightKg, $lengthCm, $widthCm, $heightCm);

        foreach (self::specs() as $spec) {
            if ($shippingWeight > $spec['max_weight_kg']) {
                continue;
            }
            if ($lengthCm > 0 && $lengthCm > $spec['max_length_cm']) {
                continue;
            }
            if ($widthCm > 0 && $widthCm > $spec['max_width_cm']) {
                continue;
            }
            if ($heightCm > 0 && $heightCm > $spec['max_height_cm']) {
                continue;
            }

            return $spec;
        }

        return null;
    }

    /**
     * Validasi kelayakan kendaraan yang dipilih terhadap berat aktual, berat volumetrik, dan dimensi P×L×T.
     *
     * @return array{
     *   valid: bool,
     *   vehicle_key: string,
     *   vehicle_name: string,
     *   shipping_weight: float,
     *   reason: ?string,
     *   recommended_vehicle: ?string,
     *   recommended_name: ?string
     * }
     */
    public static function validateCapacity(
        string $rawVehicle,
        float $actualWeightKg,
        float $lengthCm = 0.0,
        float $widthCm = 0.0,
        float $heightCm = 0.0,
    ): array {
        $key = self::resolve($rawVehicle);
        $spec = self::specs()[$key];
        $shippingWeight = self::effectiveShippingWeight($actualWeightKg, $lengthCm, $widthCm, $heightCm);

        $issues = [];
        if ($shippingWeight > $spec['max_weight_kg']) {
            $issues[] = sprintf(
                'berat pengiriman %.1f kg melebihi batas %s (maks. %.0f kg)',
                $shippingWeight,
                $spec['name'],
                $spec['max_weight_kg']
            );
        }

        if ($lengthCm > 0 && $lengthCm > $spec['max_length_cm']) {
            $issues[] = sprintf(
                'panjang %.0f cm melebihi batas %.0f cm',
                $lengthCm,
                $spec['max_length_cm']
            );
        }
        if ($widthCm > 0 && $widthCm > $spec['max_width_cm']) {
            $issues[] = sprintf(
                'lebar %.0f cm melebihi batas %.0f cm',
                $widthCm,
                $spec['max_width_cm']
            );
        }
        if ($heightCm > 0 && $heightCm > $spec['max_height_cm']) {
            $issues[] = sprintf(
                'tinggi %.0f cm melebihi batas %.0f cm',
                $heightCm,
                $spec['max_height_cm']
            );
        }

        $recommended = self::recommend($actualWeightKg, $lengthCm, $widthCm, $heightCm);

        if ($issues === []) {
            return [
                'valid'               => true,
                'vehicle_key'         => $spec['key'],
                'vehicle_name'        => $spec['name'],
                'shipping_weight'     => $shippingWeight,
                'reason'              => null,
                'recommended_vehicle' => $recommended['key'] ?? null,
                'recommended_name'    => $recommended['name'] ?? null,
            ];
        }

        $reason = ucfirst(implode(', ', $issues)) . '.';
        if ($recommended !== null) {
            $reason .= ' Silakan pilih ' . $recommended['name'] . ' atau kendaraan yang lebih besar.';
        } else {
            $reason .= ' Barang melebihi kapasitas maksimal Large Truck (5.000 kg / 420×200×200 cm).';
        }

        return [
            'valid'               => false,
            'vehicle_key'         => $spec['key'],
            'vehicle_name'        => $spec['name'],
            'shipping_weight'     => $shippingWeight,
            'reason'              => $reason,
            'recommended_vehicle' => $recommended['key'] ?? null,
            'recommended_name'    => $recommended['name'] ?? null,
        ];
    }
}
