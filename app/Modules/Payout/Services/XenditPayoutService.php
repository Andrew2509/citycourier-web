<?php

namespace App\Modules\Payout\Services;

use App\Modules\Payment\Services\GatewayCredentialsResolver;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * Capability adapter khusus Xendit Payouts v2 (Money-Out).
 *
 * Endpoint resmi (docs.xendit.co):
 * - GET  /payouts_channels
 * - POST /v2/payouts (dengan header Idempotency-key)
 * - GET  /v2/payouts/{id} & GET /v2/payouts?reference_id=...
 * - Webhook verification via header x-callback-token
 */
class XenditPayoutService
{
    /**
     * Kanal bank Indonesia yang didukung Xendit Payouts v2 (IDR).
     *
     * @var array<string, string>
     */
    public const BANK_CHANNELS = [
        'ID_BCA' => 'Bank BCA',
        'ID_BRI' => 'Bank BRI',
        'ID_BNI' => 'Bank BNI',
        'ID_MANDIRI' => 'Bank Mandiri',
        'ID_PERMATA' => 'Bank Permata',
        'ID_CIMB' => 'Bank CIMB Niaga',
        'ID_BSI' => 'Bank Syariah Indonesia (BSI)',
    ];

    /**
     * Kanal e-wallet Indonesia yang didukung Xendit Payouts v2 (IDR).
     *
     * @var array<string, string>
     */
    public const EWALLET_CHANNELS = [
        'ID_DANA' => 'DANA',
        'ID_OVO' => 'OVO',
        'ID_GOPAY' => 'GoPay',
        'ID_SHOPEEPAY' => 'ShopeePay',
        'ID_LINKAJA' => 'LinkAja',
    ];

    public function __construct(
        private readonly GatewayCredentialsResolver $credentials
    ) {}

    public function isConfigured(): bool
    {
        $creds = $this->credentials->xendit();

        return $creds['enabled'] && $creds['configured'];
    }

    public function normalizeChannelCode(string $code): string
    {
        $upper = strtoupper(trim($code));
        if ($upper === '') {
            return '';
        }

        return str_starts_with($upper, 'ID_') ? $upper : 'ID_'.$upper;
    }

    /**
     * Kembalikan katalog kanal payout yang benar-benar didukung oleh Xendit untuk negara ID / IDR.
     * Bila kredensial Xendit aktif & fetch live `/payouts_channels` diizinkan di config,
     * daftar akan difilter terhadap kanal aktif dari API Xendit; jika offline/belum diset,
     * tetap memakai daftar kanal terverifikasi (tanpa membuka kanal tidak dikenal).
     *
     * @return array{bank: array<string, string>, ewallet: array<string, string>}
     */
    public function availablePayoutChannels(bool $forceRefresh = false): array
    {
        $catalog = [
            'bank' => self::BANK_CHANNELS,
            'ewallet' => self::EWALLET_CHANNELS,
        ];

        $disabledChannels = array_map(
            fn ($c) => $this->normalizeChannelCode((string) $c),
            (array) config('payment_wallet.xendit.disabled_payout_channels', [])
        );

        foreach (['bank', 'ewallet'] as $type) {
            foreach ($disabledChannels as $blocked) {
                unset($catalog[$type][$blocked]);
            }
        }

        $shouldFetchLive = (bool) config('payment_wallet.xendit.sync_payout_channels', false);
        $creds = $this->credentials->xendit();
        if (! $shouldFetchLive || ! $creds['enabled'] || ! $creds['configured']) {
            return $catalog;
        }

        $cacheKey = 'xendit:payout_channels:'.md5($creds['base_url'].'|'.substr($creds['secret_key'], 0, 12));
        if ($forceRefresh) {
            Cache::forget($cacheKey);
        }

        $liveCodes = Cache::remember($cacheKey, now()->addMinutes(10), function () use ($creds) {
            try {
                $response = Http::timeout($creds['timeout_seconds'])
                    ->withBasicAuth($creds['secret_key'], '')
                    ->get("{$creds['base_url']}/payouts_channels", ['currency' => 'IDR']);

                if (! $response->successful()) {
                    return null;
                }

                $items = $response->json();
                if (! is_array($items)) {
                    return null;
                }

                $codes = [];
                foreach ($items as $item) {
                    if (! is_array($item)) {
                        continue;
                    }
                    $code = strtoupper((string) ($item['channel_code'] ?? ''));
                    if ($code !== '') {
                        $codes[$code] = true;
                    }
                }

                return $codes;
            } catch (\Throwable) {
                return null;
            }
        });

        if (is_array($liveCodes) && ! empty($liveCodes)) {
            foreach (['bank', 'ewallet'] as $type) {
                $catalog[$type] = array_filter(
                    $catalog[$type],
                    fn ($label, $code) => isset($liveCodes[$code]),
                    ARRAY_FILTER_USE_BOTH
                );
            }
        }

        return $catalog;
    }

