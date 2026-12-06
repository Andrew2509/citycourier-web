<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Setting;
use App\Modules\Chat\Models\WhatsappContact;
use App\Modules\Chat\Models\WhatsappMessageLog;
use App\Modules\Payment\Services\GatewayCredentialsResolver;
use App\Modules\Wallet\Services\WalletLedgerManager;
use App\Modules\WhatsApp\Services\WhatsAppCloudClient;
use App\Services\DanaService;
use App\Services\FonnteWhatsAppService;
use App\Services\IpaymuPaymentService;
use App\Services\iPaymuService;
use App\Services\KomercePaymentService;
use App\Services\MapService;
use App\Services\OvoService;
use App\Services\RajaOngkirService;
use App\Services\TomTomTrafficService;
use App\Services\WhatsAppManager;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

class SettingController extends Controller
{
    /**
     * Show the unified Providers page (all provider cards in one view).
     */
    public function providers()
    {
        $whatsapp = [
            'token' => Setting::get('fonnte_token', env('FONNTE_TOKEN')),
            'send_number' => Setting::get('fonnte_send_number', env('FONNTE_SEND_NUMBER', '')),
            'provider' => Setting::get('whatsapp_provider', env('WHATSAPP_PROVIDER', 'fonnte')),
        ];

        $rajaongkir = [
            'api_key' => Setting::get('rajaongkir_api_key', env('RAJAONGKIR_API_KEY')),
            'account_type' => Setting::get('rajaongkir_account_type', env('RAJAONGKIR_ACCOUNT_TYPE', 'starter')),
            'provider' => Setting::get('rajaongkir_provider', env('RAJAONGKIR_PROVIDER', 'komerce')),
        ];
        $rajaongkir_sandbox = Setting::get('rajaongkir_sandbox');

        $payment = [
            'api_key' => Setting::get('komerce_payment_api_key', env('KOMERCE_PAYMENT_API_KEY', '')),
            'env' => Setting::get('komerce_payment_env', env('KOMERCE_PAYMENT_ENV', 'sandbox')),
            'callback_key' => Setting::get('komerce_payment_callback_key', env('KOMERCE_PAYMENT_CALLBACK_KEY', '')),
        ];

        $mapProvider = Setting::get('map_provider', env('MAP_PROVIDER', 'osrm'));
        $map = [
            'provider' => $mapProvider,
            'base_url' => Setting::get('map_base_url', env('MAP_BASE_URL', MapService::defaultBaseUrl($mapProvider))),
            'api_key' => Setting::get('map_api_key', env('MAP_API_KEY', '')),
        ];

        $gatewayResolver = app(GatewayCredentialsResolver::class);
        $xenditRaw = $gatewayResolver->xendit();
        $xendit = [
            'environment' => $xenditRaw['environment'],
            'environment_mismatch' => $xenditRaw['environment_mismatch'],
            'environment_mismatch_message' => $xenditRaw['environment_mismatch_message'],
            'base_url' => $xenditRaw['base_url'],
            'public_key' => $xenditRaw['public_key'],
            'configured' => $xenditRaw['configured'],
            'has_callback_token' => $xenditRaw['has_callback_token'],
            'is_sandbox' => $xenditRaw['is_sandbox'],
            'secret_masked' => $xenditRaw['secret_masked'],
            'callback_masked' => $xenditRaw['callback_masked'],
            'source' => $xenditRaw['source'],
            'payment_webhook_url' => url('/api/v1/webhooks/xendit/payment'),
            'payout_webhook_url' => url('/api/v1/webhooks/xendit/payout'),
            'is_active_payment' => Setting::get('payment_active_provider', config('payment_wallet.active_payment_provider', 'xendit')) === 'xendit',
            'is_active_payout' => Setting::get('payout_active_provider', config('payment_wallet.active_payout_provider', 'xendit')) === 'xendit',
        ];

        $tomtomRaw = method_exists($gatewayResolver, 'tomtom')
            ? $gatewayResolver->tomtom()
            : [
                'enabled' => $gatewayResolver->isEnabled('tomtom', true),
                'base_url' => (string) config('services.tomtom.base_url', 'https://api.tomtom.com'),
                'configured' => trim((string) config('services.tomtom.api_key', '')) !== '',
                'api_key_masked' => '',
                'timeout_seconds' => (int) config('services.tomtom.timeout_seconds', 10),
                'cache_ttl_seconds' => (int) config('services.tomtom.flow_cache_ttl_seconds', 60),
                'source' => trim((string) config('services.tomtom.api_key', '')) !== '' ? 'env' : 'none',
            ];
        $tomtom = [
            'enabled' => $tomtomRaw['enabled'],
            'base_url' => $tomtomRaw['base_url'],
            'configured' => $tomtomRaw['configured'],
            'api_key_masked' => $tomtomRaw['api_key_masked'],
            'timeout_seconds' => $tomtomRaw['timeout_seconds'],
            'cache_ttl_seconds' => $tomtomRaw['cache_ttl_seconds'],
            'source' => $tomtomRaw['source'],
        ];

        $whatsappCloudRaw = $gatewayResolver->whatsappCloud();
        $optedInCount = 0;
        $windowOpenCount = 0;
        $recentWaLogs = [];
        if (Schema::hasTable('whatsapp_contacts')) {
            $optedInCount = WhatsappContact::query()
                ->where('opt_in_status', WhatsappContact::OPT_IN)
                ->count();
            $windowOpenCount = WhatsappContact::query()
                ->where('opt_in_status', WhatsappContact::OPT_IN)
                ->whereNotNull('window_expires_at')
                ->where('window_expires_at', '>', now())
                ->count();
        }
        if (Schema::hasTable('whatsapp_message_logs')) {
            $recentWaLogs = WhatsappMessageLog::query()
                ->orderByDesc('id')
                ->limit(5)
                ->get(['id', 'direction', 'http_status', 'processing_status', 'error_message', 'created_at'])
                ->map(fn (WhatsappMessageLog $log): array => [
                    'id' => (int) $log->id,
                    'direction' => (string) $log->direction,
                    'http_status' => $log->http_status !== null ? (int) $log->http_status : null,
                    'processing_status' => (string) $log->processing_status,
                    'error_message' => $log->error_message,
                    'time' => $log->created_at?->format('d/m H:i:s'),
                ])
                ->all();
        }

        $whatsappCloud = [
            'enabled' => $whatsappCloudRaw['enabled'],
            'base_url' => $whatsappCloudRaw['base_url'],
            'api_version' => $whatsappCloudRaw['api_version'],
            'phone_number_id' => $whatsappCloudRaw['phone_number_id'],
            'waba_id' => $whatsappCloudRaw['waba_id'],
            'access_token_masked' => $whatsappCloudRaw['access_token_masked'],
            'app_secret_masked' => $whatsappCloudRaw['app_secret_masked'],
            'verify_token_masked' => $whatsappCloudRaw['verify_token_masked'],
            'utility_template_name' => $whatsappCloudRaw['utility_template_name'],
            'utility_template_language' => $whatsappCloudRaw['utility_template_language'],
            'window_hours' => $whatsappCloudRaw['window_hours'],
            'timeout_seconds' => $whatsappCloudRaw['timeout_seconds'],
            'configured' => $whatsappCloudRaw['configured'],
            'webhook_ready' => $whatsappCloudRaw['webhook_ready'],
            'source' => $whatsappCloudRaw['source'],
            'webhook_url' => url('/api/v1/whatsapp/webhook'),
            'opted_in_count' => $optedInCount,
            'window_open_count' => $windowOpenCount,
            'recent_logs' => $recentWaLogs,
        ];

        $providerStates = [
            'whatsapp' => $gatewayResolver->isEnabled('whatsapp', true),
            'whatsapp_cloud' => $whatsappCloudRaw['enabled'],
            'map' => $gatewayResolver->isEnabled('map', true),
            'rajaongkir' => $gatewayResolver->isEnabled('rajaongkir', true),
            'xendit' => $xenditRaw['enabled'],
            'tomtom' => $tomtomRaw['enabled'],
        ];

        return view('admin.settings.providers', compact('whatsapp', 'whatsappCloud', 'rajaongkir', 'rajaongkir_sandbox', 'payment', 'map', 'xendit', 'tomtom', 'providerStates'));
    }

