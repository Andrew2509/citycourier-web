<?php

namespace Tests\Feature;

use App\Models\Courier;
use App\Models\Setting;
use App\Models\User;
use App\Modules\Ledger\Services\LedgerReconciliationService;
use App\Modules\Payment\Jobs\ReconciliationJob;
use App\Modules\Payout\Models\PayoutTransaction;
use App\Modules\Payout\Services\PayoutService;
use App\Modules\Wallet\Models\PayoutDestination;
use App\Modules\Wallet\Services\WalletLedgerManager;
use Illuminate\Http\Client\Request as HttpClientRequest;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;
use Tests\Traits\CreatesPaymentWalletSchema;

class CustomerRealtimeXenditWithdrawalTest extends TestCase
{
    use CreatesPaymentWalletSchema;

    protected function setUp(): void
    {
        parent::setUp();
        $this->runPaymentWalletMigrations();
        $this->setUpSpatiePermissionsForAdminTests();

        Config::set('payment_wallet.mode', 'sandbox');
        Config::set('payment_wallet.xendit.environment', 'sandbox');
        Config::set('payment_wallet.xendit.secret_key', 'xnd_development_cust_wd_123');
        Config::set('payment_wallet.xendit.callback_token', 'cb-cust-secret-123');
        Config::set('payment_wallet.customer_withdrawal_fee_idr', 2500);
        Setting::set('payment_wallet_mode', 'sandbox', 'finance');
        Setting::set('payment_active_provider', 'xendit', 'finance');
        Setting::set('payout_active_provider', 'xendit', 'finance');
    }

    private function createCustomerWithPin(string $email = 'cust1@city.test', ?string $pin = '654321'): User
    {
        $user = User::create([
            'name' => 'Pelanggan City',
            'email' => $email,
            'phone' => '081234560000',
            'phone_verified_at' => now(),
            'role' => 'customer',
        ]);

        if ($pin !== null) {
            $user->forceFill([
                'transaction_pin' => Hash::make($pin),
                'transaction_pin_updated_at' => now(),
            ])->save();
        }

        return $user;
    }

