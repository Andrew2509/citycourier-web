<?php

namespace Tests\Feature;

use App\Models\Courier;
use App\Models\Setting;
use App\Models\User;
use App\Modules\Earnings\Models\CourierEarning;
use App\Modules\Ledger\Services\LedgerReconciliationService;
use App\Modules\Payment\Jobs\ReconciliationJob;
use App\Modules\Payment\Models\PaymentWebhook;
use App\Modules\Payment\Services\GatewayCredentialsResolver;
use App\Modules\Payout\Models\PayoutTransaction;
use App\Modules\Payout\Services\PayoutService;
use App\Modules\Wallet\Services\WalletLedgerManager;
use Illuminate\Http\Client\Request as HttpClientRequest;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Role;
use Tests\TestCase;
use Tests\Traits\CreatesPaymentWalletSchema;

class CourierRealtimeXenditWithdrawalTest extends TestCase
{
    use CreatesPaymentWalletSchema;

    protected function setUp(): void
    {
        parent::setUp();
        $this->runPaymentWalletMigrations();
        $this->setUpSpatiePermissionsForAdminTests();
        Config::set('payment_wallet.mode', 'sandbox');
        Config::set('payment_wallet.xendit.environment', 'sandbox');
        Config::set('payment_wallet.xendit.secret_key', 'xnd_development_realtime_payout_key');
        Config::set('payment_wallet.xendit.callback_token', 'cb-secret-realtime-123');
        Setting::set('payment_wallet_mode', 'sandbox', 'finance');
        Setting::set('payout_active_provider', 'xendit', 'finance');
    }

    private function createFundedCourier(string $email = 'kurir.rt@city.test', int $availableAmount = 150000): array
    {
        $user = User::create([
            'name' => 'Kurir RealTime',
            'email' => $email,
            'role' => 'courier',
        ]);
        $courier = Courier::create([
            'user_id' => $user->id,
            'phone' => '081299990001',
            'vehicle_type' => 'motor',
            'is_verified' => true,
            'is_active' => true,
        ]);

        $walletManager = app(WalletLedgerManager::class);
        $wallet = $walletManager->getOrCreateCourierWallet($courier);
        if ($availableAmount > 0) {
            $gross = (int) round($availableAmount / 0.9);
            $fee = $gross - $availableAmount;
            $ref = 'EARN-RT-'.uniqid();
            $walletManager->creditPendingEarning($wallet, $gross, $fee, $availableAmount, $ref, 'idem-'.$ref, 'Earning test');
            $walletManager->releasePendingToAvailable($wallet, $availableAmount, $ref.'-REL', 'idem-rel-'.$ref, 'Release test');
        }

        Sanctum::actingAs($user);
        $destId = $this->postJson('/api/v1/courier/wallet/destinations', [
            'destination_type' => 'ewallet',
            'channel_code' => 'ID_DANA',
            'account_number' => '081234567890',
            'account_holder_name' => 'Kurir RealTime',
            'is_default' => true,
        ])->assertStatus(201)->json('data.id');

        return [$user, $courier, $wallet->fresh(), $destId];
    }

    public function test_scenario_1_immediate_xendit_succeeded_completes_payout_automatically(): void
    {
        [$user, $courier, $wallet, $destId] = $this->createFundedCourier('s1@city.test', 100000);

        Http::fake([
            'https://api.xendit.co/v2/payouts' => Http::response([
                'id' => 'disb-imm-001',
                'reference_id' => 'WD-CUR',
                'status' => 'SUCCEEDED',
            ], 200),
        ]);

        $res = $this->withHeaders(['Idempotency-Key' => 'idem-s1-001'])
            ->postJson('/api/v1/courier/wallet/withdrawals', [
                'amount' => 60000,
                'destination_id' => $destId,
            ]);

        $res->assertStatus(201)
            ->assertJsonPath('data.status', 'completed')
            ->assertJsonPath('data.status_code', 'COMPLETED')
            ->assertJsonPath('data.status_label', 'Berhasil')
            ->assertJsonPath('data.provider_reference', 'disb-imm-001')
            ->assertJsonPath('data.is_simulated', false);

        $this->assertStringNotContainsString('xnd_development_', $res->getContent());

        $wallet->refresh();
        $this->assertSame(40000, (int) $wallet->balanceRecord->available_balance);
        $this->assertSame(0, (int) $wallet->balanceRecord->reserved_balance);
        $this->assertTrue(app(LedgerReconciliationService::class)->runReconciliation()['is_clean']);
    }