    // iPaymu (Payout/Disbursement) Settings
    // ─────────────────────────────────────────────────────────────

    /**
     * Show iPaymu settings form.
     * Nilai default diambil dari credentials() (Settings DB → fallback env).
     */
    public function ipaymu()
    {
        $settings = iPaymuService::credentials();
        $settings['webhook_url'] = url('/api/ipaymu/webhook');

        return view('admin.settings.ipaymu', compact('settings'));
    }

    /**
     * Update iPaymu settings (disimpan ke tabel Settings).
     */
    public function updateIpaymu(Request $request)
    {
        $request->validate([
            'ipaymu_base_url' => 'required|url',
            'ipaymu_va' => 'required|string|max:64',
            'ipaymu_api_key' => 'required|string|min:8',
            'ipaymu_buyer_email' => 'nullable|email|max:150',
            'ipaymu_payment_mode' => 'nullable|in:direct,redirect,auto',
            'ipaymu_timeout' => 'nullable|integer|min:5|max:120',
        ]);

        $normalizedBaseUrl = iPaymuService::normalizeBaseUrl($request->ipaymu_base_url);
        Setting::set('ipaymu_base_url', $normalizedBaseUrl, 'ipaymu');
        Setting::set('ipaymu_va', $request->ipaymu_va, 'ipaymu');
        Setting::set('ipaymu_api_key', trim($request->ipaymu_api_key), 'ipaymu');
        // Form Provider ringkas tidak mengirim field ini → jangan menimpa
        // pilihan yang sudah disimpan dari halaman Konfigurasi Lengkap.
        if ($request->filled('ipaymu_payment_mode')) {
            Setting::set('ipaymu_payment_mode', (string) $request->input('ipaymu_payment_mode'), 'ipaymu');
        }
        Setting::set(
            'ipaymu_payout_enabled',
            $request->boolean('ipaymu_payout_enabled') ? '1' : '0',
            'ipaymu'
        );
        Setting::set('ipaymu_timeout', (string) ($request->ipaymu_timeout ?? 30), 'ipaymu');
        // Email nyata yang dipakai bila email pembeli tidak layak;
        // menghindari penolakan iPaymu "Suspicious buyer".
        Setting::set('ipaymu_buyer_email', trim((string) $request->input('ipaymu_buyer_email', '')), 'ipaymu');

        // merchant_id & secret bersifat sensitif: hanya ditimpa bila memang
        // dikirim, supaya simpan cepat tidak menghapus nilai yang sudah ada.
        foreach (['ipaymu_merchant_id', 'ipaymu_secret_key', 'ipaymu_webhook_secret'] as $sensitiveKey) {
            if ($request->has($sensitiveKey)) {
                Setting::set($sensitiveKey, trim((string) $request->input($sensitiveKey, '')), 'ipaymu');
            }
        }

        iPaymuService::flushCredentialsCache();

        return redirect()->back()->with('success', 'Pengaturan iPaymu berhasil diperbarui.');
    }

    /**
     * Test koneksi iPaymu via inquiry transaksi dummy.
     * Menerima kredensial lewat request agar admin bisa test SEBELUM menyimpan.
     */
    public function testIpaymu(Request $request)
    {
        try {
            $current = iPaymuService::credentials();

            $override = [
                'base_url' => iPaymuService::normalizeBaseUrl(
                    (string) ($request->input('ipaymu_base_url') ?: $current['base_url'])
                ),
                'va' => trim((string) ($request->input('ipaymu_va') ?: $current['va'])),
                'merchant_id' => trim((string) ($request->input('ipaymu_merchant_id') ?: $current['merchant_id'])),
                'api_key' => trim((string) ($request->input('ipaymu_api_key') ?: $current['api_key'])),
                'secret_key' => $request->filled('ipaymu_secret_key')
                    ? trim((string) $request->input('ipaymu_secret_key'))
                    : $current['secret_key'],
                'timeout' => (int) ($request->input('ipaymu_timeout') ?: $current['timeout']),
            ];

            if (empty($override['api_key']) || empty($override['va'] ?: $override['merchant_id'])) {
                return response()->json([
                    'success' => false,
                    'message' => 'API Key dan VA iPaymu wajib diisi sebelum test koneksi.',
                ], 422);
            }

            $service = new iPaymuService($override);
            $result = $service->inquire('CITY-COURIER-TEST-CONNECTION-'.time());

            // interpretResponse() mengembalikan http_code terstruktur di level
            // hasil, dan raw = isi body provider (bukan envelope HTTP).
            $httpCode = (int) ($result['http_code'] ?? 0);
            $errorMessage = strtolower((string) ($result['error'] ?? ''));
            $rawBody = is_array($result['raw'] ?? null) ? $result['raw'] : [];
            $rawMsg = $rawBody['Message'] ?? $rawBody['message']
                ?? $rawBody['Msg'] ?? $rawBody['msg']
                ?? $rawBody['error'] ?? $rawBody['Error']
                ?? $rawBody['StatusDesc'] ?? '';
            if (is_array($rawMsg)) {
                $rawMsg = json_encode($rawMsg) ?: '';
            }
            $providerMsg = strtolower((string) $rawMsg);

            // Respons bisnis "transaksi tidak ditemukan" tetap membuktikan:
            // server dijangkau, tanda tangan diterima, hanya id dummy yang
            // memang tidak ada.
            $isDataNotFound = str_contains($providerMsg, 'tidak ada')
                || str_contains($providerMsg, 'not found');
            $isRouteNotFound = str_contains($providerMsg, 'could not be found');

            // Respons bisnis "transaksi not found" (iPaymu balas HTTP 400 untuk
            // error bisnis) atau HTTP < 400 sama-sama membuktikan server dijangkau,
            // tanda tangan, dan kredensial diterima. Sekalian uji GET payment-channels
            // agar Admin tahu apakah saluran VA & QRIS Checkout ikut aktif.
            if ($httpCode > 0 && (($isDataNotFound && ! $isRouteNotFound) || $httpCode < 400)) {
                $channelSummary = $this->probeIpaymuCheckoutChannels($service);
                $baseMsg = $isDataNotFound
                    ? "Koneksi iPaymu Berhasil! Server {$override['base_url']} merespons, tanda tangan & kredensial API diterima."
                    : "Koneksi iPaymu Berhasil! Server {$override['base_url']} merespons (HTTP {$httpCode}) dan tanda tangan API diterima.";

                return response()->json([
                    'success' => $channelSummary['ok'],
                    'message' => $baseMsg.' '.$channelSummary['message'],
                    'data' => [
                        'inquire' => $result,
                        'channels' => $channelSummary['summary'],
                    ],
                ], $channelSummary['ok'] ? 200 : 400);
            }

            // HTTP 404 rute → base URL / path endpoint keliru (bukan masalah
            // kredensial). Beri petunjuk yang bisa ditindaklanjuti langsung.
            if ($isRouteNotFound || $httpCode === 404) {
                return response()->json([
                    'success' => false,
                    'message' => 'Endpoint iPaymu tidak ditemukan (HTTP 404). Periksa API Base URL: harusnya hanya host, '
                        ."mis. https://sandbox.ipaymu.com — path /api/v2/... ditambahkan otomatis oleh backend. Diterima: {$override['base_url']}",
                ], 400);
            }

            // Bedakan error autentikasi dari penolakan biasa.
            $isAuthIssue = str_contains($errorMessage, 'sign') ||
                str_contains($errorMessage, 'api key') ||
                str_contains($errorMessage, 'apikey') ||
                str_contains($errorMessage, 'unauthorized') ||
                str_contains($errorMessage, 'auth') ||
                $httpCode === 401 || $httpCode === 403;

            return response()->json([
                'success' => false,
                'message' => $isAuthIssue
                    ? 'Server iPaymu menolak kredensial. Periksa API Key, VA, atau mode sandbox/production.'
                        .($providerMsg !== '' ? ' Alasan server: '.$providerMsg : '.')
                    : 'Koneksi Gagal: '.($result['error'] ?? 'Tidak dapat menghubungi server iPaymu.'),
                'data' => $result,
            ], $isAuthIssue ? 401 : 400);
        } catch (\Throwable $e) {
            return response()->json([
                'success' => false,
                'message' => 'Koneksi Gagal (Exception): '.$e->getMessage(),
            ], 400);
        }
    }