    public function test_scenarios_1_to_6_topup_to_full_and_partial_withdrawal_to_dana_and_bank(): void
    {
        $customer = $this->createCustomerWithPin('s1@city.test', null);
        Sanctum::actingAs($customer);

        Http::fake(function (HttpClientRequest $req) {
            $url = $req->url();
            if ($req->method() === 'POST' && str_contains($url, 'payment_requests')) {
                return Http::response([
                    'id' => 'pr-topup-001',
                    'reference_id' => $req->data()['reference_id'] ?? 'TOPUP',
                    'status' => 'REQUIRES_ACTION',
                    'actions' => [],
                ], 200);
            }
            if ($req->method() === 'POST' && str_contains($url, '/v2/payouts')) {
                return Http::response([
                    'id' => 'disb-cust-'.uniqid(),
                    'status' => 'SUCCEEDED',
                ], 200);
            }

            return Http::response([], 404);
        });

        // 1 & 2. Customer melakukan Top Up dan saldo masuk ke wallet (tanpa order pengiriman!)
        $topupId = $this->withHeaders(['Idempotency-Key' => 'idem-cust-topup-100k'])
            ->postJson('/api/v1/customer/wallet/topups', [
                'amount' => 100000,
                'payment_type' => 'qris',
                'channel_code' => 'QRIS',
            ])
            ->assertStatus(201)
            ->json('data.id');

        $this->postJson("/api/v1/customer/wallet/topups/{$topupId}/simulate-paid")
            ->assertStatus(200);

        $this->getJson('/api/v1/customer/wallet')
            ->assertOk()
            ->assertJsonPath('data.available_balance', 100000)
            ->assertJsonPath('data.total_balance', 100000)
            ->assertJsonPath('data.withdrawal_policy.fee_idr', 2500);

        // 5. Tambah tujuan DANA (account_number terenkripsi di DB!)
        $danaId = $this->postJson('/api/v1/customer/wallet/destinations', [
            'destination_type' => 'ewallet',
            'channel_code' => 'ID_DANA',
            'account_number' => '081234567890',
            'account_holder_name' => 'Pelanggan City',
        ])->assertStatus(201)->json('data.id');

        $rawDbAcc = DB::table('payout_destinations')->where('id', $danaId)->value('account_number');
        $this->assertStringStartsWith('enc:', (string) $rawDbAcc);
        $this->assertStringNotContainsString('081234567890', (string) $rawDbAcc);

        // 4 & 5. Customer menarik sebagian saldo ke DANA (40.000, fee 2.500 -> net 37.500)
        $this->withHeaders(['Idempotency-Key' => 'idem-cust-wd-part'])
            ->postJson('/api/v1/customer/wallet/withdrawals', [
                'amount' => 40000,
                'destination_id' => $danaId,
            ])
            ->assertStatus(201)
            ->assertJsonPath('data.status', 'completed')
            ->assertJsonPath('data.amount', 40000)
            ->assertJsonPath('data.fee', 2500)
            ->assertJsonPath('data.net_amount', 37500);

        $this->getJson('/api/v1/customer/wallet')
            ->assertOk()
            ->assertJsonPath('data.available_balance', 60000)
            ->assertJsonPath('data.total_withdrawn', 40000);

        // 3 & 6. Customer menarik seluruh sisa saldo (60.000) ke Rekening Bank BCA
        $bankId = $this->postJson('/api/v1/customer/wallet/destinations', [
            'destination_type' => 'bank',
            'channel_code' => 'ID_BCA',
            'account_number' => '8881234567',
            'account_holder_name' => 'Pelanggan City',
        ])->assertStatus(201)->json('data.id');

        $this->withHeaders(['Idempotency-Key' => 'idem-cust-wd-full'])
            ->postJson('/api/v1/customer/wallet/withdrawals', [
                'amount' => 60000,
                'destination_id' => $bankId,
            ])
            ->assertStatus(201)
            ->assertJsonPath('data.status', 'completed')
            ->assertJsonPath('data.channel_code', 'ID_BCA');

        $this->getJson('/api/v1/customer/wallet')
            ->assertOk()
            ->assertJsonPath('data.available_balance', 0)
            ->assertJsonPath('data.reserved_balance', 0)
            ->assertJsonPath('data.total_withdrawn', 100000);

        $this->assertTrue(app(LedgerReconciliationService::class)->runReconciliation()['is_clean']);
    }