    public function isChannelSupported(string $destinationType, string $channelCode): bool
    {
        $type = strtolower(trim($destinationType));
        if (! in_array($type, ['bank', 'ewallet'], true)) {
            return false;
        }

        $normalized = $this->normalizeChannelCode($channelCode);
        $channels = $this->availablePayoutChannels();

        return array_key_exists($normalized, $channels[$type] ?? []);
    }

    /**
     * @return array{valid: bool, account_holder_name: string|null, message: string|null}
     */
    public function validateDestination(
        string $channelCode,
        string $accountNumber,
        string $accountHolderName,
        ?string $destinationType = null
    ): array {
        $normalized = $this->normalizeChannelCode($channelCode);
        $cleanNumber = preg_replace('/\s+|-/', '', $accountNumber) ?? '';

        $type = $destinationType ? strtolower(trim($destinationType)) : (
            array_key_exists($normalized, self::EWALLET_CHANNELS) ? 'ewallet' : 'bank'
        );

        if (! $this->isChannelSupported($type, $normalized)) {
            return [
                'valid' => false,
                'account_holder_name' => null,
                'message' => "Kanal {$normalized} tidak didukung oleh layanan payout Xendit.",
            ];
        }

        $minDigits = $type === 'ewallet' ? 9 : 6;
        $valid = strlen($cleanNumber) >= $minDigits && preg_match('/^[0-9]+$/', $cleanNumber) === 1;

        return [
            'valid' => $valid,
            'account_holder_name' => $valid ? trim($accountHolderName) : null,
            'message' => $valid ? 'Format rekening tervalidasi untuk kanal '.$normalized.'.' : 'Nomor rekening/e-wallet tidak valid.',
        ];
    }