    public function test_scenario_2_and_3_accepted_stays_processing_then_webhook_succeeded_completes_and_notifies(): void
    {
        [$user, $courier, $wallet, $destId] = $this->createFundedCourier('s2@city.test', 120000);

        Http::fake([
            'https://api.xendit.co/v2/payouts' => Http::response([
                'id' => 'disb-async-002',
                'status' => 'ACCEPTED',
                'estimated_arrival_time' => '2026-12-06T12:00:00Z',
            ], 202),
        ]);

        $wd = $this->withHeaders(['Idempotency-Key' => 'idem-s2-001'])
            ->postJson('/api/v1/courier/wallet/withdrawals', [
                'amount' => 50000,
                'destination_id' => $destId,
            ]);

        // Wajib tetap processing meskipun HTTP 202 diterima!
        $wd->assertStatus(201)
            ->assertJsonPath('data.status', 'processing')
            ->assertJsonPath('data.status_code', 'PROCESSING')
            ->assertJsonPath('data.provider_reference', 'disb-async-002');

        $payout = PayoutTransaction::firstOrFail();
        $wallet->refresh();
        $this->assertSame(70000, (int) $wallet->balanceRecord->available_balance);
        $this->assertSame(50000, (int) $wallet->balanceRecord->reserved_balance);

        // Webhook Xendit SUCCEEDED datang
        $this->withHeaders(['x-callback-token' => 'cb-secret-realtime-123'])
            ->postJson('/api/v1/webhooks/xendit/payout', [
                'event' => 'payout.succeeded',
                'data' => [
                    'id' => 'disb-async-002',
                    'reference_id' => $payout->reference,
                    'status' => 'SUCCEEDED',
                ],
            ])
            ->assertOk()
            ->assertJsonPath('data.status', 'processed');

        $payout->refresh();
        $this->assertSame('completed', $payout->status);
        $this->assertNotNull($payout->completed_at);

        $wallet->refresh();
        $this->assertSame(70000, (int) $wallet->balanceRecord->available_balance);
        $this->assertSame(0, (int) $wallet->balanceRecord->reserved_balance);

        // Notifikasi kurir mencerminkan payout berhasil dikirim
        $this->getJson('/api/v1/courier/wallet/notifications')
            ->assertOk()
            ->assertJsonPath('data.items.0.status', 'completed')
            ->assertJsonPath('data.items.0.title', 'Payout Berhasil Dikirim');

        $this->assertTrue(app(LedgerReconciliationService::class)->runReconciliation()['is_clean']);
    }

