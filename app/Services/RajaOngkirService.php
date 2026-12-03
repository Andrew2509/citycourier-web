<?php

namespace App\Services;

use Illuminate\Support\Facades\Http;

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
        $json = $response->json();
        if (is_array($json)) {
            return $json;
        }

        return [
            'status' => false,
            'http_status' => $response->status(),
            'message' => 'Respons tidak valid dari server RajaOngkir (HTTP ' . $response->status() . ').',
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
     * @param int $origin City ID
     * @param int $destination City ID
     * @param int $weight Weight in grams
     * @param string $courier jne, pos, tiki
     */
    public function calculateCost($origin, $destination, $weight, $courier)
    {
        if (!self::isEnabled()) {
            return $this->disabledPayload();
        }

        try {
            if ($this->provider === 'komerce') {
                $url = $this->baseUrl . '/calculate/district/domestic-cost';
                $data = [
                    'origin' => $origin,
                    'destination' => $destination,
                    'weight' => $weight,
                    'courier' => $courier,
                    'price' => 'lowest',
                ];

                $response = $this->httpClient()
                    ->asForm()
                    ->post($url, $data);
            } else {
                $response = $this->httpClient()->post($this->baseUrl . '/cost', [
                    'origin' => $origin,
                    'destination' => $destination,
                    'weight' => $weight,
                    'courier' => $courier,
                ]);
            }

            return $this->decodeResponse($response);
        } catch (\Exception $e) {
            return ['status' => false, 'message' => $e->getMessage()];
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