    /**
     * Kirim payout via Xendit Payouts API v2 (POST /v2/payouts).
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function createPayout(array $payload): array
    {
        $creds = $this->credentials->xendit();
        if (! $creds['enabled']) {
            throw new RuntimeException('PROVIDER_DISABLED:Gateway Xendit sedang dinonaktifkan oleh Admin.');
        }
        if (! $creds['configured']) {
            throw new RuntimeException('Xendit secret key is not configured for payouts.');
        }
        if (! empty($creds['environment_mismatch'])) {
            throw new RuntimeException((string) ($creds['environment_mismatch_message'] ?? 'Environment Xendit tidak sesuai dengan secret key.'));
        }

        $channelCode = $this->normalizeChannelCode((string) ($payload['channel_code'] ?? ''));
        $isEwallet = array_key_exists($channelCode, self::EWALLET_CHANNELS);
        $destType = (string) ($payload['destination_type'] ?? ($isEwallet ? 'ewallet' : 'bank'));

        if (! $this->isChannelSupported($destType, $channelCode)) {
            throw new RuntimeException("Kanal {$channelCode} tidak didukung untuk payout Xendit.");
        }

        $baseUrl = $creds['base_url'];
        $secretKey = $creds['secret_key'];
        $timeout = $creds['timeout_seconds'];

        $reference = (string) $payload['reference'];
        $idempotencyKey = (string) ($payload['idempotency_key'] ?? $reference);
        $accountNumber = $this->formatAccountNumberForPayout($destType, (string) $payload['account_number']);

        $body = [
            'reference_id' => $reference,
            'channel_code' => $channelCode,
            'channel_properties' => [
                'account_number' => $accountNumber,
                'account_holder_name' => trim((string) ($payload['account_holder_name'] ?? 'Pemilik Akun')),
            ],
            'amount' => (int) $payload['amount'],
            'description' => (string) ($payload['description'] ?? 'City Courier Payout '.$reference),
            'currency' => 'IDR',
        ];

        $response = Http::timeout($timeout)
            ->withBasicAuth($secretKey, '')
            ->withHeaders([
                'Idempotency-key' => $idempotencyKey,
            ])
            ->post("{$baseUrl}/v2/payouts", $body);

        if (! $response->successful()) {
            $httpStatus = $response->status();
            $errJson = $response->json() ?: [];
            $errCode = (string) ($errJson['error_code'] ?? ('HTTP_'.$httpStatus));
            $errMessage = (string) ($errJson['message'] ?? ('HTTP '.$httpStatus));

            if (in_array($httpStatus, [408, 429, 500, 502, 503, 504], true)) {
                throw new RuntimeException("Xendit payout gateway timeout/unavailable ({$errCode}): {$errMessage}");
            }

            throw new RuntimeException("Xendit payout failed ({$errCode}): {$errMessage}");
        }

        $json = $response->json() ?: [];
        $rawStatus = strtoupper(trim((string) ($json['status'] ?? 'ACCEPTED')));
        $requiresAction = $rawStatus === 'REQUIRES_ACTION';

        return [
            'provider' => 'xendit',
            'mode' => $creds['is_sandbox'] ? 'sandbox' : 'production',
            'is_simulated' => false,
            'provider_reference' => (string) ($json['id'] ?? $reference),
            'status' => $this->normalizeStatus($rawStatus),
            'raw_status' => $rawStatus,
            'requires_action' => $requiresAction,
            'estimated_arrival_time' => $json['estimated_arrival_time'] ?? null,
            'failure_code' => $json['failure_code'] ?? ($requiresAction ? 'REQUIRES_ACTION' : null),
            'failure_reason' => $json['failure_reason'] ?? ($requiresAction ? 'Payout membutuhkan tindakan lanjutan di Xendit (REQUIRES_ACTION).' : null),
            'raw_payload' => $json,
        ];
    }

    /**
     * Cek status payout ke Xendit (GET /v2/payouts/{id} atau ?reference_id=...).
     *
     * @return array<string, mixed>
     */
    public function getPayoutStatus(string $providerReference, ?string $referenceId = null): array
    {
        $creds = $this->credentials->xendit();
        if (! $creds['configured']) {
            throw new RuntimeException('Xendit secret key is not configured.');
        }
        if (! empty($creds['environment_mismatch'])) {
            throw new RuntimeException((string) ($creds['environment_mismatch_message'] ?? 'Environment Xendit tidak sesuai dengan secret key.'));
        }

        $baseUrl = $creds['base_url'];
        $secretKey = $creds['secret_key'];
        $timeout = $creds['timeout_seconds'];

        if ($providerReference === '' && ($referenceId === null || $referenceId === '')) {
            return [
                'status' => 'unknown',
                'provider_reference' => $providerReference,
                'failure_code' => null,
                'failure_reason' => 'Missing payout reference for Xendit inquiry.',
                'raw_payload' => [],
            ];
        }

        $json = [];
        $response = null;

        if ($providerReference !== '') {
            $response = Http::timeout($timeout)
                ->withBasicAuth($secretKey, '')
                ->get("{$baseUrl}/v2/payouts/{$providerReference}");
            if ($response->successful()) {
                $rawJson = $response->json() ?: [];
                $json = is_array($rawJson['data'] ?? null) ? $rawJson['data'] : $rawJson;
            }
        }

        if ((empty($json) || ! isset($json['status'])) && is_string($referenceId) && $referenceId !== '') {
            $response = Http::timeout($timeout)
                ->withBasicAuth($secretKey, '')
                ->get("{$baseUrl}/v2/payouts", ['reference_id' => $referenceId]);
            if ($response->successful()) {
                $list = $response->json() ?: [];
                $candidate = is_array($list['data'] ?? null)
                    ? ($list['data'][0] ?? [])
                    : ($list[0] ?? (isset($list['status']) ? $list : []));
                if (is_array($candidate) && ! empty($candidate)) {
                    $json = $candidate;
                }
            }
        }

        if (! $response || ! $response->successful() || empty($json)) {
            return [
                'status' => 'unknown',
                'provider_reference' => $providerReference,
                'failure_code' => null,
                'failure_reason' => 'Unable to verify payout status from Xendit.',
                'raw_payload' => [],
            ];
        }

        $rawStatus = strtoupper(trim((string) ($json['status'] ?? 'PROCESSING')));
        $requiresAction = $rawStatus === 'REQUIRES_ACTION';

        return [
            'status' => $this->normalizeStatus($rawStatus),
            'raw_status' => $rawStatus,
            'requires_action' => $requiresAction,
            'estimated_arrival_time' => $json['estimated_arrival_time'] ?? null,
            'provider_reference' => (string) ($json['id'] ?? $providerReference),
            'failure_code' => $json['failure_code'] ?? ($requiresAction ? 'REQUIRES_ACTION' : null),
            'failure_reason' => $json['failure_reason'] ?? $json['failure_code'] ?? ($requiresAction ? 'Payout membutuhkan tindakan lanjutan di Xendit (REQUIRES_ACTION).' : null),
            'raw_payload' => $json,
        ];
    }