    /**
     * Probe saluran Checkout (VA & QRIS) langsung ke GET /api/v2/payment-channels
     * memakai instance iPaymuService hasil form saat ini.
     *
     * @return array{ok:bool, message:string, summary:array<string, mixed>}
     */
    private function probeIpaymuCheckoutChannels(iPaymuService $service): array
    {
        $channelsRes = $service->paymentChannels();
        if (! ($channelsRes['success'] ?? false) || ! is_array($channelsRes['data'] ?? null)) {
            $err = (string) ($channelsRes['error'] ?? 'gagal membaca payment-channels');

            return [
                'ok' => false,
                'message' => "Namun saluran Checkout (VA & QRIS) gagal dimuat: {$err}.",
                'summary' => ['va_count' => 0, 'qris_count' => 0, 'error' => $err],
            ];
        }

        $methods = app(IpaymuPaymentService::class)
            ->extractActiveCheckoutMethods($channelsRes['data']);
        $vaCount = count(array_filter($methods, fn ($m) => ($m['group'] ?? '') === 'virtual_account'));
        $qrisCount = count(array_filter($methods, fn ($m) => ($m['group'] ?? '') === 'qris'));

        if ($vaCount + $qrisCount === 0) {
            return [
                'ok' => false,
                'message' => 'Saluran Checkout (VA & QRIS) belum ada yang aktif pada akun iPaymu ini, sehingga tidak tampil di halaman Checkout.',
                'summary' => ['va_count' => 0, 'qris_count' => 0],
            ];
        }

        return [
            'ok' => true,
            'message' => "Saluran Checkout aktif siap tampil: {$vaCount} Virtual Account, {$qrisCount} QRIS.",
            'summary' => ['va_count' => $vaCount, 'qris_count' => $qrisCount],
        ];
    }

    /**
     * Show the WhatsApp settings form.
     */
    public function whatsapp()
    {
        $settings = [
            'token' => Setting::get('fonnte_token', env('FONNTE_TOKEN')),
            'send_number' => Setting::get('fonnte_send_number', env('FONNTE_SEND_NUMBER', '')),
            'provider' => Setting::get('whatsapp_provider', env('WHATSAPP_PROVIDER', 'fonnte')),
        ];

        return view('admin.settings.whatsapp', compact('settings'));
    }

    /**
     * Update the WhatsApp settings.
     */
    public function updateWhatsapp(Request $request)
    {
        $request->validate([
            'fonnte_token' => 'required|string',
            'fonnte_send_number' => 'nullable|string',
            'whatsapp_provider' => 'nullable|in:fonnte,orbitwa,mock,auto',
        ]);

        Setting::set('fonnte_token', $request->fonnte_token, 'whatsapp');
        Setting::set('fonnte_send_number', $request->fonnte_send_number ?? '', 'whatsapp');
        Setting::set('whatsapp_provider', $request->whatsapp_provider ?? 'fonnte', 'whatsapp');

        return redirect()->back()->with('success', 'Pengaturan WhatsApp berhasil diperbarui.')->with('provider', 'whatsapp');
    }

    /**
     * Test the WhatsApp connection.
     */
    public function testWhatsapp(Request $request, WhatsAppManager $whatsapp)
    {
        $request->validate([
            'phone' => 'required|string',
            'token' => 'nullable|string',
            'fonnte_send_number' => 'nullable|string',
        ]);

        try {
            $testToken = $request->input('token');
            $sendNumber = $request->input('fonnte_send_number');

            if (! empty($testToken)) {
                $service = new FonnteWhatsAppService(trim($testToken), $sendNumber);
                $response = $service->sendMessage($request->phone, 'Test koneksi WhatsApp dari City Courier Admin Panel. Jika Anda menerima ini, konfigurasi Fonnte sudah benar.');
            } else {
                $response = $whatsapp->sendMessage($request->phone, 'Test koneksi WhatsApp dari City Courier Admin Panel. Jika Anda menerima ini, konfigurasi Fonnte sudah benar.');
            }

            $isSuccess = $response['success'] ?? false;
            $msg = $isSuccess
                ? ('Pesan test berhasil dikirim ke '.$request->phone)
                : ('Gagal mengirim pesan: '.($response['message'] ?? 'Kesalahan tidak diketahui'));

            if ($request->expectsJson() || $request->ajax() || $request->wantsJson()) {
                return response()->json([
                    'success' => $isSuccess,
                    'message' => $msg,
                ], $isSuccess ? 200 : 400);
            }

            if ($isSuccess) {
                return redirect()->back()->with('success', $msg)->with('provider', 'whatsapp');
            }

            return redirect()->back()->with('error', $msg)->with('provider', 'whatsapp');
        } catch (\Exception $e) {
            if ($request->expectsJson() || $request->ajax() || $request->wantsJson()) {
                return response()->json([
                    'success' => false,
                    'message' => 'Exception: '.$e->getMessage(),
                ], 500);
            }

            return redirect()->back()->with('error', 'Exception: '.$e->getMessage())->with('provider', 'whatsapp');
        }
    }

