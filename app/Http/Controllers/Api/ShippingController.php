<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\RajaOngkirService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

class ShippingController extends Controller
{
    protected $rajaOngkir;

    public function __construct(RajaOngkirService $rajaOngkir)
    {
        $this->rajaOngkir = $rajaOngkir;
    }

    private function disabledIfNecessary(array $result): ?\Illuminate\Http\JsonResponse
    {
        if (!empty($result['disabled'])) {
            return response()->json([
                'success' => false,
                'error_code' => 'PROVIDER_DISABLED',
                'message' => $result['message'] ?? 'Layanan RajaOngkir sedang dinonaktifkan oleh Admin.',
            ], 503);
        }

        return null;
    }

    /**
     * List all provinces.
     */
    public function provinces()
    {
        $result = $this->rajaOngkir->getProvinces();
        if (is_array($result) && ($disabled = $this->disabledIfNecessary($result))) {
            return $disabled;
        }

        // Standard RajaOngkir
        if (isset($result['rajaongkir']['status']['code']) && $result['rajaongkir']['status']['code'] == 200) {
            return response()->json([
                'success' => true,
                'data' => $result['rajaongkir']['results']
            ]);
        }

        // Komerce
        $isKomerceSuccess = (isset($result['status']) && $result['status'] == true) || 
                           (isset($result['meta']['status']) && $result['meta']['status'] == 'success');

        if ($isKomerceSuccess) {
            // Normalize Komerce province keys
            $normalized = array_map(function($item) {
                return [
                    'province_id' => (string)($item['province_id'] ?? ($item['id'] ?? '')),
                    'province' => $item['province_name'] ?? ($item['name'] ?? ($item['province'] ?? '')),
                ];
            }, $result['data']);

            return response()->json([
                'success' => true,
                'data' => $normalized
            ]);
        }

        return response()->json([
            'success' => false,
            'message' => $result['rajaongkir']['status']['description'] ?? ($result['message'] ?? 'Gagal mengambil data provinsi.')
        ], 400);
    }

    /**
     * List all cities in a province.
     */
    public function cities(Request $request)
    {
        $request->validate([
            'province_id' => 'required'
        ]);

        $result = $this->rajaOngkir->getCities($request->province_id);
        if (is_array($result) && ($disabled = $this->disabledIfNecessary($result))) {
            return $disabled;
        }

        // Standard RajaOngkir
        if (isset($result['rajaongkir']['status']['code']) && $result['rajaongkir']['status']['code'] == 200) {
            return response()->json([
                'success' => true,
                'data' => $result['rajaongkir']['results']
            ]);
        }

        // Komerce
        $isKomerceSuccess = (isset($result['status']) && $result['status'] == true) || 
                           (isset($result['meta']['status']) && $result['meta']['status'] == 'success');

        if ($isKomerceSuccess) {
            $provId = (string) $request->province_id;
            // Normalize Komerce city keys
            $normalized = array_map(function($item) use ($provId) {
                return [
                    'city_id' => (string)($item['city_id'] ?? ($item['id'] ?? '')),
                    'city_name' => $item['city_name'] ?? ($item['name'] ?? ''),
                    'province_id' => (string)(($item['province_id'] ?? '') !== '' ? $item['province_id'] : $provId),
                    'province' => $item['province_name'] ?? '',
                    'type' => $item['type'] ?? '',
                    'postal_code' => $item['postal_code'] ?? '',
                ];
            }, $result['data']);

            return response()->json([
                'success' => true,
                'data' => $normalized
            ]);
        }

        return response()->json([
            'success' => false,
            'message' => $result['rajaongkir']['status']['description'] ?? ($result['message'] ?? 'Gagal mengambil data kota.')
        ], 400);
    }

