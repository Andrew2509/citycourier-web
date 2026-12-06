<?php

namespace App\Services;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class RajaOngkirService
{
    protected $apiKey;
    protected $baseUrl;
    protected $accountType;
    protected $provider;
    protected $isSandbox;
    protected int $timeoutSeconds = 15;
    protected int $connectTimeoutSeconds = 5;

    public function __construct(array $override = [])
    {
        $this->apiKey = trim((string) (
            array_key_exists('api_key', $override)
                ? $override['api_key']
                : \App\Models\Setting::get('rajaongkir_api_key', env('RAJAONGKIR_API_KEY', ''))
        ));
        $this->accountType = (string) (
            array_key_exists('account_type', $override) && $override['account_type'] !== ''
                ? $override['account_type']
                : \App\Models\Setting::get('rajaongkir_account_type', env('RAJAONGKIR_ACCOUNT_TYPE', 'starter'))
        );
        $this->provider = (string) (
            array_key_exists('provider', $override) && $override['provider'] !== ''
                ? $override['provider']
                : \App\Models\Setting::get('rajaongkir_provider', env('RAJAONGKIR_PROVIDER', 'komerce'))
        );
        $this->isSandbox = (bool) (
            array_key_exists('sandbox', $override)
                ? $override['sandbox']
                : \App\Models\Setting::get('rajaongkir_sandbox', false)
        );

        // Base URL based on provider and account type
        if ($this->provider === 'komerce') {
            // New Shipping Cost Platform by Komerce (RajaOngkir V2)
            $this->baseUrl = 'https://rajaongkir.komerce.id/api/v1';
        } else {
            if ($this->accountType === 'starter') {
                $this->baseUrl = 'https://api.rajaongkir.com/starter';
            } elseif ($this->accountType === 'basic') {
                $this->baseUrl = 'https://api.rajaongkir.com/basic';
            } else {
                $this->baseUrl = 'https://pro.rajaongkir.com/api';
            }
        }
    }

    /**
     * Check whether Admin enabled the RajaOngkir / shipping rate provider.
     */
    public static function isEnabled(): bool
    {
        if (!\Illuminate\Support\Facades\Schema::hasTable('settings')) {
            return true;
        }

        $raw = \App\Models\Setting::get('rajaongkir_enabled', '1');
        if ($raw === null || $raw === '') {
            return true;
        }

        return filter_var($raw, FILTER_VALIDATE_BOOLEAN);
    }

    private function disabledPayload(): array
    {
        return [
            'status' => false,
            'disabled' => true,
            'message' => 'Layanan tarif & wilayah ekspedisi (RajaOngkir) sedang dinonaktifkan oleh Admin.',
        ];
    }

    /**
     * Check if a valid non-placeholder API key is configured.
     */
    public function hasValidKey(): bool
    {
        if (!self::isEnabled()) {
            return false;
        }

        return !empty($this->apiKey) && $this->apiKey !== 'YOUR_API_KEY_HERE';
    }

    /**
     * Get active provider code ('komerce' or legacy 'rajaongkir').
     */
    public function getProvider()
    {
        return $this->provider;
    }

    /**
     * Get resolved API base URL.
     */
    public function getBaseUrl(): string
    {
        return (string) $this->baseUrl;
    }

    /**
     * Check whether an API key string is present on this instance.
     */
    public function hasApiKey(): bool
    {
        return !empty($this->apiKey) && $this->apiKey !== 'YOUR_API_KEY_HERE';
    }

    private function getHeaders()
    {
        return [
            'key' => $this->apiKey,
            'Accept' => 'application/json',
        ];
    }

    private function httpClient()
    {
        return Http::connectTimeout($this->connectTimeoutSeconds)
            ->timeout($this->timeoutSeconds)
            ->withHeaders($this->getHeaders());
    }

    private function decodeResponse($response): array
    {
        $httpStatus = $response->status();
        $json = $response->json();
        if (is_array($json)) {
            $json['http_status'] = $httpStatus;
            if ($httpStatus >= 400 && empty($json['message'])) {
                $json['message'] = $json['meta']['message']
                    ?? $json['rajaongkir']['status']['description']
                    ?? ('Provider RajaOngkir mengembalikan HTTP ' . $httpStatus . '.');
            }
            return $json;
        }

        return [
            'status' => false,
            'http_status' => $httpStatus,
            'message' => 'Respons tidak valid dari server RajaOngkir (HTTP ' . $httpStatus . ').',
        ];
    }