    public function test_scenario_4_webhook_failed_and_reversed_refund_reserved_balance_once(): void
    {
        [$user, $courier, $wallet, $destId] = $this->createFundedCourier('s4@city.test', 100000);

        Http::fake([
            'https://api.xendit.co/v2/payouts' => Http::sequence()
                ->push(['id' => 'disb-fail-004', 'status' => 'PROCESSING'], 200)
                ->push(['id' => 'disb-rev-004', 'status' => 'PROCESSING'], 200),
        ]);

        $wdFail = $this->withHeaders(['Idempotency-Key' => 'idem-s4-fail'])
            ->postJson('/api/v1/courier/wallet/withdrawals', [
                'amount' => 40000,
                'destination_id' => $destId,
            ])->assertStatus(201);
        $pFail = PayoutTransaction::findOrFail($wdFail->json('data.id'));

        $this->withHeaders(['x-callback-token' => 'cb-secret-realtime-123'])
            ->postJson('/api/v1/webhooks/xendit/payout', [
                'event' => 'payout.failed',
                'data' => [
                    'id' => 'disb-fail-004',
                    'reference_id' => $pFail->reference,
                    'status' => 'FAILED',
                    'failure_code' => 'REJECTED_BY_CHANNEL',
                    'failure_reason' => 'Akun DANA dibatasi',
                ],
            ])->assertOk();

        $pFail->refresh();
        $wallet->refresh();
        $this->assertSame('failed', $pFail->status);
        $this->assertSame(100000, (int) $wallet->balanceRecord->available_balance);
        $this->assertSame(0, (int) $wallet->balanceRecord->reserved_balance);

        // Skenario Reversed
        $wdRev = $this->withHeaders(['Idempotency-Key' => 'idem-s4-rev'])
            ->postJson('/api/v1/courier/wallet/withdrawals', [
                'amount' => 30000,
                'destination_id' => $destId,
            ])->assertStatus(201);
        $pRev = PayoutTransaction::findOrFail($wdRev->json('data.id'));

        $this->withHeaders(['x-callback-token' => 'cb-secret-realtime-123'])
            ->postJson('/api/v1/webhooks/xendit/payout', [
                'event' => 'payout.reversed',
                'data' => [
                    'id' => 'disb-rev-004',
                    'reference_id' => $pRev->reference,
                    'status' => 'REVERSED',
                    'failure_code' => 'CHANNEL_REVERSAL',
                ],
            ])->assertOk();

        $pRev->refresh();
        $wallet->refresh();
        $this->assertSame('reversed', $pRev->status);
        $this->assertSame(100000, (int) $wallet->balanceRecord->available_balance);
        $this->assertSame(0, (int) $wallet->balanceRecord->reserved_balance);
        $this->assertTrue(app(LedgerReconciliationService::class)->runReconciliation()['is_clean']);
    }

    public function test_scenario_5_duplicate_webhooks_are_idempotent_with_no_double_deduction_or_refund(): void
    {
        [$user, $courier, $wallet, $destId] = $this->createFundedCourier('s5@city.test', 100000);

        Http::fake([
            'https://api.xendit.co/v2/payouts' => Http::response([
                'id' => 'disb-dup-005',
                'status' => 'ACCEPTED',
            ], 200),
        ]);

        $wd = $this->withHeaders(['Idempotency-Key' => 'idem-s5-001'])
            ->postJson('/api/v1/courier/wallet/withdrawals', [
                'amount' => 45000,
                'destination_id' => $destId,
            ])->assertStatus(201);
        $payout = PayoutTransaction::findOrFail($wd->json('data.id'));

        $payload1 = [
            'event' => 'payout.failed',
            'data' => [
                'id' => 'disb-dup-005',
                'reference_id' => $payout->reference,
                'status' => 'FAILED',
                'failure_code' => 'TEMPORARY_HOLD',
            ],
        ];

        $this->withHeaders(['x-callback-token' => 'cb-secret-realtime-123'])
            ->postJson('/api/v1/webhooks/xendit/payout', $payload1)
            ->assertOk()
            ->assertJsonPath('data.duplicate', false);

        // Retry #1: identik -> duplicate=true
        $this->withHeaders(['x-callback-token' => 'cb-secret-realtime-123'])
            ->postJson('/api/v1/webhooks/xendit/payout', $payload1)
            ->assertOk()
            ->assertJsonPath('data.duplicate', true);

        // Retry #2: body berbeda sedikit tapi transaksi sudah terminal FAILED -> tidak boleh refund ganda!
        $payload2 = $payload1;
        $payload2['retry_attempt'] = 2;
        $this->withHeaders(['x-callback-token' => 'cb-secret-realtime-123'])
            ->postJson('/api/v1/webhooks/xendit/payout', $payload2)
            ->assertOk();

        $wallet->refresh();
        $this->assertSame(100000, (int) $wallet->balanceRecord->available_balance);
        $this->assertSame(0, (int) $wallet->balanceRecord->reserved_balance);
        $this->assertTrue(app(LedgerReconciliationService::class)->runReconciliation()['is_clean']);
    }