    /**
     * Show the RajaOngkir settings form.
     */
    public function rajaongkir()
    {
        $rajaongkir = [
            'api_key' => Setting::get('rajaongkir_api_key', env('RAJAONGKIR_API_KEY')),
            'account_type' => Setting::get('rajaongkir_account_type', env('RAJAONGKIR_ACCOUNT_TYPE', 'starter')),
            'provider' => Setting::get('rajaongkir_provider', env('RAJAONGKIR_PROVIDER', 'komerce')),
        ];
        $rajaongkir_sandbox = Setting::get('rajaongkir_sandbox');
        $settings = $rajaongkir;

        return view('admin.settings.rajaongkir', compact('rajaongkir', 'rajaongkir_sandbox', 'settings'));
    }

    /**
     * Update the RajaOngkir settings.
     */
    public function updateRajaongkir(Request $request)
    {
        $request->validate([
            'rajaongkir_api_key' => 'required|string',
            'rajaongkir_account_type' => 'nullable|in:starter,basic,pro',
            'rajaongkir_provider' => 'required|in:rajaongkir,komerce',
        ]);

        Setting::set('rajaongkir_api_key', trim((string) $request->rajaongkir_api_key), 'rajaongkir');
        Setting::set('rajaongkir_account_type', (string) ($request->rajaongkir_account_type ?: 'starter'), 'rajaongkir');
        Setting::set('rajaongkir_provider', (string) $request->rajaongkir_provider, 'rajaongkir');
        Setting::set('rajaongkir_sandbox', $request->has('rajaongkir_sandbox') ? 1 : 0, 'rajaongkir');

        \Illuminate\Support\Facades\Cache::forget('ro_provinces_list');

        return redirect()->back()->with('success', 'Pengaturan RajaOngkir berhasil diperbarui.');
    }