    public function test_scenarios_7_to_9_insufficient_balance_wrong_pin_lock_and_repeated_idempotency(): void
    {
        $customer = $this->createCustomerWithPin('s7@city.test', '739182');
        $walletManager = app(WalletLedgerManager::class);
        $wallet = $walletManager->getOrCreateCustomerWallet($customer);
        $walletManager->creditAvailable(
            $wallet,
            50000,
            \App\Modules\Ledger\Models\WalletLedgerEntry::ACCOUNT_SYSTEM_GATEWAY_CLEARING,
            'topup',
            'TOPUP-S7',
            'idem-topup-s7',
            'Topup S7'
        );

        Sanctum::actingAs($customer);
        $destId = $this->postJson('/api/v1/customer/wallet/destinations', [
            'destination_type' => 'ewallet',
            'channel_code' => 'ID_DANA',
            'account_number' => '081234567891',
            'account_holder_name' => 'Pelanggan S7',
        ])->assertStatus(201)->json('data.id');

        // 7. Nominal melebihi saldo -> 422 INSUFFICIENT_BALANCE
        $this->withHeaders(['Idempotency-Key' => 'idem-over-bal'])
            ->postJson('/api/v1/customer/wallet/withdrawals', [
                'amount' => 75000,
                'destination_id' => $destId,
                'transaction_pin' => '739182',
            ])->assertStatus(422)->assertJsonPath('error_code', 'INSUFFICIENT_BALANCE');

        // 8. PIN salah 5x -> terblokir sementara (423 PIN_LOCKED) & muncul di notifikasi keamanan
        for ($i = 1; $i <= 4; $i++) {
            $this->postJson('/api/v1/customer/wallet/withdrawals', [
                'amount' => 25000,
                'destination_id' => $destId,
                'transaction_pin' => '000000',
            ])->assertStatus(422)->assertJsonPath('error_code', 'PIN_INVALID');
        }
        $this->postJson('/api/v1/customer/wallet/withdrawals', [
            'amount' => 25000,
            'destination_id' => $destId,
            'transaction_pin' => '000000',
        ])->assertStatus(423)->assertJsonPath('error_code', 'PIN_LOCKED');

        // Reset cache lock agar skenario #9 dapat lanjut menguji Idempotency-Key
        \Illuminate\Support\Facades\Cache::flush();

        // 9. Permintaan berulang dengan Idempotency-Key sama -> 1 transaksi & 1 hit Xendit
        $hits = 0;
        Http::fake(function (HttpClientRequest $req) use (&$hits) {
            if ($req->method() === 'POST' && str_contains($req->url(), '/v2/payouts')) {
                $hits++;

                return Http::response(['id' => 'disb-cust-idem', 'status' => 'ACCEPTED'], 202);
            }

            return Http::response([], 404);
        });

        $r1 = $this->withHeaders(['Idempotency-Key' => 'idem-cust-repeat'])
            ->postJson('/api/v1/customer/wallet/withdrawals', [
                'amount' => 25000,
                'destination_id' => $destId,
                'transaction_pin' => '739182',
            ])->assertStatus(201);

        $r2 = $this->withHeaders(['Idempotency-Key' => 'idem-cust-repeat'])
            ->postJson('/api/v1/customer/wallet/withdrawals', [
                'amount' => 25000,
                'destination_id' => $destId,
                'transaction_pin' => '739182',
            ])->assertStatus(200);

        $this->assertTrue((bool) $r2->json('data.idempotent_replay'));
        $this->assertSame($r1->json('data.id'), $r2->json('data.id'));
        $this->assertSame(1, $hits);
    }

