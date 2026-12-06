<?php

namespace Tests\Feature;

use App\Models\Courier;
use App\Models\User;
use App\Models\WalletTransaction;
use App\Modules\Ledger\Models\WalletLedgerEntry;
use App\Modules\Payout\Services\PayoutService;
use App\Modules\Wallet\Services\WalletLedgerManager;
use Illuminate\Support\Facades\Config;
use Laravel\Sanctum\Sanctum;
use Mockery;
use RuntimeException;
use Tests\TestCase;
use Tests\Traits\CreatesPaymentWalletSchema;

class CustomerWalletTransactionsTest extends TestCase
{
    use CreatesPaymentWalletSchema;

    protected function setUp(): void
    {
        parent::setUp();
        $this->runPaymentWalletMigrations();
        Config::set('payment_wallet.mode', 'sandbox');
    }

    public function test_unauthenticated_and_admin_requests_are_rejected_while_dual_mode_courier_stays_isolated(): void
    {
        $this->getJson('/api/v1/customer/wallet/transactions')
            ->assertStatus(401);

        $admin = User::create([
            'name' => 'Admin Uji',
            'email' => 'admin-tx@city.test',
            'role' => 'admin',
        ]);
        Sanctum::actingAs($admin);

        $this->getJson('/api/v1/customer/wallet/transactions')
            ->assertStatus(403)
            ->assertJsonPath('error_code', 'CUSTOMER_ROLE_REQUIRED');

        $dualUser = User::create([
            'name' => 'Kurir Dual Mode',
            'email' => 'kurir-tx@city.test',
            'role' => 'courier',
        ]);
        $courier = Courier::create([
            'user_id' => $dualUser->id,
            'phone' => '081299990000',
            'vehicle_type' => 'motor',
            'is_verified' => true,
            'is_active' => true,
        ]);

        $walletManager = app(WalletLedgerManager::class);
        $courierWallet = $walletManager->getOrCreateCourierWallet($courier);
        $walletManager->creditAvailable(
            $courierWallet,
            175000,
            WalletLedgerEntry::ACCOUNT_SYSTEM_GATEWAY_CLEARING,
            'earning',
            'EARN-DUAL-1',
            'idem-earn-dual-1',
            'Pendapatan Pengiriman'
        );

        Sanctum::actingAs($dualUser);

        // Saldo dan transaksi pendapatan kurir TIDAK boleh muncul di riwayat Customer Wallet
        $this->getJson('/api/v1/customer/wallet/transactions')
            ->assertStatus(200)
            ->assertJsonPath('success', true)
            ->assertJsonCount(0, 'data.items');

        $customerWallet = $walletManager->getOrCreateCustomerWallet($dualUser);
        $walletManager->creditAvailable(
            $customerWallet,
            50000,
            WalletLedgerEntry::ACCOUNT_SYSTEM_GATEWAY_CLEARING,
            'topup',
            'TOPUP-DUAL-1',
            'idem-topup-dual-1',
            'Top-up Pribadi'
        );

        $this->getJson('/api/v1/customer/wallet/transactions')
            ->assertStatus(200)
            ->assertJsonCount(1, 'data.items')
            ->assertJsonPath('data.items.0.reference_id', 'TOPUP-DUAL-1');
    }