    /**
     * Test the RajaOngkir connection.
     * Menerima override dari form request agar Admin dapat menguji sebelum menyimpan.
     */
    public function testRajaongkir(Request $request)
    {
        try {
            $override = [];
            if ($request->filled('rajaongkir_api_key')) {
                $override['api_key'] = trim((string) $request->input('rajaongkir_api_key'));
            }
            if ($request->filled('rajaongkir_account_type')) {
                $override['account_type'] = (string) $request->input('rajaongkir_account_type');
            }
            if ($request->filled('rajaongkir_provider')) {
                $provider = (string) $request->input('rajaongkir_provider');
                if (in_array($provider, ['komerce', 'rajaongkir'], true)) {
                    $override['provider'] = $provider;
                }
            }
            if ($request->has('rajaongkir_sandbox')) {
                $override['sandbox'] = $request->boolean('rajaongkir_sandbox');
            }

            $service = new RajaOngkirService($override);

            if (! $service->hasApiKey()) {
                return response()->json([
                    'success' => false,
                    'message' => 'API Key RajaOngkir wajib diisi sebelum melakukan tes koneksi.',
                ], 422);
            }

            $response = $service->getProvinces();

            // Standard RajaOngkir (legacy v1)
            if (isset($response['rajaongkir']['status']['code']) && $response['rajaongkir']['status']['code'] == 200) {
                $results = is_array($response['rajaongkir']['results'] ?? null)
                    ? $response['rajaongkir']['results']
                    : [];
                $count = count($results);

                return response()->json([
                    'success' => true,
                    'message' => "Koneksi Berhasil! Terdeteksi {$count} provinsi.",
                    'data' => array_slice($results, 0, 5),
                ]);
            }

            // Komerce (RajaOngkir V2)
            $isKomerceSuccess = (isset($response['status']) && $response['status'] === true)
                || (isset($response['meta']['status']) && $response['meta']['status'] === 'success')
                || (isset($response['meta']['code']) && (int) $response['meta']['code'] === 200);

            if ($isKomerceSuccess) {
                $items = is_array($response['data'] ?? null) ? $response['data'] : [];
                $count = count($items);

                return response()->json([
                    'success' => true,
                    'message' => "Koneksi Berhasil (RajaOngkir Komerce V2)! Terdeteksi {$count} provinsi.",
                    'data' => array_slice($items, 0, 5),
                ]);
            }

            // Handle Failures
            $errorMessage = 'Kesalahan tidak diketahui';

            if (isset($response['meta']['message'])) {
                $errorMessage = $response['meta']['message'];
            } elseif (isset($response['message'])) {
                $errorMessage = $response['message'];
            } elseif (isset($response['rajaongkir']['status']['description'])) {
                $errorMessage = $response['rajaongkir']['status']['description'];
            } elseif (is_string($response)) {
                $errorMessage = $response;
            } else {
                $errorMessage = json_encode($response) ?: 'Response Kosong atau Tidak Valid';
            }

            if (! $response || (isset($response['status']) && $response['status'] === false) || (isset($response['meta']['status']) && $response['meta']['status'] === 'failed')) {
                $errorMessage = $response['meta']['message'] ?? ($response['message'] ?? ($response['error'] ?? 'Response Kosong atau Tidak Valid'));
            }

            $hint = null;
            if (
                $service->getProvider() !== 'komerce'
                && (
                    str_contains($errorMessage, 'timed out')
                    || str_contains($errorMessage, 'cURL error 28')
                    || str_contains($errorMessage, 'api.rajaongkir.com')
                )
            ) {
                $hint = 'Endpoint lama api.rajaongkir.com sudah tidak aktif (deprecated). Ubah Driver Provider ke "RajaOngkir Komerce (V2)" dan gunakan API Key dari dashboard Komerce (rajaongkir.komerce.id).';
            }

            return response()->json([
                'success' => false,
                'message' => 'Koneksi Gagal: '.$errorMessage.($hint ? ' — '.$hint : ''),
                'hint' => $hint,
                'provider' => $service->getProvider(),
                'endpoint' => $service->getBaseUrl(),
                'raw' => $response,
            ], 400);

        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Koneksi Gagal (Exception): '.$e->getMessage(),
            ], 500);
        }
    }

    // ─────────────────────────────────────────────────────────────
    // Komerce Payment API Settings
    // ─────────────────────────────────────────────────────────────

    /**
     * Tampilkan form pengaturan Komerce Payment API.
     */
    public function payment()
    {
        $settings = [
            'api_key' => Setting::get('komerce_payment_api_key', env('KOMERCE_PAYMENT_API_KEY', '')),
            'env' => Setting::get('komerce_payment_env', env('KOMERCE_PAYMENT_ENV', 'sandbox')),
            'callback_key' => Setting::get('komerce_payment_callback_key', env('KOMERCE_PAYMENT_CALLBACK_KEY', '')),
        ];

        return view('admin.settings.payment', compact('settings'));
    }

    /**
     * Simpan pengaturan Komerce Payment API.
     */
    public function updatePayment(Request $request)
    {
        $request->validate([
            'komerce_payment_api_key' => 'required|string|min:10',
            'komerce_payment_env' => 'required|in:sandbox,production',
            'komerce_payment_callback_key' => 'nullable|string',
        ]);

        Setting::set('komerce_payment_api_key', $request->komerce_payment_api_key, 'payment');
        Setting::set('komerce_payment_env', $request->komerce_payment_env, 'payment');
        Setting::set('komerce_payment_callback_key', $request->komerce_payment_callback_key ?? '', 'payment');

        return redirect()->back()->with('success', 'Pengaturan Komerce Payment berhasil diperbarui.');
    }

    /**
     * Test koneksi ke Komerce Payment API.
     */
    public function testPayment(KomercePaymentService $paymentService)
    {
        try {
            $result = $paymentService->getPaymentMethods();

            $code = $result['meta']['code'] ?? 0;
            $message = $result['meta']['message'] ?? 'Tidak ada respons';

            if ($code === 200) {
                $count = count($result['data'] ?? []);

                return response()->json([
                    'success' => true,
                    'message' => "Koneksi Berhasil! Terdeteksi {$count} metode pembayaran.",
                    'data' => $result['data'] ?? [],
                ]);
            }

            return response()->json([
                'success' => false,
                'message' => "Koneksi Gagal: {$message}",
                'raw' => $result,
            ], 400);

        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Koneksi Gagal (Exception): '.$e->getMessage(),
            ], 500);
        }
    }

    // ─────────────────────────────────────────────────────────────
    // Map Settings (Mapbox/Maplibre Proxy Settings)
    // ─────────────────────────────────────────────────────────────

    /**
     * Show map settings form.
     */
    public function map()
    {
        $provider = Setting::get('map_provider', env('MAP_PROVIDER', 'osrm'));
        $settings = [
            'provider' => $provider,
            'base_url' => Setting::get('map_base_url', env('MAP_BASE_URL', MapService::defaultBaseUrl($provider))),
            'api_key' => Setting::get('map_api_key', env('MAP_API_KEY', '')),
        ];

        return view('admin.settings.map', compact('settings'));
    }

    /**
     * Update map settings.
     */
    public function updateMap(Request $request)
    {
        $request->validate([
            'map_provider' => 'required|in:osrm,maplibre,mapbox,google',
            'map_base_url' => 'required|url',
            // OSRM publik tidak memerlukan API key.
            'map_api_key' => $request->input('map_provider') === 'osrm' ? 'nullable|string' : 'required|string|min:5',
        ]);

        Setting::set('map_provider', $request->map_provider, 'map');
        Setting::set('map_base_url', $request->map_base_url, 'map');
        Setting::set('map_api_key', $request->map_api_key ?? '', 'map');

        return redirect()->back()->with('success', 'Pengaturan Map Server berhasil diperbarui.');
    }

    /**
     * Test map connection with a simple search.
     */
    public function testMap(MapService $mapService)
    {
        try {
            // Test call to searchPOI with Surabaya coordinates
            $result = $mapService->searchPOI('Surabaya');

            if ($result['success']) {
                $features = $result['data']['features'] ?? [];
                $count = count($features);

                return response()->json([
                    'success' => true,
                    'message' => "Koneksi Berhasil! Ditemukan {$count} lokasi untuk pencarian 'Surabaya'.",
                    'data' => array_slice($features, 0, 5),
                ]);
            }

            return response()->json([
                'success' => false,
                'message' => 'Koneksi Gagal: '.($result['message'] ?? 'Kesalahan tidak diketahui'),
                'raw' => $result,
            ], 400);

        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Koneksi Gagal (Exception): '.$e->getMessage(),
            ], 500);
        }
    }

    // DANA Provider Settings
    // ─────────────────────────────────────────────────────────────

    /**
     * Show DANA provider settings form.
     * Semua kredensial diambil dari tabel settings (DB) — tanpa fallback env.
     */
    public function dana()
    {
        $settings = [
            'mode' => Setting::get('dana_mode', 'mock'),
            'api_base_url' => Setting::get('dana_api_base_url', 'https://api.sandbox.dana.id'),
            'client_id' => Setting::get('dana_client_id', ''),
            'client_secret' => Setting::get('dana_client_secret', ''),
            'merchant_id' => Setting::get('dana_merchant_id', ''),
            'public_key' => Setting::get('dana_public_key', ''),
            'private_key' => Setting::get('dana_private_key', ''),
            'callback_url' => Setting::get('dana_callback_url', url('/api/courier/dana/callback')),
        ];

        return view('admin.settings.dana', compact('settings'));
    }

    /**
     * Update DANA provider settings.
     */
    public function updateDana(Request $request)
    {
        $request->validate([
            'dana_mode' => 'required|in:mock,sandbox,production',
            'dana_api_base_url' => 'required|url',
            'dana_client_id' => 'required|string|max:64',
            'dana_client_secret' => 'nullable|string',
            'dana_merchant_id' => 'required|string|max:64',
            'dana_public_key' => 'nullable|string',
            'dana_private_key' => 'nullable|string',
            'dana_callback_url' => 'required|url',
        ]);

        Setting::set('dana_mode', $request->dana_mode, 'dana');
        Setting::set('dana_api_base_url', $request->dana_api_base_url, 'dana');
        Setting::set('dana_client_id', $request->dana_client_id, 'dana');
        Setting::set('dana_merchant_id', $request->dana_merchant_id, 'dana');
        Setting::set('dana_callback_url', $request->dana_callback_url, 'dana');

        // Kredensial sensitif hanya ditimpa bila memang dikirim, supaya simpan
        // cepat dari halaman Providers tidak menghapus private key yang sudah ada.
        foreach (['dana_client_secret', 'dana_public_key', 'dana_private_key'] as $sensitiveKey) {
            if ($request->has($sensitiveKey)) {
                Setting::set($sensitiveKey, (string) $request->input($sensitiveKey, ''), 'dana');
            }
        }

        return redirect()->back()->with('success', 'Pengaturan Provider DANA berhasil diperbarui.');
    }

    /**
     * Test DANA provider connection (generate binding URL).
     */
    public function testDana()
    {
        try {
            // activeProvider() tidak menyimpan baris DB — hanya validasi kredensial
            // & membangun URL binding (khusus OfficialDanaProvider).
            $service = new DanaService;
            $provider = $service->activeProvider();
            $result = $provider->applyOTT(null);

            if ($result['success'] && ! empty($result['redirect_url'])) {
                return response()->json([
                    'success' => true,
                    'message' => 'Koneksi DANA Berhasil! URL binding berhasil dibuat.',
                    'data' => ['redirect_url' => $result['redirect_url']],
                ]);
            }

            return response()->json([
                'success' => false,
                'message' => 'Koneksi Gagal: '.($result['error'] ?? 'Tidak dapat membuat URL binding.'),
                'detail' => $result['exception'] ?? null,
                'data' => $result,
            ], 400);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Koneksi Gagal (Exception): '.$e->getMessage(),
            ], 500);
        }
    }

    // OVO SNAP Provider Settings
    // ─────────────────────────────────────────────────────────────

    /**
     * Show OVO SNAP provider settings form.
     */
    public function ovo()
    {
        $settings = [
            'mode' => Setting::get('ovo_mode', 'mock'),
            'api_base_url' => Setting::get('ovo_api_base_url', 'https://api.ovo.id'),
            'client_id' => Setting::get('ovo_client_id', ''),
            'client_secret' => Setting::get('ovo_client_secret', ''),
            'partner_id' => Setting::get('ovo_partner_id', ''),
            'merchant_id' => Setting::get('ovo_merchant_id', ''),
            'public_key' => Setting::get('ovo_public_key', ''),
            'private_key' => Setting::get('ovo_private_key', ''),
        ];

        return view('admin.settings.ovo', compact('settings'));
    }

    /**
     * Update OVO provider settings.
     */
    public function updateOvo(Request $request)
    {
        $request->validate([
            'ovo_mode' => 'required|in:mock,sandbox,production',
            'ovo_api_base_url' => 'required|url',
            'ovo_client_id' => 'nullable|string|max:100',
            'ovo_client_secret' => 'nullable|string',
            'ovo_partner_id' => 'nullable|string|max:100',
            'ovo_merchant_id' => 'nullable|string|max:100',
            'ovo_public_key' => 'nullable|string',
            'ovo_private_key' => 'nullable|string',
        ]);

        Setting::set('ovo_mode', $request->ovo_mode, 'ovo');
        Setting::set('ovo_api_base_url', $request->ovo_api_base_url, 'ovo');
        Setting::set('ovo_client_id', $request->ovo_client_id ?? '', 'ovo');
        Setting::set('ovo_client_secret', $request->ovo_client_secret ?? '', 'ovo');
        Setting::set('ovo_partner_id', $request->ovo_partner_id ?? '', 'ovo');
        Setting::set('ovo_merchant_id', $request->ovo_merchant_id ?? '', 'ovo');
        Setting::set('ovo_public_key', $request->ovo_public_key ?? '', 'ovo');
        Setting::set('ovo_private_key', $request->ovo_private_key ?? '', 'ovo');

        return redirect()->back()->with('success', 'Pengaturan Provider OVO SNAP berhasil diperbarui.');
    }

    /**
     * Test OVO provider connection (B2B Balance Inquiry).
     */
    public function testOvo()
    {
        try {
            $service = new OvoService;
            $provider = $service->activeProvider();
            $result = $provider->balanceInquiry();

            if ($result['success']) {
                return response()->json([
                    'success' => true,
                    'message' => 'Koneksi OVO SNAP Berhasil! Saldo deposit mitra terverifikasi: Rp '.number_format($result['balance'] ?? 0, 0, ',', '.'),
                    'data' => $result,
                ]);
            }

            return response()->json([
                'success' => false,
                'message' => 'Koneksi OVO Gagal: '.($result['error'] ?? 'Tidak dapat terhubung ke server OVO.'),
                'data' => $result,
            ], 400);
        } catch (\Throwable $e) {
            return response()->json([
                'success' => false,
                'message' => 'Koneksi Gagal (Exception): '.$e->getMessage(),
            ], 400);
        }
    }

    // ─────────────────────────────────────────────────────────────
    // Xendit Payment & Payout Gateway Settings (Database UI)
    // ─────────────────────────────────────────────────────────────

    public function toggleProvider(Request $request, string $provider, GatewayCredentialsResolver $resolver)
    {
        $allowed = [
            'whatsapp' => ['label' => 'WhatsApp Gateway', 'group' => 'whatsapp', 'default' => true],
            'whatsapp_cloud' => ['label' => 'WhatsApp Business Cloud API (Meta)', 'group' => 'whatsapp_cloud', 'default' => (bool) config('whatsapp.enabled', false)],
            'map' => ['label' => 'Peta & Geocoding', 'group' => 'map', 'default' => true],
            'rajaongkir' => ['label' => 'Tarif Ekspedisi (RajaOngkir)', 'group' => 'rajaongkir', 'default' => true],
            'xendit' => ['label' => 'Xendit Gateway', 'group' => 'xendit', 'default' => true],
            'tomtom' => ['label' => 'TomTom Traffic API', 'group' => 'tomtom', 'default' => true],
        ];

        $provider = strtolower($provider);
        if (! isset($allowed[$provider])) {
            abort(404);
        }

        $meta = $allowed[$provider];
        $current = $resolver->isEnabled($provider, $meta['default']);
        $next = $request->has('enabled')
            ? $request->boolean('enabled')
            : ! $current;

        Setting::set("{$provider}_enabled", $next ? '1' : '0', $meta['group']);

        if ($provider === 'xendit') {
            $mode = (string) (Setting::get('payment_wallet_mode') ?: config('payment_wallet.mode', 'sandbox'));
            $resolver->syncProviderConfigRecord(
                'xendit',
                $meta['label'],
                $mode,
                $next,
                true,
                true,
                ['enabled' => $next]
            );

            if (Schema::hasTable('wallet_audit_logs')) {
                app(WalletLedgerManager::class)->writeAuditLog(
                    Auth::id(),
                    'admin',
                    null,
                    'provider_toggled',
                    null,
                    null,
                    ['provider' => $provider, 'enabled' => $current],
                    ['provider' => $provider, 'enabled' => $next],
                    $meta['label'].($next ? ' diaktifkan' : ' dimatikan').' melalui halaman Provider',
                    $request->ip(),
                    $request->userAgent()
                );
            }
        }

        $statusWord = $next ? 'diaktifkan (ON)' : 'dimatikan (OFF)';
        if ($request->expectsJson()) {
            return response()->json([
                'success' => true,
                'provider' => $provider,
                'enabled' => $next,
                'message' => "{$meta['label']} berhasil {$statusWord}.",
            ]);
        }

        return redirect()->back()->with('success', "{$meta['label']} berhasil {$statusWord}.");
    }

    public function updateXendit(Request $request, GatewayCredentialsResolver $resolver)
    {
        $validated = $request->validate([
            'xendit_environment' => ['nullable', 'in:sandbox,production'],
            'xendit_base_url' => ['required', 'url', 'max:255'],
            'xendit_public_key' => ['nullable', 'string', 'max:255'],
            'xendit_secret_key' => ['nullable', 'string', 'min:10', 'max:255'],
            'xendit_callback_token' => ['nullable', 'string', 'min:8', 'max:255'],
            'clear_xendit_secrets' => ['nullable', 'boolean'],
            'activate_xendit' => ['nullable', 'boolean'],
        ]);

        $incomingSecret = trim((string) ($validated['xendit_secret_key'] ?? ''));
        $chosenEnv = $validated['xendit_environment'] ?? null;
        if ($chosenEnv !== null && $incomingSecret !== '') {
            if ($chosenEnv === 'production' && str_starts_with($incomingSecret, 'xnd_development_')) {
                return redirect()->back()->withInput()->with('error', 'Environment Production tidak boleh memakai Sandbox Secret Key (xnd_development_).');
            }
            if ($chosenEnv === 'sandbox' && str_starts_with($incomingSecret, 'xnd_production_')) {
                return redirect()->back()->withInput()->with('error', 'Environment Sandbox tidak boleh memakai Production Secret Key (xnd_production_).');
            }
        }

        if ($chosenEnv === null && $incomingSecret !== '') {
            if (str_starts_with($incomingSecret, 'xnd_production_')) {
                $chosenEnv = 'production';
            } elseif (str_starts_with($incomingSecret, 'xnd_development_')) {
                $chosenEnv = 'sandbox';
            }
        }

        Setting::set('xendit_base_url', rtrim($validated['xendit_base_url'], '/'), 'xendit');
        Setting::set('xendit_public_key', trim((string) ($validated['xendit_public_key'] ?? '')), 'xendit');

        if ($chosenEnv !== null) {
            Setting::set('xendit_environment', $chosenEnv, 'xendit');
            $currentMode = (string) (Setting::get('payment_wallet_mode') ?: config('payment_wallet.mode', 'sandbox'));
            if ($currentMode !== 'demo') {
                Setting::set('payment_wallet_mode', $chosenEnv, 'finance');
            }
        }

        if ($request->boolean('clear_xendit_secrets')) {
            Setting::set('xendit_secret_key', '', 'xendit');
            Setting::set('xendit_callback_token', '', 'xendit');
        } else {
            if ($request->filled('xendit_secret_key')) {
                $resolver->saveEncryptedSecret('xendit_secret_key', $request->string('xendit_secret_key')->toString(), 'xendit');
            }
            if ($request->filled('xendit_callback_token')) {
                $resolver->saveEncryptedSecret('xendit_callback_token', $request->string('xendit_callback_token')->toString(), 'xendit');
            }
        }

        if ($request->boolean('activate_xendit')) {
            Setting::set('payment_active_provider', 'xendit', 'finance');
            Setting::set('payout_active_provider', 'xendit', 'finance');
        }

        $xendit = $resolver->xendit();
        $mode = $xendit['environment'];
        $resolver->syncProviderConfigRecord(
            'xendit',
            'Xendit Payment & Payouts',
            $mode,
            Setting::get('payment_active_provider', 'xendit') === 'xendit',
            true,
            true,
            [
                'environment' => $xendit['environment'],
                'base_url' => $xendit['base_url'],
                'has_public_key' => $xendit['public_key'] !== '',
                'has_secret_key' => $xendit['configured'],
                'has_callback_token' => $xendit['has_callback_token'],
                'source' => $xendit['source'],
            ]
        );

        return redirect()->back()->with('success', 'Konfigurasi & kredensial Xendit berhasil disimpan terenkripsi ke database.');
    }

    public function testXendit(Request $request, GatewayCredentialsResolver $resolver)
    {
        try {
            $saved = $resolver->xendit();
            $baseUrl = rtrim((string) ($request->input('xendit_base_url') ?: $saved['base_url']), '/');
            $secretKey = trim((string) ($request->input('xendit_secret_key') ?: $saved['secret_key']));

            if ($secretKey === '') {
                return response()->json([
                    'success' => false,
                    'message' => 'Xendit Secret Key belum diisi.',
                ], 422);
            }

            $response = Http::timeout(15)
                ->withBasicAuth($secretKey, '')
                ->get("{$baseUrl}/balance");

            if ($response->successful()) {
                $balance = $response->json('balance');
                $resolver->syncProviderConfigRecord('xendit', 'Xendit Payment & Payouts', $saved['is_sandbox'] ? 'sandbox' : 'production', true, true, true, ['base_url' => $baseUrl], 'healthy');

                return response()->json([
                    'success' => true,
                    'message' => 'Koneksi Xendit Berhasil!'.($balance !== null ? ' Saldo akun: Rp '.number_format((int) $balance, 0, ',', '.') : ''),
                ]);
            }

            $resolver->syncProviderConfigRecord('xendit', 'Xendit Payment & Payouts', $saved['is_sandbox'] ? 'sandbox' : 'production', true, true, true, ['base_url' => $baseUrl], 'error');

            return response()->json([
                'success' => false,
                'message' => 'Xendit merespons HTTP '.$response->status().': '.($response->json('message') ?? 'Periksa kembali Secret Key.'),
            ], 400);
        } catch (\Throwable $e) {
            return response()->json([
                'success' => false,
                'message' => 'Gagal menghubungi Xendit: '.$e->getMessage(),
            ], 500);
        }
    }

    // ─────────────────────────────────────────────────────────────
    // TomTom Traffic API Settings (Database UI)
    // ─────────────────────────────────────────────────────────────

    public function updateTomtom(Request $request, GatewayCredentialsResolver $resolver)
    {
        $validated = $request->validate([
            'tomtom_base_url' => ['required', 'url', 'max:255'],
            'tomtom_api_key' => ['nullable', 'string', 'min:8', 'max:255'],
            'tomtom_timeout_seconds' => ['nullable', 'integer', 'min:3', 'max:20'],
            'tomtom_cache_ttl_seconds' => ['nullable', 'integer', 'min:15', 'max:300'],
            'clear_tomtom_secret' => ['nullable', 'boolean'],
        ]);

        Setting::set('tomtom_base_url', rtrim($validated['tomtom_base_url'], '/'), 'tomtom');
        Setting::set(
            'tomtom_timeout_seconds',
            (string) ($validated['tomtom_timeout_seconds'] ?? config('services.tomtom.timeout_seconds', 10)),
            'tomtom'
        );
        Setting::set(
            'tomtom_cache_ttl_seconds',
            (string) ($validated['tomtom_cache_ttl_seconds'] ?? config('services.tomtom.flow_cache_ttl_seconds', 60)),
            'tomtom'
        );

        if ($request->boolean('clear_tomtom_secret')) {
            Setting::set('tomtom_api_key', '', 'tomtom');
        } elseif ($request->filled('tomtom_api_key')) {
            $resolver->saveEncryptedSecret(
                'tomtom_api_key',
                $request->string('tomtom_api_key')->toString(),
                'tomtom'
            );
        }

        return redirect()->back()->with('success', 'Konfigurasi TomTom Traffic API berhasil disimpan terenkripsi ke database.');
    }

    public function testTomtom(Request $request, TomTomTrafficService $trafficService)
    {
        $result = $trafficService->testConnection(
            $request->input('tomtom_api_key') !== null ? (string) $request->input('tomtom_api_key') : null,
            $request->input('tomtom_base_url') !== null ? (string) $request->input('tomtom_base_url') : null,
            $request->filled('tomtom_timeout_seconds') ? (int) $request->input('tomtom_timeout_seconds') : null
        );

        return response()->json([
            'success' => (bool) ($result['success'] ?? false),
            'message' => (string) ($result['message'] ?? 'Gagal menguji koneksi TomTom Traffic API.'),
        ], (int) ($result['status_code'] ?? 200));
    }

    // ─────────────────────────────────────────────────────────────
    // Meta WhatsApp Business Cloud API Settings (Database UI)
    // ─────────────────────────────────────────────────────────────

    public function updateWhatsappCloud(Request $request, GatewayCredentialsResolver $resolver)
    {
        $validated = $request->validate([
            'whatsapp_cloud_base_url' => ['required', 'url', 'max:255'],
            'whatsapp_cloud_api_version' => ['required', 'string', 'regex:/^v\d+(\.\d+)?$/', 'max:20'],
            'whatsapp_cloud_phone_number_id' => ['nullable', 'string', 'max:64'],
            'whatsapp_cloud_waba_id' => ['nullable', 'string', 'max:64'],
            'whatsapp_cloud_access_token' => ['nullable', 'string', 'max:1024'],
            'whatsapp_cloud_app_secret' => ['nullable', 'string', 'max:255'],
            'whatsapp_cloud_verify_token' => ['nullable', 'string', 'max:255'],
            'whatsapp_cloud_utility_template_name' => ['nullable', 'string', 'max:128'],
            'whatsapp_cloud_utility_template_lang' => ['nullable', 'string', 'max:16'],
            'whatsapp_cloud_window_hours' => ['nullable', 'integer', 'min:1', 'max:72'],
            'whatsapp_cloud_timeout_seconds' => ['nullable', 'integer', 'min:3', 'max:60'],
            'whatsapp_cloud_enabled' => ['nullable', 'boolean'],
            'clear_whatsapp_cloud_secrets' => ['nullable', 'boolean'],
        ]);

        Setting::set('whatsapp_cloud_base_url', rtrim($validated['whatsapp_cloud_base_url'], '/'), 'whatsapp_cloud');
        Setting::set('whatsapp_cloud_api_version', trim($validated['whatsapp_cloud_api_version']), 'whatsapp_cloud');
        Setting::set('whatsapp_cloud_phone_number_id', trim((string) ($validated['whatsapp_cloud_phone_number_id'] ?? '')), 'whatsapp_cloud');
        Setting::set('whatsapp_cloud_waba_id', trim((string) ($validated['whatsapp_cloud_waba_id'] ?? '')), 'whatsapp_cloud');
        Setting::set(
            'whatsapp_cloud_utility_template_name',
            trim((string) ($validated['whatsapp_cloud_utility_template_name'] ?? config('whatsapp.utility_template_name', 'city_courier_chat_notification'))),
            'whatsapp_cloud'
        );
        Setting::set(
            'whatsapp_cloud_utility_template_lang',
            trim((string) ($validated['whatsapp_cloud_utility_template_lang'] ?? config('whatsapp.utility_template_language', 'id'))),
            'whatsapp_cloud'
        );
        Setting::set(
            'whatsapp_cloud_window_hours',
            (string) ($validated['whatsapp_cloud_window_hours'] ?? config('whatsapp.customer_service_window_hours', 24)),
            'whatsapp_cloud'
        );
        Setting::set(
            'whatsapp_cloud_timeout_seconds',
            (string) ($validated['whatsapp_cloud_timeout_seconds'] ?? config('whatsapp.timeout_seconds', 15)),
            'whatsapp_cloud'
        );

        if ($request->has('whatsapp_cloud_enabled')) {
            Setting::set(
                'whatsapp_cloud_enabled',
                $request->boolean('whatsapp_cloud_enabled') ? '1' : '0',
                'whatsapp_cloud'
            );
        }

        if ($request->boolean('clear_whatsapp_cloud_secrets')) {
            Setting::set('whatsapp_cloud_access_token', '', 'whatsapp_cloud');
            Setting::set('whatsapp_cloud_app_secret', '', 'whatsapp_cloud');
            Setting::set('whatsapp_cloud_verify_token', '', 'whatsapp_cloud');
        } else {
            foreach (['whatsapp_cloud_access_token', 'whatsapp_cloud_app_secret', 'whatsapp_cloud_verify_token'] as $secretKey) {
                if ($request->filled($secretKey)) {
                    $resolver->saveEncryptedSecret(
                        $secretKey,
                        $request->string($secretKey)->toString(),
                        'whatsapp_cloud'
                    );
                }
            }
        }

        return redirect()->back()->with('success', 'Konfigurasi WhatsApp Business Cloud API (Meta) berhasil disimpan terenkripsi ke database.');
    }

    public function testWhatsappCloud(Request $request, WhatsAppCloudClient $cloudClient)
    {
        $overrides = array_filter([
            'base_url' => $request->filled('whatsapp_cloud_base_url') ? (string) $request->input('whatsapp_cloud_base_url') : null,
            'api_version' => $request->filled('whatsapp_cloud_api_version') ? (string) $request->input('whatsapp_cloud_api_version') : null,
            'phone_number_id' => $request->filled('whatsapp_cloud_phone_number_id') ? (string) $request->input('whatsapp_cloud_phone_number_id') : null,
            'access_token' => $request->filled('whatsapp_cloud_access_token') ? (string) $request->input('whatsapp_cloud_access_token') : null,
            'utility_template_name' => $request->filled('whatsapp_cloud_utility_template_name') ? (string) $request->input('whatsapp_cloud_utility_template_name') : null,
            'utility_template_language' => $request->filled('whatsapp_cloud_utility_template_lang') ? (string) $request->input('whatsapp_cloud_utility_template_lang') : null,
            'timeout_seconds' => $request->filled('whatsapp_cloud_timeout_seconds') ? (int) $request->input('whatsapp_cloud_timeout_seconds') : null,
        ], fn ($value) => $value !== null);

        if ($request->input('test_action') === 'send_test' || $request->filled('whatsapp_cloud_test_phone')) {
            $testPhone = trim((string) $request->input('whatsapp_cloud_test_phone', ''));
            $mode = (string) $request->input('whatsapp_cloud_test_mode', 'hello_world');
            $result = $cloudClient->sendTestMessage($testPhone, $mode, $overrides);
        } else {
            $result = $cloudClient->testConnection($overrides);
        }

        return response()->json([
            'success' => (bool) ($result['success'] ?? false),
            'message' => (string) ($result['message'] ?? 'Gagal menguji koneksi Meta WhatsApp Cloud API.'),
            'data' => $result['data'] ?? null,
        ], (int) ($result['status_code'] ?? 200));
    }
}