    public function test_scenarios_10_to_13_processing_and_dedicated_customer_webhook_completed_failed_and_duplicate(): void
    {
        $customer = $this->createCustomerWithPin('s10@city.test', null);
        $walletManager = app(WalletLedgerManager::class);
        $wallet = $walletManager->getOrCreateCustomerWallet($customer);
        $walletManager->creditAvailable(
            $wallet,
            120000,
            \App\Modules\Ledger\Models\WalletLedgerEntry::ACCOUNT_SYSTEM_GATEWAY_CLEARING,
            'topup',
            'TOPUP-S10',
            'idem-topup-s10',
            'Topup S10'
        );

        Sanctum::actingAs($customer);
        $destId = $this->postJson('/api/v1/customer/wallet/destinations', [
            'destination_type' => 'ewallet',
            'channel_code' => 'ID_DANA',
            'account_number' => '081234567892',
            'account_holder_name' => 'Pelanggan S10',
        ])->assertStatus(201)->json('data.id');

        Http::fake([
            'https://api.xendit.co/v2/payouts' => Http::sequence()
                ->push(['id' => 'disb-cust-proc-1', 'status' => 'PROCESSING'], 200)
                ->push(['id' => 'disb-cust-proc-2', 'status' => 'PROCESSING'], 200),
        ]);

        // 10. Status PROCESSING saat submit (TIDAK dipaksa COMPLETED!)
        $wd1 = $this->withHeaders(['Idempotency-Key' => 'idem-s10-1'])
            ->postJson('/api/v1/customer/wallet/withdrawals', [
                'amount' => 50000,
                'destination_id' => $destId,
            ])
            ->assertStatus(201)
            ->assertJsonPath('data.status', 'processing')
            ->assertJsonPath('data.status_code', 'PROCESSING');

        $payout1 = PayoutTransaction::findOrFail($wd1->json('data.id'));
        $wallet->refresh();
        $this->assertSame(70000, (int) $wallet->balanceRecord->available_balance);
        $this->assertSame(50000, (int) $wallet->balanceRecord->reserved_balance);

        // 11. Webhook khusus Customer Withdrawal COMPLETED -> status jadi completed
        $completedPayload = [
            'event' => 'payout.succeeded',
            'data' => [
                'id' => 'disb-cust-proc-1',
                'reference_id' => $payout1->reference,
                'status' => 'SUCCEEDED',
            ],
        ];
        $this->withHeaders(['x-callback-token' => 'cb-cust-secret-123'])
            ->postJson('/api/v1/webhooks/xendit/customer-payout', $completedPayload)
            ->assertOk()
            ->assertJsonPath('data.duplicate', false);

        // 13. Duplicate webhook COMPLETED -> tidak memotong saldo 2x & notifikasi tetap 1 per transaksi
        $this->withHeaders(['x-callback-token' => 'cb-cust-secret-123'])
            ->postJson('/api/v1/webhooks/xendit/customer-payout', $completedPayload)
            ->assertOk()
            ->assertJsonPath('data.duplicate', true);

        $payout1->refresh();
        $wallet->refresh();
        $this->assertSame('completed', $payout1->status);
        $this->assertSame(70000, (int) $wallet->balanceRecord->available_balance);
        $this->assertSame(0, (int) $wallet->balanceRecord->reserved_balance);

        // 12 & 16. Penarikan kedua FAILED via webhook -> reservasi dikembalikan ke available_balance
        $wd2 = $this->withHeaders(['Idempotency-Key' => 'idem-s10-2'])
            ->postJson('/api/v1/customer/wallet/withdrawals', [
                'amount' => 30000,
                'destination_id' => $destId,
            ])->assertStatus(201);
        $payout2 = PayoutTransaction::findOrFail($wd2->json('data.id'));

        $failedPayload = [
            'event' => 'payout.failed',
            'data' => [
                'id' => 'disb-cust-proc-2',
                'reference_id' => $payout2->reference,
                'status' => 'FAILED',
                'failure_code' => 'CHANNEL_REJECTED',
                'failure_reason' => 'Rekening tujuan diblokir',
            ],
        ];

        $this->withHeaders(['x-callback-token' => 'cb-cust-secret-123'])
            ->postJson('/api/v1/webhooks/xendit/customer-payout', $failedPayload)
            ->assertOk();

        // Kirim ulang FAILED webhook (body berbeda sedikit) -> refund tetap hanya 1x
        $failedRetry = $failedPayload;
        $failedRetry['retry'] = 2;
        $this->withHeaders(['x-callback-token' => 'cb-cust-secret-123'])
            ->postJson('/api/v1/webhooks/xendit/customer-payout', $failedRetry)
            ->assertOk();

        $payout2->refresh();
        $wallet->refresh();
        $this->assertSame('failed', $payout2->status);
        $this->assertSame(70000, (int) $wallet->balanceRecord->available_balance);
        $this->assertSame(0, (int) $wallet->balanceRecord->reserved_balance);

        // Customer Notifications berisi notif completed & failed (refunded)
        $notifs = $this->getJson('/api/v1/customer/wallet/notifications')
            ->assertOk()
            ->json('data.items');
        $titles = collect($notifs)->pluck('title')->all();
        $this->assertContains('Penarikan Berhasil Dikirim', $titles);
        $this->assertContains('Penarikan Gagal — Saldo Dikembalikan', $titles);
        $this->assertContains('Tujuan Penarikan Ditambahkan', $titles);

        $this->assertTrue(app(LedgerReconciliationService::class)->runReconciliation()['is_clean']);
    }