    public function test_empty_paginated_filtered_and_isolated_customer_transactions(): void
    {
        $customerA = User::create([
            'name' => 'Andi Customer',
            'email' => 'andi-tx@city.test',
            'role' => 'customer',
        ]);
        $customerB = User::create([
            'name' => 'Budi Customer',
            'email' => 'budi-tx@city.test',
            'role' => 'customer',
        ]);

        Sanctum::actingAs($customerA);

        // 1. Customer belum memiliki transaksi
        $this->getJson('/api/v1/customer/wallet/transactions')
            ->assertStatus(200)
            ->assertJsonPath('success', true)
            ->assertJsonCount(0, 'data.items')
            ->assertJsonPath('data.pagination.current_page', 1)
            ->assertJsonPath('data.pagination.last_page', 1)
            ->assertJsonPath('data.pagination.total', 0);

        $walletManager = app(WalletLedgerManager::class);
        $walletA = $walletManager->getOrCreateCustomerWallet($customerA);
        $walletB = $walletManager->getOrCreateCustomerWallet($customerB);

        // Buat transaksi milik customer B (tidak boleh bocor ke customer A)
        $txB = WalletTransaction::create([
            'wallet_id' => $walletB->id,
            'user_id' => $customerB->id,
            'wallet_type' => 'customer',
            'type' => 'topup',
            'direction' => 'credit',
            'amount' => 99000,
            'amount_idr' => 99000,
            'fee' => 0,
            'net_amount' => 99000,
            'balance_after' => 99000,
            'status' => 'completed',
            'reference' => 'TOPUP-B-1',
            'idempotency_key' => 'idem-b-1',
            'description' => 'Top-up milik Budi',
            'mode' => 'sandbox',
            'metadata' => ['channel' => 'QRIS'],
        ]);

        // Buat 20 transaksi untuk customer A (topup, order_payment, withdrawal, refund)
        for ($i = 1; $i <= 20; $i++) {
            $type = match ($i % 4) {
                1 => 'topup',
                2 => 'order_payment',
                3 => 'withdrawal',
                default => 'refund',
            };
            $direction = in_array($type, ['topup', 'refund'], true) ? 'credit' : 'debit';
            WalletTransaction::create([
                'wallet_id' => $walletA->id,
                'user_id' => $customerA->id,
                'wallet_type' => 'customer',
                'type' => $type,
                'direction' => $direction,
                'amount' => $direction === 'debit' ? -(10000 * $i) : (10000 * $i),
                'amount_idr' => 10000 * $i,
                'fee' => 0,
                'net_amount' => $direction === 'debit' ? -(10000 * $i) : (10000 * $i),
                'balance_after' => 100000,
                'status' => $i === 19 ? 'processing' : 'completed',
                'reference' => "TX-A-{$i}",
                'idempotency_key' => "idem-a-{$i}",
                'description' => "Transaksi A #{$i}",
                'mode' => 'sandbox',
                'metadata' => ['seq' => $i],
            ]);
        }

        // 2. Halaman 1 & halaman 2 pagination
        $page1 = $this->getJson('/api/v1/customer/wallet/transactions?page=1&per_page=15')
            ->assertStatus(200)
            ->assertJsonPath('success', true)
            ->assertJsonCount(15, 'data.items')
            ->assertJsonPath('data.pagination.current_page', 1)
            ->assertJsonPath('data.pagination.last_page', 2)
            ->assertJsonPath('data.pagination.total', 20);

        $firstId = $page1->json('data.items.0.id');
        $this->assertNotNull($firstId);

        $this->getJson('/api/v1/customer/wallet/transactions?page=2&per_page=15')
            ->assertStatus(200)
            ->assertJsonCount(5, 'data.items')
            ->assertJsonPath('data.pagination.current_page', 2);

        // 3. Filter type & status
        $this->getJson('/api/v1/customer/wallet/transactions?type=withdrawal')
            ->assertStatus(200)
            ->assertJsonCount(5, 'data.items');

        $this->getJson('/api/v1/customer/wallet/transactions?status=processing')
            ->assertStatus(200)
            ->assertJsonCount(1, 'data.items')
            ->assertJsonPath('data.items.0.reference_id', 'TX-A-19');

        // 4. Detail transaksi sendiri berhasil, milik pengguna lain -> 404
        $this->getJson("/api/v1/customer/wallet/transactions/{$firstId}")
            ->assertStatus(200)
            ->assertJsonPath('data.id', $firstId);

        $this->getJson("/api/v1/customer/wallet/transactions/{$txB->id}")
            ->assertStatus(404);
    }

    public function test_transactions_endpoint_remains_available_if_payout_sync_throws(): void
    {
        $customer = User::create([
            'name' => 'Sari Customer',
            'email' => 'sari-tx@city.test',
            'role' => 'customer',
        ]);
        $wallet = app(WalletLedgerManager::class)->getOrCreateCustomerWallet($customer);

        WalletTransaction::create([
            'wallet_id' => $wallet->id,
            'user_id' => $customer->id,
            'wallet_type' => 'customer',
            'type' => 'topup',
            'direction' => 'credit',
            'amount' => 50000,
            'amount_idr' => 50000,
            'fee' => 0,
            'net_amount' => 50000,
            'balance_after' => 50000,
            'status' => 'completed',
            'reference' => 'TOPUP-SAFE-1',
            'idempotency_key' => 'idem-safe-1',
            'description' => 'Top-up QRIS',
            'mode' => 'sandbox',
            'metadata' => [],
        ]);

        $mockPayout = Mockery::mock(PayoutService::class);
        $mockPayout->shouldReceive('syncPendingPayoutsForCustomer')
            ->once()
            ->andThrow(new RuntimeException('Simulated Xendit sync outage'));
        $this->app->instance(PayoutService::class, $mockPayout);

        Sanctum::actingAs($customer);
        $this->getJson('/api/v1/customer/wallet/transactions')
            ->assertStatus(200)
            ->assertJsonPath('success', true)
            ->assertJsonCount(1, 'data.items')
            ->assertJsonPath('data.items.0.reference_id', 'TOPUP-SAFE-1');
    }
}