    private function mapUpstreamFailure(array $decoded, string $origin, string $destination, int $weightGrams): array
    {
        $httpStatus = (int) ($decoded['http_status'] ?? 400);
        $rawMessage = (string) ($decoded['meta']['message']
            ?? $decoded['rajaongkir']['status']['description']
            ?? $decoded['message']
            ?? 'Gagal menghitung ongkos kirim.');

        $errorCode = match (true) {
            $httpStatus === 401 || $httpStatus === 403 => 'API_KEY_INVALID',
            $httpStatus === 429 => 'RATE_LIMITED',
            $httpStatus === 408 || $httpStatus === 504 => 'PROVIDER_TIMEOUT',
            $httpStatus >= 500 => 'PROVIDER_UNAVAILABLE',
            default => 'REGION_ID_INVALID',
        };

        $friendlyMessage = match ($errorCode) {
            'API_KEY_INVALID' => 'Autentikasi API key penyedia ongkos kirim gagal atau tidak valid.',
            'RATE_LIMITED' => 'Permintaan ke penyedia tarif sedang dibatasi (rate limit). Silakan tunggu sebentar dan coba lagi.',
            'PROVIDER_TIMEOUT' => 'Koneksi ke penyedia tarif timeout. Silakan tekan Coba Lagi.',
            'PROVIDER_UNAVAILABLE' => 'Layanan penyedia tarif pengiriman sedang mengalami gangguan. Silakan coba beberapa saat lagi.',
            default => "ID wilayah asal/tujuan tidak valid untuk perhitungan tarif ({$rawMessage}).",
        };

        Log::warning('RajaOngkir upstream error', [
            'error_code' => $errorCode,
            'http_status' => $httpStatus,
            'provider' => $this->provider,
            'origin' => $origin,
            'destination' => $destination,
            'weight_grams' => $weightGrams,
            'upstream_message' => $rawMessage,
        ]);

        return [
            'status' => false,
            'http_status' => $httpStatus,
            'error_code' => $errorCode,
            'message' => $friendlyMessage,
            'upstream_message' => $rawMessage,
        ];
    }

    /**
     * Get all provinces.
     */
    public function getProvinces()
    {
        if (!self::isEnabled()) {
            return $this->disabledPayload();
        }

        try {
            $url = $this->provider === 'komerce'
                ? $this->baseUrl . '/destination/province'
                : $this->baseUrl . '/province';

            $response = $this->httpClient()->get($url);
            return $this->decodeResponse($response);
        } catch (\Exception $e) {
            return ['status' => false, 'message' => $e->getMessage()];
        }
    }

    /**
     * Get cities by province.
     */
    public function getCities($provinceId = null)
    {
        if (!self::isEnabled()) {
            return $this->disabledPayload();
        }

        try {
            if ($this->provider === 'komerce') {
                $url = $this->baseUrl . '/destination/city';
                if ($provinceId) {
                    $url .= '/' . $provinceId;
                }
            } else {
                $url = $this->baseUrl . '/city';
                if ($provinceId) {
                    $url .= '?province=' . $provinceId;
                }
            }

            $response = $this->httpClient()->get($url);
            return $this->decodeResponse($response);
        } catch (\Exception $e) {
            return ['status' => false, 'message' => $e->getMessage()];
        }
    }