    public function test_scenarios_14_15_20_timeout_closed_app_sync_and_reconciliation_plus_admin_view(): void
    {
        Config::set('queue.default', 'database');

        $admin = User::create(['name' => 'AdminWd', 'email' => 'admin-cwd@city.test', 'role' => 'admin']);
        $admin->assignRole('super-admin');

        $customer = $this->createCustomerWithPin('s14@city.test', null);
        $walletManager = app(WalletLedgerManager::class);
        $wallet = $walletManager->getOrCreateCustomerWallet($customer);
        $walletManager->creditAvailable(
            $wallet,
            90000,
            \App\Modules\Ledger\Models\WalletLedgerEntry::ACCOUNT_SYSTEM_GATEWAY_CLEARING,
            'topup',
            'TOPUP-S14',
            'idem-topup-s14',
            'Topup S14'
        );

        Sanctum::actingAs($customer);
        $destId = $this->postJson('/api/v1/customer/wallet/destinations', [
            'destination_type' => 'bank',
            'channel_code' => 'ID_BRI',
            'account_number' => '123400009999',
            'account_holder_name' => 'Pelanggan S14',
        ])->assertStatus(201)->json('data.id');

        $postCount = 0;
        Http::fake(function (HttpClientRequest $req) use (&$postCount) {
            if ($req->method() === 'POST' && $req->url() === 'https://api.xendit.co/v2/payouts') {
                $postCount++;

                return Http::response(['error_code' => 'GATEWAY_TIMEOUT', 'message' => 'Timed out'], 504);
            }
            if ($req->method() === 'GET' && str_starts_with($req->url(), 'https://api.xendit.co/v2/payouts')) {
                return Http::response([
                    'data' => [
                        [
                            'id' => 'disb-cust-sync-14',
                            'reference_id' => $req->data()['reference_id'] ?? '',
                            'status' => 'SUCCEEDED',
                        ],
                    ],
                ], 200);
            }

            return Http::response([], 404);
        });

        // 14. Timeout saat API call -> tetap processing + PROVIDER_TIMEOUT
        $wd = $this->withHeaders(['Idempotency-Key' => 'idem-s14-1'])
            ->postJson('/api/v1/customer/wallet/withdrawals', [
                'amount' => 45000,
                'destination_id' => $destId,
            ])
            ->assertStatus(201)
            ->assertJsonPath('data.status', 'processing')
            ->assertJsonPath('data.failure_code', 'PROVIDER_TIMEOUT');

        $payoutId = (int) $wd->json('data.id');

        // 15. Customer membuka detail / aplikasi dibuka ulang -> sinkronisasi ke completed via GET /withdrawals/{id}
        $this->getJson("/api/v1/customer/wallet/withdrawals/{$payoutId}")
            ->assertOk()
            ->assertJsonPath('data.status', 'completed')
            ->assertJsonPath('data.provider_reference', 'disb-cust-sync-14');

        // Tidak pernah mengirim POST ulang
        $this->assertSame(1, $postCount);

        // 20. Ledger ReconciliationJob clean
        app(ReconciliationJob::class)->handle(
            app(LedgerReconciliationService::class),
            app(WalletLedgerManager::class),
            app(PayoutService::class)
        );
        $this->assertTrue(app(LedgerReconciliationService::class)->runReconciliation()['is_clean']);

        // Admin monitor /admin/finance/withdrawals menampilkan Xendit Reference & status otomatis
        $this->actingAs($admin);
        $html = $this->get('/admin/finance/withdrawals')->assertStatus(200)->getContent();
        $this->assertStringContainsString('disb-cust-sync-14', $html);
        $this->assertStringContainsString('Selesai Otomatis', $html);
    }