    public function test_scenario_6_repeated_button_taps_with_same_idempotency_key_create_single_payout(): void
    {
        [$user, $courier, $wallet, $destId] = $this->createFundedCourier('s6@city.test', 100000);

        $xenditHits = 0;
        Http::fake(function (HttpClientRequest $req) use (&$xenditHits) {
            if ($req->method() === 'POST' && $req->url() === 'https://api.xendit.co/v2/payouts') {
                $xenditHits++;
                $this->assertSame('idem-tap-same-key', $req->header('Idempotency-key')[0] ?? '');

                return Http::response([
                    'id' => 'disb-tap-006',
                    'status' => 'ACCEPTED',
                ], 200);
            }

            return Http::response([], 404);
        });

        $first = $this->withHeaders(['Idempotency-Key' => 'idem-tap-same-key'])
            ->postJson('/api/v1/courier/wallet/withdrawals', [
                'amount' => 50000,
                'destination_id' => $destId,
            ])->assertStatus(201);

        $second = $this->withHeaders(['Idempotency-Key' => 'idem-tap-same-key'])
            ->postJson('/api/v1/courier/wallet/withdrawals', [
                'amount' => 50000,
                'destination_id' => $destId,
            ])->assertStatus(200);

        $this->assertTrue((bool) $second->json('data.idempotent_replay'));
        $this->assertSame($first->json('data.id'), $second->json('data.id'));
        $this->assertSame(1, PayoutTransaction::where('courier_id', $courier->id)->count());
        $this->assertSame(1, $xenditHits);

        $wallet->refresh();
        $this->assertSame(50000, (int) $wallet->balanceRecord->available_balance);
        $this->assertSame(50000, (int) $wallet->balanceRecord->reserved_balance);
    }

    public function test_scenario_7_and_8_concurrent_withdrawals_and_invalid_amounts_prevent_negative_balance(): void
    {
        [$user, $courier, $wallet, $destId] = $this->createFundedCourier('s7@city.test', 80000);

        Http::fake([
            'https://api.xendit.co/v2/payouts' => Http::response([
                'id' => 'disb-conc-007',
                'status' => 'PROCESSING',
            ], 200),
        ]);

        // Nominal di bawah minimum (default 20.000) -> 422
        $this->postJson('/api/v1/courier/wallet/withdrawals', [
            'amount' => 5000,
            'destination_id' => $destId,
        ])->assertStatus(422)->assertJsonPath('error_code', 'VALIDATION_ERROR');

        // Request 1 menghabiskan 60.000 dari 80.000
        $this->withHeaders(['Idempotency-Key' => 'idem-s7-req1'])
            ->postJson('/api/v1/courier/wallet/withdrawals', [
                'amount' => 60000,
                'destination_id' => $destId,
            ])->assertStatus(201);

        // Request 2 sebesar 60.000 saat sisa saldo 20.000 -> INSUFFICIENT_BALANCE (422)
        $this->withHeaders(['Idempotency-Key' => 'idem-s7-req2'])
            ->postJson('/api/v1/courier/wallet/withdrawals', [
                'amount' => 60000,
                'destination_id' => $destId,
            ])->assertStatus(422)->assertJsonPath('error_code', 'INSUFFICIENT_BALANCE');

        $wallet->refresh();
        $this->assertSame(20000, (int) $wallet->balanceRecord->available_balance);
        $this->assertSame(60000, (int) $wallet->balanceRecord->reserved_balance);
        $this->assertGreaterThanOrEqual(0, (int) $wallet->balanceRecord->available_balance);
    }