    /**
     * Calculate shipping cost.
     */
    public function calculateCost(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'origin' => 'required|string|max:40',
            'destination' => 'required|string|max:40',
            'weight' => 'required|numeric|min:1|max:1000000',
            'courier' => 'required|string|max:120'
        ], [
            'origin.required' => 'ID wilayah asal wajib diisi.',
            'destination.required' => 'ID wilayah tujuan wajib diisi.',
            'weight.required' => 'Berat barang (gram) wajib diisi.',
            'weight.min' => 'Berat barang minimal 1 gram.',
            'weight.max' => 'Berat barang maksimal 1.000 Kg (1.000.000 gram).',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'error_code' => 'VALIDATION_ERROR',
                'message' => $validator->errors()->first() ?: 'Parameter perhitungan ongkos kirim tidak valid.',
                'errors' => $validator->errors()
            ], 422);
        }

        $result = $this->rajaOngkir->calculateCost(
            trim((string) $request->origin),
            trim((string) $request->destination),
            (int) round((float) $request->weight),
            trim((string) $request->courier)
        );
        if (is_array($result) && ($disabled = $this->disabledIfNecessary($result))) {
            return $disabled;
        }

        // Standard RajaOngkir
        if (isset($result['rajaongkir']['status']['code']) && $result['rajaongkir']['status']['code'] == 200) {
            $roResults = $result['rajaongkir']['results'] ?? [];
            $hasAnyCost = false;
            foreach ($roResults as $row) {
                if (!empty($row['costs'])) {
                    $hasAnyCost = true;
                    break;
                }
            }
            return response()->json([
                'success' => true,
                'data' => $roResults,
                'error_code' => $hasAnyCost ? null : 'NO_SERVICES_AVAILABLE',
                'message' => $hasAnyCost ? null : 'Belum ada layanan pengiriman yang tersedia untuk rute tersebut.',
            ]);
        }

        // Komerce
        $isKomerceSuccess = (isset($result['status']) && $result['status'] == true) ||
                           (isset($result['meta']['status']) && $result['meta']['status'] == 'success');

        if ($isKomerceSuccess) {
            $rawItems = is_array($result['data'] ?? null) ? $result['data'] : [];
            $normalized = [];
            foreach ($rawItems as $item) {
                if (!is_array($item)) {
                    continue;
                }
                // Komerce v1 memakai key `code` dan `name`; fallback ke `courier_code` & `courier_name`.
                $courierCode = strtolower(trim((string) ($item['code'] ?? ($item['courier_code'] ?? 'unknown'))));
                if ($courierCode === '') {
                    $courierCode = 'unknown';
                }
                $courierName = trim((string) ($item['name'] ?? ($item['courier_name'] ?? strtoupper($courierCode))));
                if ($courierName === '') {
                    $courierName = strtoupper($courierCode);
                }

                if (!isset($normalized[$courierCode])) {
                    $normalized[$courierCode] = [
                        'code' => $courierCode,
                        'name' => $courierName,
                        'costs' => []
                    ];
                }

                $serviceName = (string) ($item['service'] ?? '');
                $description = (string) ($item['description'] ?? ($item['service_description'] ?? $serviceName));
                $normalized[$courierCode]['costs'][] = [
                    'service' => $serviceName,
                    'description' => $description,
                    'cost' => [
                        [
                            'value' => (int) ($item['cost'] ?? 0),
                            'etd' => (string) ($item['etd'] ?? ''),
                            'note' => ''
                        ]
                    ]
                ];
            }

            $list = array_values($normalized);
            return response()->json([
                'success' => true,
                'data' => $list,
                'error_code' => empty($list) ? 'NO_SERVICES_AVAILABLE' : null,
                'message' => empty($list) ? 'Belum ada layanan pengiriman yang tersedia untuk rute tersebut.' : null,
            ]);
        }

        $errorCode = $result['error_code'] ?? 'PROVIDER_ERROR';
        $httpStatus = match ($errorCode) {
            'API_KEY_INVALID' => 401,
            'RATE_LIMITED' => 429,
            'PROVIDER_TIMEOUT' => 504,
            'PROVIDER_UNAVAILABLE' => 503,
            'REGION_ID_INVALID', 'REGION_NOT_FOUND', 'INVALID_WEIGHT' => 422,
            default => ((int) ($result['http_status'] ?? 400) >= 400 ? (int) $result['http_status'] : 400),
        };

        return response()->json([
            'success' => false,
            'error_code' => $errorCode,
            'message' => $result['rajaongkir']['status']['description'] ?? ($result['message'] ?? 'Gagal menghitung ongkos kirim.')
        ], $httpStatus);
    }

    /**
     * List all districts in a city.
     */
    public function districts(Request $request)
    {
        $request->validate([
            'city_id' => 'required'
        ]);

        $result = $this->rajaOngkir->getDistricts($request->city_id);
        if (is_array($result) && ($disabled = $this->disabledIfNecessary($result))) {
            return $disabled;
        }

        // Standard RajaOngkir
        if (isset($result['rajaongkir']['status']['code']) && $result['rajaongkir']['status']['code'] == 200) {
            return response()->json([
                'success' => true,
                'data' => $result['rajaongkir']['results']
            ]);
        }

        // Komerce
        $isKomerceSuccess = (isset($result['status']) && $result['status'] == true) || 
                           (isset($result['meta']['status']) && $result['meta']['status'] == 'success');

        if ($isKomerceSuccess) {
            $reqCityId = (string) $request->city_id;
            // Normalize Komerce district keys
            $normalized = array_map(function($item) use ($reqCityId) {
                return [
                    'subdistrict_id' => (string)($item['kecamatan_id'] ?? ($item['district_id'] ?? ($item['id'] ?? ''))),
                    'subdistrict_name' => $item['kecamatan_name'] ?? ($item['district_name'] ?? ($item['name'] ?? '')),
                    'city_id' => (string)(($item['city_id'] ?? '') !== '' ? $item['city_id'] : $reqCityId),
                ];
            }, $result['data']);

            return response()->json([
                'success' => true,
                'data' => $normalized
            ]);
        }

        return response()->json([
            'success' => false,
            'message' => $result['rajaongkir']['status']['description'] ?? ($result['message'] ?? 'Gagal mengambil data kecamatan.')
        ], 400);
    }

    /**
     * List all sub-districts (kelurahan/desa) in a district.
     */
    public function subdistricts(Request $request)
    {
        $request->validate([
            'district_id' => 'required'
        ]);

        $result = $this->rajaOngkir->getSubdistricts($request->district_id);
        if (is_array($result) && ($disabled = $this->disabledIfNecessary($result))) {
            return $disabled;
        }

        // Standard RajaOngkir (Subdistrict might not be available in Basic/Starter)
        if (isset($result['rajaongkir']['status']['code']) && $result['rajaongkir']['status']['code'] == 200) {
            return response()->json([
                'success' => true,
                'data' => $result['rajaongkir']['results']
            ]);
        }

        // Komerce
        $isKomerceSuccess = (isset($result['status']) && $result['status'] == true) || 
                           (isset($result['meta']['status']) && $result['meta']['status'] == 'success');

        if ($isKomerceSuccess) {
            // Normalize Komerce subdistrict keys
            $normalized = array_map(function($item) {
                return [
                    'id' => (string)($item['village_id'] ?? ($item['id'] ?? '')),
                    'name' => $item['village_name'] ?? ($item['name'] ?? ''),
                    'kecamatan_id' => (string)($item['kecamatan_id'] ?? ($item['district_id'] ?? '')),
                    'zip_code' => $item['zip_code'] ?? '',
                ];
            }, $result['data']);

            return response()->json([
                'success' => true,
                'data' => $normalized
            ]);
        }

        return response()->json([
            'success' => false,
            'message' => $result['rajaongkir']['status']['description'] ?? ($result['message'] ?? 'Gagal mengambil data kelurahan.')
        ], 400);
    }
}