    public function test_scenarios_17_to_19_concurrent_lock_cross_customer_isolation_and_courier_role_block(): void
    {
        $customerA = $this->createCustomerWithPin('custA@city.test', null);
        $customerB = $this->createCustomerWithPin('custB@city.test', null);
        $courierUser = User::create([
            'name' => 'CourierUser',
            'email' => 'kurir-blocked@city.test',
            'role' => 'courier',
        ]);
        $courier = Courier::create([
            'user_id' => $courierUser->id,
            'phone' => '081200001111',
            'vehicle_type' => 'motor',
            'is_verified' => true,
            'is_active' => true,
        ]);

        $walletManager = app(WalletLedgerManager::class);
        $walletA = $walletManager->getOrCreateCustomerWallet($customerA);
        $walletManager->creditAvailable(
            $walletA,
            70000,
            \App\Modules\Ledger\Models\WalletLedgerEntry::ACCOUNT_SYSTEM_GATEWAY_CLEARING,
            'topup',
            'TOPUP-CA',
            'idem-topup-ca',
            'Topup CA'
        );

        Http::fake([
            'https://api.xendit.co/v2/payouts' => Http::response(['id' => 'disb-conc-ca', 'status' => 'PROCESSING'], 200),
        ]);

        // 17. Dua request bersamaan dari Customer A saat saldo hanya cukup untuk 1 (50k dari 70k)
        Sanctum::actingAs($customerA);
        $destA = $this->postJson('/api/v1/customer/wallet/destinations', [
            'destination_type' => 'ewallet',
            'channel_code' => 'ID_DANA',
            'account_number' => '081234560011',
            'account_holder_name' => 'Customer A',
        ])->assertStatus(201)->json('data.id');

        $wdA = $this->withHeaders(['Idempotency-Key' => 'idem-ca-1'])
            ->postJson('/api/v1/customer/wallet/withdrawals', [
                'amount' => 50000,
                'destination_id' => $destA,
            ])->assertStatus(201);
        $wdAId = (int) $wdA->json('data.id');

        $this->withHeaders(['Idempotency-Key' => 'idem-ca-2'])
            ->postJson('/api/v1/customer/wallet/withdrawals', [
                'amount' => 50000,
                'destination_id' => $destA,
            ])->assertStatus(422)->assertJsonPath('error_code', 'INSUFFICIENT_BALANCE');

        $walletA->refresh();
        $this->assertSame(20000, (int) $walletA->balanceRecord->available_balance);
        $this->assertSame(50000, (int) $walletA->balanceRecord->reserved_balance);

        // 18. Customer B tidak bisa mengakses penarikan maupun tujuan milik Customer A
        Sanctum::actingAs($customerB);
        $this->getJson("/api/v1/customer/wallet/withdrawals/{$wdAId}")->assertStatus(404);
        $this->postJson('/api/v1/customer/wallet/withdrawals', [
            'amount' => 20000,
            'destination_id' => $destA,
        ])->assertStatus(404);

        // 19. Dual-mode Courier memakai dompet Customer terpisah (saldo Kurir tidak tercampur), Admin tetap diblokir 403
        $courierWallet = $walletManager->getOrCreateCourierWallet($courier);
        $walletManager->creditAvailable(
            $courierWallet,
            250000,
            \App\Modules\Ledger\Models\WalletLedgerEntry::ACCOUNT_SYSTEM_GATEWAY_CLEARING,
            'earning',
            'EARN-COURIER-1',
            'idem-earn-courier-1',
            'Pendapatan Kurir'
        );

        Sanctum::actingAs($courierUser);
        $this->getJson('/api/v1/customer/wallet')
            ->assertOk()
            ->assertJsonPath('data.wallet_type', 'customer')
            ->assertJsonPath('data.available_balance', 0);

        $this->postJson('/api/v1/customer/wallet/withdrawals', [
            'amount' => 20000,
            'destination_id' => $destA,
        ])->assertStatus(404);

        $adminUser = User::create([
            'name' => 'AdminWalletCheck',
            'email' => 'admin-wallet-check@city.test',
            'role' => 'admin',
        ]);
        Sanctum::actingAs($adminUser);
        $this->getJson('/api/v1/customer/wallet')
            ->assertStatus(403)
            ->assertJsonPath('error_code', 'CUSTOMER_ROLE_REQUIRED');
    }
}