    public function test_scenario_9_and_10_xendit_gateway_timeout_keeps_processing_and_scheduled_sync_completes_without_duplicate_post(): void
    {
        Config::set('queue.default', 'database');
        [$user, $courier, $wallet, $destId] = $this->createFundedCourier('s9@city.test', 100000);

        $postAttempts = 0;
        Http::fake(function (HttpClientRequest $req) use (&$postAttempts) {
            if ($req->method() === 'POST' && $req->url() === 'https://api.xendit.co/v2/payouts') {
                $postAttempts++;

                return Http::response(['error_code' => 'GATEWAY_TIMEOUT', 'message' => 'Upstream timeout'], 504);
            }

            if ($req->method() === 'GET' && str_starts_with($req->url(), 'https://api.xendit.co/v2/payouts')) {
                return Http::response([
                    'data' => [
                        [
                            'id' => 'disb-recovered-009',
                            'reference_id' => $req->data()['reference_id'] ?? '',
                            'status' => 'SUCCEEDED',
                        ],
                    ],
                ], 200);
            }

            return Http::response([], 404);
        });

        $wd = $this->withHeaders(['Idempotency-Key' => 'idem-s9-001'])
            ->postJson('/api/v1/courier/wallet/withdrawals', [
                'amount' => 55000,
                'destination_id' => $destId,
            ])->assertStatus(201);

        // Tidak boleh FAILED maupun COMPLETED palsu setelah timeout
        $wd->assertJsonPath('data.status', 'processing')
            ->assertJsonPath('data.failure_code', 'PROVIDER_TIMEOUT');

        // Saat scheduler / ReconciliationJob jalan (simulasi kurir tutup app & webhook terlewat),
        // status disinkronkan via inquiry GET tanpa POST ulang!
        app(ReconciliationJob::class)->handle(
            app(LedgerReconciliationService::class),
            app(WalletLedgerManager::class),
            app(PayoutService::class)
        );

        $payout = PayoutTransaction::firstOrFail();
        $this->assertSame('completed', $payout->status);
        $this->assertSame('disb-recovered-009', $payout->provider_reference);
        $this->assertSame(1, $postAttempts);

        $wallet->refresh();
        $this->assertSame(45000, (int) $wallet->balanceRecord->available_balance);
        $this->assertSame(0, (int) $wallet->balanceRecord->reserved_balance);
        $this->assertTrue(app(LedgerReconciliationService::class)->runReconciliation()['is_clean']);
    }

    public function test_scenario_11_requires_action_and_admin_dashboard_removes_normal_verify_dependency(): void
    {
        Role::firstOrCreate(['name' => 'super-admin', 'guard_name' => 'web']);
        $admin = User::create([
            'name' => 'Finance Admin',
            'email' => 'fin-admin@city.test',
            'role' => 'admin',
        ]);
        $admin->assignRole('super-admin');

        [$user, $courier, $wallet, $destId] = $this->createFundedCourier('s11@city.test', 150000);

        Http::fake([
            'https://api.xendit.co/v2/payouts' => Http::sequence()
                ->push(['id' => 'disb-normal-proc', 'status' => 'ACCEPTED'], 200)
                ->push(['id' => 'disb-req-action', 'status' => 'REQUIRES_ACTION'], 200),
        ]);

        // 1) Normal in-flight transaction
        $this->withHeaders(['Idempotency-Key' => 'idem-s11-normal'])
            ->postJson('/api/v1/courier/wallet/withdrawals', [
                'amount' => 30000,
                'destination_id' => $destId,
            ])->assertStatus(201)->assertJsonPath('data.requires_action', false);

        // 2) REQUIRES_ACTION transaction
        $this->withHeaders(['Idempotency-Key' => 'idem-s11-reqaction'])
            ->postJson('/api/v1/courier/wallet/withdrawals', [
                'amount' => 40000,
                'destination_id' => $destId,
            ])->assertStatus(201)
            ->assertJsonPath('data.status', 'processing')
            ->assertJsonPath('data.requires_action', true)
            ->assertJsonPath('data.failure_code', 'REQUIRES_ACTION');

        $this->actingAs($admin);
        $html = $this->get('/admin/finance/payouts')->assertStatus(200)->getContent();

        $this->assertStringContainsString('disb-normal-proc', $html);
        $this->assertStringContainsString('Diproses Otomatis (Webhook)', $html);
        $this->assertStringContainsString('disb-req-action', $html);
        $this->assertStringContainsString('Butuh Tindakan Xendit', $html);
        $this->assertStringContainsString('Rekonsiliasi Status', $html);
        // Normal verify dependency removed (no button inside the normal row)
        $this->assertSame(1, substr_count($html, 'Rekonsiliasi Status'));
    }