    /**
     * Calculate shipping cost.
     *
     * @param string|int $origin District / City ID (Komerce uses district ID)
     * @param string|int $destination District / City ID (Komerce uses district ID)
     * @param int|float $weight Weight in grams
     * @param string $courier jne:pos:tiki:sicepat:jnt
     */
    public function calculateCost($origin, $destination, $weight, $courier)
    {
        if (!self::isEnabled()) {
            return $this->disabledPayload();
        }

        if (!$this->hasApiKey()) {
            Log::error('RajaOngkir API key missing during calculateCost');
            return [
                'status' => false,
                'http_status' => 401,
                'error_code' => 'API_KEY_INVALID',
                'message' => 'API key RajaOngkir belum dikonfigurasi pada server.',
            ];
        }

        $originId = trim((string) $origin);
        $destinationId = trim((string) $destination);
        $weightGrams = (int) round((float) $weight);

        if ($originId === '' || $destinationId === '') {
            return [
                'status' => false,
                'http_status' => 422,
                'error_code' => 'REGION_NOT_FOUND',
                'message' => 'Kode wilayah asal dan tujuan wajib diisi.',
            ];
        }

        if ($weightGrams < 1 || $weightGrams > 1000000) {
            return [
                'status' => false,
                'http_status' => 422,
                'error_code' => 'INVALID_WEIGHT',
                'message' => 'Berat pengiriman harus antara 1 gram hingga 1.000 Kg (1.000.000 gram).',
            ];
        }

        try {
            if ($this->provider === 'komerce') {
                $data = [
                    'origin' => $originId,
                    'destination' => $destinationId,
                    'weight' => $weightGrams,
                    'courier' => $courier,
                    'price' => 'lowest',
                ];

                $response = $this->httpClient()
                    ->asForm()
                    ->post($this->baseUrl . '/calculate/district/domestic-cost', $data);
                $decoded = $this->decodeResponse($response);

                // Jika Komerce menolak ID (HTTP 4xx, mis. client masih mengirim village/domestic-destination ID),
                // coba fallback ke endpoint /calculate/domestic-cost sebelum melaporkan error.
                if ($response->status() === 400 || $response->status() === 404 || $response->status() === 422) {
                    $fallbackResp = $this->httpClient()
                        ->asForm()
                        ->post($this->baseUrl . '/calculate/domestic-cost', $data);
                    $fallbackDecoded = $this->decodeResponse($fallbackResp);
                    $fallbackOk = ($fallbackDecoded['status'] ?? null) === true
                        || (($fallbackDecoded['meta']['status'] ?? '') === 'success');
                    if ($fallbackResp->successful() && $fallbackOk) {
                        return $fallbackDecoded;
                    }
                }

                $isSuccess = ($decoded['status'] ?? null) === true
                    || (($decoded['meta']['status'] ?? '') === 'success');
                if ($response->successful() && $isSuccess) {
                    return $decoded;
                }

                return $this->mapUpstreamFailure($decoded, $originId, $destinationId, $weightGrams);
            } else {
                $response = $this->httpClient()->post($this->baseUrl . '/cost', [
                    'origin' => $originId,
                    'destination' => $destinationId,
                    'weight' => $weightGrams,
                    'courier' => $courier,
                ]);
                $decoded = $this->decodeResponse($response);
                $roCode = (int) ($decoded['rajaongkir']['status']['code'] ?? 0);
                if ($response->successful() && $roCode === 200) {
                    return $decoded;
                }

                return $this->mapUpstreamFailure($decoded, $originId, $destinationId, $weightGrams);
            }
        } catch (ConnectionException $e) {
            Log::warning('RajaOngkir calculateCost timeout/connection error', [
                'provider' => $this->provider,
                'origin' => $originId,
                'destination' => $destinationId,
                'weight_grams' => $weightGrams,
                'error' => $e->getMessage(),
            ]);

            return [
                'status' => false,
                'http_status' => 504,
                'error_code' => 'PROVIDER_TIMEOUT',
                'message' => 'Waktu koneksi ke penyedia tarif habis. Silakan tekan Coba Lagi.',
            ];
        } catch (\Exception $e) {
            Log::error('RajaOngkir calculateCost unexpected error', [
                'provider' => $this->provider,
                'origin' => $originId,
                'destination' => $destinationId,
                'error' => $e->getMessage(),
            ]);

            return [
                'status' => false,
                'http_status' => 503,
                'error_code' => 'PROVIDER_UNAVAILABLE',
                'message' => 'Gagal menghubungi layanan ongkos kirim: ' . $e->getMessage(),
            ];
        }
    }

    /**
     * Get districts (subdistricts) by city.
     */
    public function getDistricts($cityId)
    {
        if (!self::isEnabled()) {
            return $this->disabledPayload();
        }

        try {
            if ($this->provider === 'komerce') {
                $url = $this->baseUrl . '/destination/district/' . $cityId;
            } else {
                $url = $this->baseUrl . '/subdistrict?city=' . $cityId;
            }

            $response = $this->httpClient()->get($url);
            return $this->decodeResponse($response);
        } catch (\Exception $e) {
            return ['status' => false, 'message' => $e->getMessage()];
        }
    }

    /**
     * Get subdistricts (kelurahan) by district (kecamatan).
     * Only for Komerce.
     */
    public function getSubdistricts($districtId)
    {
        if (!self::isEnabled()) {
            return $this->disabledPayload();
        }

        try {
            if ($this->provider === 'komerce') {
                $url = $this->baseUrl . '/destination/sub-district/' . $districtId;
                $response = $this->httpClient()->get($url);
                return $this->decodeResponse($response);
            }

            return ['status' => false, 'message' => 'Not supported by this provider'];
        } catch (\Exception $e) {
            return ['status' => false, 'message' => $e->getMessage()];
        }
    }

    public function searchDestination($keyword)
    {
        if (!self::isEnabled()) {
            return $this->disabledPayload();
        }

        try {
            if ($this->provider === 'komerce') {
                $url = $this->baseUrl . '/destination/domestic-destination?search=' . urlencode($keyword);
                $response = $this->httpClient()->get($url);
                return $this->decodeResponse($response);
            }

            return ['status' => false, 'message' => 'Pencarian hanya didukung untuk provider Komerce.'];
        } catch (\Exception $e) {
            return ['status' => false, 'message' => $e->getMessage()];
        }
    }
}