    public function verifyWebhookSignature(array $headers, string $rawBody, array $payload): bool
    {
        $configuredToken = $this->credentials->xendit()['callback_token'];
        if ($configuredToken === '') {
            return false;
        }

        $incoming = '';
        foreach ($headers as $key => $val) {
            if (strtolower((string) $key) === 'x-callback-token') {
                $incoming = is_array($val) ? (string) ($val[0] ?? '') : (string) $val;
                break;
            }
        }

        return $incoming !== '' && hash_equals($configuredToken, $incoming);
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function parsePayoutWebhook(array $payload): array
    {
        $data = is_array($payload['data'] ?? null) ? $payload['data'] : $payload;
        $event = (string) ($payload['event'] ?? 'xendit.payout');

        $rawStatus = strtoupper(trim((string) ($data['status'] ?? $payload['status'] ?? match ($event) {
            'payout.succeeded', 'v3_payout.succeeded', 'disbursement.succeeded', 'disbursement.completed' => 'SUCCEEDED',
            'payout.failed', 'v3_payout.failed', 'disbursement.failed' => 'FAILED',
            'payout.reversed', 'v3_payout.reversed', 'disbursement.reversed' => 'REVERSED',
            'payout.requires_action' => 'REQUIRES_ACTION',
            default => 'PROCESSING',
        })));
        $requiresAction = $rawStatus === 'REQUIRES_ACTION';

        return [
            'event_type' => $event,
            'external_id' => (string) ($data['reference_id'] ?? $payload['reference_id'] ?? $data['external_id'] ?? $payload['external_id'] ?? ''),
            'provider_reference' => (string) ($data['id'] ?? $payload['id'] ?? ''),
            'status' => $this->normalizeStatus($rawStatus),
            'raw_status' => $rawStatus,
            'requires_action' => $requiresAction,
            'estimated_arrival_time' => $data['estimated_arrival_time'] ?? null,
            'failure_code' => $data['failure_code'] ?? $payload['failure_code'] ?? ($requiresAction ? 'REQUIRES_ACTION' : null),
            'failure_reason' => $data['failure_reason'] ?? $data['failure_code'] ?? $payload['failure_code'] ?? ($requiresAction ? 'Payout membutuhkan tindakan lanjutan di Xendit (REQUIRES_ACTION).' : null),
        ];
    }

    private function formatAccountNumberForPayout(string $destType, string $rawNumber): string
    {
        $digits = preg_replace('/\D+/', '', $rawNumber) ?? '';
        if ($destType === 'ewallet' && str_starts_with($digits, '62')) {
            return '0'.substr($digits, 2);
        }

        return $digits;
    }

    private function normalizeStatus(string $status): string
    {
        return match (strtoupper(trim($status))) {
            'SUCCEEDED', 'COMPLETED', 'SETTLED', 'SUCCESS' => 'completed',
            'FAILED', 'CANCELLED', 'CANCELED', 'EXPIRED', 'VOIDED' => 'failed',
            'REVERSED' => 'reversed',
            'REQUIRES_ACTION', 'ACCEPTED', 'PENDING', 'PROCESSING', 'LOCKED', 'REQUESTED' => 'processing',
            default => 'processing',
        };
    }
}