    public function test_scenario_12_sandbox_vs_production_key_mismatch_and_callback_token_validation(): void
    {
        [$user, $courier, $wallet, $destId] = $this->createFundedCourier('s12@city.test', 100000);

        // Production environment MUST reject xnd_development_ key
        Setting::set('payment_wallet_mode', 'production', 'finance');
        Config::set('payment_wallet.mode', 'production');
        Config::set('payment_wallet.xendit.environment', 'production');
        Config::set('payment_wallet.xendit.secret_key', 'xnd_development_wrong_env_key');

        $creds = app(GatewayCredentialsResolver::class)->xendit();
        $this->assertTrue($creds['environment_mismatch']);

        $wd = $this->withHeaders(['Idempotency-Key' => 'idem-s12-mismatch'])
            ->postJson('/api/v1/courier/wallet/withdrawals', [
                'amount' => 30000,
                'destination_id' => $destId,
            ]);

        // Transaction gagal dengan aman & dana dikembalikan ke saldo tersedia
        $wd->assertStatus(201)
            ->assertJsonPath('data.status', 'failed');

        $wallet->refresh();
        $this->assertSame(100000, (int) $wallet->balanceRecord->available_balance);
        $this->assertSame(0, (int) $wallet->balanceRecord->reserved_balance);

        // Webhook dengan invalid x-callback-token harus 401
        $this->withHeaders(['x-callback-token' => 'invalid-token'])
            ->postJson('/api/v1/webhooks/xendit/payout', [
                'event' => 'payout.succeeded',
                'data' => ['id' => 'disb-any', 'status' => 'SUCCEEDED'],
            ])->assertStatus(401)->assertJsonPath('error_code', 'INVALID_WEBHOOK_SIGNATURE');
    }

    public function test_admin_provider_database_overrides_env_and_validates_environment(): void
    {
        Role::firstOrCreate(['name' => 'super-admin', 'guard_name' => 'web']);
        $admin = User::create([
            'name' => 'DB Provider Admin',
            'email' => 'db-prov@city.test',
            'role' => 'admin',
        ]);
        $admin->assignRole('super-admin');

        // Kosongkan .env / config Xendit
        Config::set('payment_wallet.mode', 'sandbox');
        Config::set('payment_wallet.xendit.environment', 'sandbox');
        Config::set('payment_wallet.xendit.secret_key', '');
        Config::set('payment_wallet.xendit.callback_token', '');

        $this->actingAs($admin);

        // Tidak boleh menyimpan environment production dengan xnd_development_ key
        $this->post('/admin/settings/xendit', [
            'xendit_environment' => 'production',
            'xendit_base_url' => 'https://api.xendit.co',
            'xendit_secret_key' => 'xnd_development_should_be_rejected',
            'xendit_callback_token' => 'cb_live_token_123456',
        ])->assertRedirect()->assertSessionHas('error');

        // Simpan environment production + xnd_production_ ke Database Admin
        $this->post('/admin/settings/xendit', [
            'xendit_environment' => 'production',
            'xendit_base_url' => 'https://api.xendit.co',
            'xendit_public_key' => 'xnd_public_production_live_123',
            'xendit_secret_key' => 'xnd_production_live_secret_123456',
            'xendit_callback_token' => 'cb_live_token_123456',
            'activate_xendit' => 1,
        ])->assertRedirect()->assertSessionHas('success');

        $resolved = app(GatewayCredentialsResolver::class)->xendit();
        $this->assertSame('database', $resolved['source']);
        $this->assertSame('production', $resolved['environment']);
        $this->assertFalse($resolved['environment_mismatch']);
        $this->assertFalse($resolved['is_sandbox']);
        $this->assertSame('production', Setting::get('xendit_environment'));
        $this->assertSame('production', Setting::get('payment_wallet_mode'));
    }
}
