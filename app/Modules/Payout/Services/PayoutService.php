<?php

namespace App\Modules\Payout\Services;

use App\Models\Courier;
use App\Models\Setting;
use App\Models\User;
use App\Models\Wallet;
use App\Modules\Earnings\Models\CourierEarning;
use App\Modules\Earnings\Services\CourierEarningService;
use App\Modules\Payment\Providers\ProviderResolver;
use App\Modules\Payout\Jobs\PayoutProcessingJob;
use App\Modules\Payout\Jobs\PayoutStatusCheckJob;
use App\Modules\Payout\Models\PayoutTransaction;
use App\Modules\Wallet\Models\PayoutDestination;
use App\Modules\Wallet\Services\WalletLedgerManager;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use InvalidArgumentException;
use RuntimeException;

class PayoutService
{
    public function __construct(
        private readonly WalletLedgerManager $walletManager,
        private readonly ProviderResolver $providerResolver,
        private readonly CourierEarningService $earningService
    ) {}

    public function minCourierPayoutIdr(): int
    {
        $default = (int) config('payment_wallet.courier_payout.min_amount_idr', 20000);
        if (Schema::hasTable('settings')) {
            $val = Setting::get('courier_min_payout_idr');
            if ($val !== null && $val !== '') {
                return max(1000, (int) $val);
            }
        }

        return $default;
    }

    public function isCourierAutoPayoutEnabled(): bool
    {
        $default = (bool) config('payment_wallet.courier_payout.auto_enabled', true);
        if (Schema::hasTable('settings')) {
            $val = Setting::get('courier_auto_payout_enabled');
            if ($val !== null && $val !== '') {
                return filter_var($val, FILTER_VALIDATE_BOOLEAN);
            }
        }

        return $default;
    }

    /**
     * Customer wallet withdrawal (HARD BLOCKED in production unless legally/regulatory approved).
     */
    public function requestCustomerWithdrawal(
        User $user,
        int $amount,
        int $destinationId,
        string $idempotencyKey
    ): array {
        if (! $this->providerResolver->isCustomerWithdrawalEnabled()) {
            throw new RuntimeException(
                'CUSTOMER_WITHDRAWAL_DISABLED_IN_PRODUCTION:Penarikan dana wallet pelanggan dinonaktifkan di production hingga struktur regulasi dan persetujuan penyedia pembayaran terpenuhi.'
            );
        }

        $min = (int) config('payment_wallet.customer_withdrawal_min_amount_idr', 10000);
        $max = (int) config('payment_wallet.customer_withdrawal_max_amount_idr', 5000000);
        if ($amount < $min || $amount > $max) {
            throw new InvalidArgumentException("Nominal penarikan harus antara Rp {$min} dan Rp {$max}.");
        }

        $existing = PayoutTransaction::where('idempotency_key', $idempotencyKey)
            ->where('user_id', $user->id)
            ->first();
        if ($existing) {
            return ['payout' => $existing, 'idempotent_replay' => true];
        }

        $destination = PayoutDestination::where('id', $destinationId)
            ->where('user_id', $user->id)
            ->where('owner_type', 'customer')
            ->where('is_active', true)
            ->firstOrFail();

        $fee = (int) config('payment_wallet.customer_withdrawal_fee_idr', 0);
        if ($amount <= $fee) {
            throw new InvalidArgumentException('Nominal penarikan harus lebih besar dari biaya admin.');
        }

        $payout = $this->createManualPayoutTransaction(
            $user,
            'customer',
            null,
            $destination,
            'customer_withdrawal',
            'WD-CUST-'.now()->format('YmdHis').'-'.strtoupper(Str::random(6)),
            $amount,
            $fee,
            $idempotencyKey,
            'Withdrawal requested'
        );

        return ['payout' => $payout, 'idempotent_replay' => false];
    }

    /**
     * Courier manual withdrawal via v1 Sandbox/Production Payout Provider & PayoutDestination.
     */
    public function requestCourierWithdrawal(
        User $user,
        Courier $courier,
        int $amount,
        int $destinationId,
        string $idempotencyKey
    ): array {
        $min = $this->minCourierPayoutIdr();
        $max = (int) config('payment_wallet.courier_payout.max_amount_idr', 5000000);
        if ($amount < $min || $amount > $max) {
            throw new InvalidArgumentException("Nominal penarikan kurir harus antara Rp {$min} dan Rp {$max}.");
        }

        $existing = PayoutTransaction::where('idempotency_key', $idempotencyKey)
            ->where('courier_id', $courier->id)
            ->first();
        if ($existing) {
            return ['payout' => $existing, 'idempotent_replay' => true];
        }

        $destination = PayoutDestination::where('id', $destinationId)
            ->where('user_id', $user->id)
            ->where('owner_type', 'courier')
            ->where('is_active', true)
            ->firstOrFail();

        $fee = (int) config('payment_wallet.courier_payout.fee_idr', 0);
        if ($amount <= $fee) {
            throw new InvalidArgumentException('Nominal penarikan harus lebih besar dari biaya admin.');
        }

        $payout = $this->createManualPayoutTransaction(
            $user,
            'courier',
            $courier,
            $destination,
            'courier_manual_withdrawal',
            'WD-CUR-'.$courier->id.'-'.now()->format('YmdHis').'-'.strtoupper(Str::random(4)),
            $amount,
            $fee,
            $idempotencyKey,
            'Courier manual withdrawal requested'
        );

        return ['payout' => $payout, 'idempotent_replay' => false];
    }

    private function createManualPayoutTransaction(
        User $user,
        string $ownerType,
        ?Courier $courier,
        PayoutDestination $destination,
        string $payoutType,
        string $reference,
        int $amount,
        int $fee,
        string $idempotencyKey,
        string $historyPrefix
    ): PayoutTransaction {
        $payout = DB::transaction(function () use (
            $user,
            $ownerType,
            $courier,
            $destination,
            $payoutType,
            $reference,
            $amount,
            $fee,
            $idempotencyKey,
            $historyPrefix
        ) {
            $wallet = $ownerType === 'courier' && $courier !== null
                ? $this->walletManager->getOrCreateCourierWallet($courier)
                : $this->walletManager->getOrCreateCustomerWallet($user);

            $wallet = Wallet::where('id', $wallet->id)->lockForUpdate()->firstOrFail();

            // Re-check idempotency_key inside the wallet lock to guarantee atomic duplicate protection
            $concurrentDuplicate = PayoutTransaction::where('idempotency_key', $idempotencyKey)->first();
            if ($concurrentDuplicate) {
                return $concurrentDuplicate;
            }

            $this->walletManager->assertNotFrozen($wallet);

            $balance = $this->walletManager->ensureBalanceProjection($wallet);
            $available = (int) round((float) $balance->available_balance);
            if ($available < $amount) {
                throw new RuntimeException("INSUFFICIENT_BALANCE:Saldo tersedia Rp {$available} tidak mencukupi.");
            }

            $mode = $this->providerResolver->currentMode();
            $provider = $this->providerResolver->resolvePayoutProvider();

            $payout = PayoutTransaction::create([
                'reference' => $reference,
                'idempotency_key' => $idempotencyKey,
                'owner_type' => $ownerType,
                'user_id' => $user->id,
                'courier_id' => $courier?->id,
                'wallet_id' => $wallet->id,
                'payout_destination_id' => $destination->id,
                'payout_type' => $payoutType,
                'provider' => $provider->providerCode(),
                'mode' => $mode,
                'is_simulated' => $provider->providerCode() === 'mock',
                'channel_code' => $destination->channel_code,
                'account_number_masked' => $destination->account_number_masked,
                'account_holder_name' => $destination->account_holder_name,
                'amount' => $amount,
                'fee' => $fee,
                'net_amount' => $amount - $fee,
                'status' => 'pending',
                'scheduled_at' => now(),
            ]);
            $payout->appendStatusHistory('pending', "{$historyPrefix} ({$mode} mode)");
            $payout->save();

            $this->walletManager->reserveForPayout(
                $wallet,
                $amount,
                $reference,
                'wd-reserve-'.$payout->id,
                "Penarikan wallet ke {$destination->channel_name} ({$destination->account_number_masked})",
                PayoutTransaction::class,
                $payout->id,
                $mode,
                ['payout_id' => $payout->id, 'payout_type' => $payoutType]
            );

            return $payout;
        });

        PayoutProcessingJob::dispatchSync($payout->id);

        return $payout->fresh();
    }

    /**
     * Scheduler entry: settle mature earnings then schedule automatic courier payouts.
     *
     * @return array{released_earnings: int, scheduled_payouts: int}
     */
    public function runScheduledCourierAutoPayouts(): array
    {
        $released = 0;
        if ((bool) config('payment_wallet.courier_earnings.auto_release_enabled', true)) {
            $released = $this->earningService->releaseMatureEarnings();
        }

        if (! $this->isCourierAutoPayoutEnabled()) {
            return ['released_earnings' => $released, 'scheduled_payouts' => 0];
        }

        if ($this->providerResolver->isPayoutProviderDisabled()) {
            return ['released_earnings' => $released, 'scheduled_payouts' => 0];
        }

        $minPayout = $this->minCourierPayoutIdr();
        $fee = (int) config('payment_wallet.courier_payout.fee_idr', 0);
        $requireVerified = (bool) config('payment_wallet.courier_payout.require_verified_destination', true);
        $scheduledCount = 0;

        $candidateWallets = Wallet::where('wallet_type', 'courier')
            ->where('status', 'active')
            ->whereNull('frozen_at')
            ->where('available_balance', '>=', $minPayout)
            ->get();

        foreach ($candidateWallets as $walletCandidate) {
            $payout = $this->scheduleSingleCourierPayout($walletCandidate->id, $minPayout, $fee, $requireVerified);
            if ($payout) {
                $scheduledCount++;
                PayoutProcessingJob::dispatchSync($payout->id);
            }
        }

        return [
            'released_earnings' => $released,
            'scheduled_payouts' => $scheduledCount,
        ];
    }

    public function scheduleSingleCourierPayout(
        int $walletId,
        ?int $minPayout = null,
        int $fee = 0,
        bool $requireVerified = true
    ): ?PayoutTransaction {
        $minPayout = $minPayout ?? $this->minCourierPayoutIdr();

        return DB::transaction(function () use ($walletId, $minPayout, $fee, $requireVerified) {
            $wallet = Wallet::where('id', $walletId)->lockForUpdate()->first();
            if (! $wallet || $wallet->isFrozen() || ! $wallet->courier_id) {
                return null;
            }

            $balance = $this->walletManager->ensureBalanceProjection($wallet);
            $available = (int) $balance->available_balance;
            if ($available < $minPayout || $available <= $fee) {
                return null;
            }

            // Prevent duplicate concurrent payout for same courier wallet
            $hasInFlight = PayoutTransaction::where('wallet_id', $wallet->id)
                ->whereIn('status', ['pending', 'processing'])
                ->exists();
            if ($hasInFlight) {
                return null;
            }

            $courier = Courier::find($wallet->courier_id);
            if (! $courier || ! $courier->user_id) {
                return null;
            }

            $destQuery = PayoutDestination::where('user_id', $courier->user_id)
                ->where('owner_type', 'courier')
                ->where('is_active', true)
                ->where('is_default', true);

            if ($requireVerified) {
                $destQuery->where('is_verified', true);
            }

            $destination = $destQuery->first();
            if (! $destination) {
                return null;
            }

            $mode = $this->providerResolver->currentMode();
            $provider = $this->providerResolver->resolvePayoutProvider();
            $reference = 'PO-CUR-'.$courier->id.'-'.now()->format('YmdHis').'-'.strtoupper(Str::random(4));
            $idempotencyKey = 'auto-payout-c'.$courier->id.'-'.now()->format('YmdHi').'-'.Str::random(6);

            $payout = PayoutTransaction::create([
                'reference' => $reference,
                'idempotency_key' => $idempotencyKey,
                'owner_type' => 'courier',
                'user_id' => $courier->user_id,
                'courier_id' => $courier->id,
                'wallet_id' => $wallet->id,
                'payout_destination_id' => $destination->id,
                'payout_type' => 'courier_auto_payout',
                'provider' => $provider->providerCode(),
                'mode' => $mode,
                'is_simulated' => $provider->providerCode() === 'mock',
                'channel_code' => $destination->channel_code,
                'account_number_masked' => $destination->account_number_masked,
                'account_holder_name' => $destination->account_holder_name,
                'amount' => $available,
                'fee' => $fee,
                'net_amount' => $available - $fee,
                'status' => 'pending',
                'scheduled_at' => now(),
            ]);
            $payout->appendStatusHistory('pending', 'Scheduled automatic courier payout');
            $payout->save();

            // Reserve eligible earnings
            CourierEarning::where('courier_id', $courier->id)
                ->where('status', 'available')
                ->update([
                    'status' => 'reserved',
                    'payout_transaction_id' => $payout->id,
                ]);

            $this->walletManager->reserveForPayout(
                $wallet,
                $available,
                $reference,
                'po-reserve-'.$payout->id,
                "Auto-payout kurir ke {$destination->channel_name} ({$destination->account_number_masked})",
                PayoutTransaction::class,
                $payout->id,
                $mode,
                ['payout_id' => $payout->id, 'courier_id' => $courier->id]
            );

            return $payout->fresh();
        });
    }

    /**
     * Dispatch or verify a payout transaction with provider.
     * Enforces timeout rule: verify provider status BEFORE retrying.
     */
    public function processPayoutTransaction(int $payoutId): PayoutTransaction
    {
        $payout = PayoutTransaction::with(['destination', 'wallet'])->findOrFail($payoutId);

        if (in_array($payout->status, ['completed', 'failed', 'reversed'], true)) {
            return $payout;
        }

        // If previously submitted or timed out, verify with provider FIRST before risking duplicate payout
        if ($payout->provider_reference !== null || $payout->failure_code === 'PROVIDER_TIMEOUT' || $payout->status === 'processing') {
            return $this->verifyPayoutStatusWithProvider($payout->id);
        }

        $destination = $payout->destination;
        if (! $destination) {
            return $this->markPayoutFailedAndRelease($payout, 'MISSING_DESTINATION', 'Payout destination not found.');
        }

        try {
            $provider = $this->providerResolver->resolvePayoutProvider($payout->provider);
        } catch (RuntimeException $e) {
            if (str_starts_with($e->getMessage(), 'PROVIDER_DISABLED:')) {
                return $this->markPayoutFailedAndRelease(
                    $payout,
                    'PROVIDER_DISABLED',
                    substr($e->getMessage(), strlen('PROVIDER_DISABLED:'))
                );
            }
            throw $e;
        }

        DB::transaction(function () use ($payout) {
            $locked = PayoutTransaction::where('id', $payout->id)->lockForUpdate()->firstOrFail();
            if ($locked->status !== 'pending') {
                return;
            }
            $locked->status = 'processing';
            $locked->submitted_at = now();
            $locked->appendStatusHistory('processing', 'Submitting payout to '.$locked->provider);
            $locked->save();
        });

        try {
            $result = $provider->createPayout([
                'reference' => $payout->reference,
                'idempotency_key' => $payout->idempotency_key,
                'channel_code' => $payout->channel_code,
                'account_number' => $destination->account_number,
                'account_holder_name' => $payout->account_holder_name,
                'amount' => (int) $payout->net_amount,
                'description' => "City Courier Payout {$payout->reference}",
            ]);
        } catch (\Throwable $e) {
            $isTimeout = str_contains(strtolower($e->getMessage()), 'timed out')
                || str_contains(strtolower($e->getMessage()), 'timeout')
                || str_contains(strtolower($e->getMessage()), 'curl error 28');

            if ($isTimeout) {
                DB::transaction(function () use ($payout, $e) {
                    $locked = PayoutTransaction::where('id', $payout->id)->lockForUpdate()->firstOrFail();
                    $locked->status = 'processing';
                    $locked->failure_code = 'PROVIDER_TIMEOUT';
                    $locked->failure_reason = $e->getMessage();
                    $locked->appendStatusHistory('processing', 'Provider timeout; queued for status verification before retry.');
                    $locked->save();
                });

                $this->dispatchStatusCheckSafely(
                    $payout->id,
                    (int) config('payment_wallet.courier_payout.timeout_recheck_minutes', 10)
                );

                return $payout->fresh();
            }

            $payout->retry_count = (int) $payout->retry_count + 1;
            $payout->save();

            return $this->markPayoutFailedAndRelease($payout, 'PROVIDER_ERROR', $e->getMessage());
        }

        $payout->provider_reference = $result['provider_reference'] ?? $payout->provider_reference;
        $payout->metadata = array_merge($payout->metadata ?? [], [
            'provider_response' => $result['raw_payload'] ?? [],
            'raw_status' => $result['raw_status'] ?? strtoupper((string) ($result['status'] ?? 'PROCESSING')),
            'requires_action' => (bool) ($result['requires_action'] ?? false),
            'estimated_arrival_time' => $result['estimated_arrival_time'] ?? null,
        ]);
        $payout->save();

        $providerStatus = strtolower((string) ($result['status'] ?? 'processing'));

        if ($providerStatus === 'completed') {
            return $this->markPayoutSucceeded($payout, $payout->provider_reference);
        }

        if ($providerStatus === 'reversed') {
            return $this->markPayoutReversed(
                $payout,
                (string) ($result['failure_code'] ?? 'PAYOUT_REVERSED'),
                (string) ($result['failure_reason'] ?? 'Payout dibatalkan / reversed oleh penyedia pembayaran.')
            );
        }

        if ($providerStatus === 'failed') {
            return $this->markPayoutFailedAndRelease(
                $payout,
                (string) ($result['failure_code'] ?? 'PROVIDER_REJECTED'),
                (string) ($result['failure_reason'] ?? 'Payout ditolak oleh penyedia pembayaran.')
            );
        }

        // Still processing (e.g. ACCEPTED, PENDING, REQUIRES_ACTION, or SIM_TIMEOUT)
        $rawStatus = (string) ($result['raw_status'] ?? strtoupper($providerStatus));
        $requiresAction = (bool) ($result['requires_action'] ?? false);
        if (! empty($result['failure_code']) || $requiresAction) {
            $payout->failure_code = (string) ($result['failure_code'] ?? 'REQUIRES_ACTION');
            $payout->failure_reason = (string) ($result['failure_reason'] ?? 'Payout membutuhkan tindakan lanjutan di Xendit.');
        }
        $payout->appendStatusHistory(
            'processing',
            $requiresAction
                ? "Provider status {$rawStatus}: membutuhkan tindakan lanjutan"
                : "Submitted to {$payout->provider} ({$rawStatus}), awaiting confirmation"
        );
        $payout->save();
        $this->dispatchStatusCheckSafely($payout->id, 5);

        return $payout->fresh();
    }

    public function verifyPayoutStatusWithProvider(int $payoutId): PayoutTransaction
    {
        $payout = PayoutTransaction::findOrFail($payoutId);
        if (in_array($payout->status, ['completed', 'failed', 'reversed'], true)) {
            return $payout;
        }

        // Jika transaksi masih pending dan belum pernah dikirim ke provider,
        // jalankan pengiriman awal agar tidak macet tanpa provider_reference.
        if ($payout->status === 'pending' && $payout->provider_reference === null) {
            return $this->processPayoutTransaction($payout->id);
        }

        $provider = $this->providerResolver->resolveWebhookPayoutProvider($payout->provider);
        $inquiry = $provider->getPayoutStatus((string) ($payout->provider_reference ?? ''), $payout->reference);

        $status = strtolower((string) ($inquiry['status'] ?? 'unknown'));
        if ($status === 'completed') {
            return $this->markPayoutSucceeded($payout, $inquiry['provider_reference'] ?: $payout->provider_reference);
        }
        if ($status === 'reversed') {
            return $this->markPayoutReversed(
                $payout,
                (string) ($inquiry['failure_code'] ?? 'PAYOUT_REVERSED'),
                (string) ($inquiry['failure_reason'] ?? 'Verified reversed by provider status check.')
            );
        }
        if ($status === 'failed') {
            return $this->markPayoutFailedAndRelease(
                $payout,
                (string) ($inquiry['failure_code'] ?? 'PAYOUT_FAILED'),
                (string) ($inquiry['failure_reason'] ?? 'Verified failed by provider status check.')
            );
        }

        if ($status === 'processing') {
            $payout->provider_reference = ($inquiry['provider_reference'] ?? '') ?: $payout->provider_reference;
            $payout->metadata = array_merge($payout->metadata ?? [], [
                'raw_status' => $inquiry['raw_status'] ?? 'PROCESSING',
                'requires_action' => (bool) ($inquiry['requires_action'] ?? false),
                'estimated_arrival_time' => $inquiry['estimated_arrival_time'] ?? ($payout->metadata['estimated_arrival_time'] ?? null),
            ]);
            if (! empty($inquiry['requires_action'])) {
                $payout->failure_code = (string) ($inquiry['failure_code'] ?? 'REQUIRES_ACTION');
                $payout->failure_reason = (string) ($inquiry['failure_reason'] ?? 'Payout membutuhkan tindakan lanjutan di Xendit.');
            }
            $payout->save();
        }

        return $payout->fresh();
    }

    public function markPayoutSucceeded(PayoutTransaction $payout, ?string $providerReference = null): PayoutTransaction
    {
        return DB::transaction(function () use ($payout, $providerReference) {
            $locked = PayoutTransaction::where('id', $payout->id)->lockForUpdate()->firstOrFail();
            if ($locked->status === 'completed') {
                return $locked;
            }

            if ($providerReference) {
                $locked->provider_reference = $providerReference;
            }
            $now = now();
            $locked->status = 'completed';
            $locked->completed_at = $now;
            $locked->failure_code = null;
            $locked->failure_reason = null;
            $locked->metadata = array_merge($locked->metadata ?? [], [
                'raw_status' => 'SUCCEEDED',
                'requires_action' => false,
            ]);
            $locked->appendStatusHistory('completed', 'Payout completed');
            $locked->save();

            $wallet = $locked->wallet()->firstOrFail();

            $this->walletManager->confirmReservedPayout(
                $wallet,
                (int) $locked->amount,
                (int) $locked->fee,
                $locked->reference.'-SETTLE',
                'po-settle-'.$locked->id,
                "Payout berhasil ke {$locked->channel_code} ({$locked->account_number_masked})",
                PayoutTransaction::class,
                $locked->id,
                $locked->mode,
                ['payout_id' => $locked->id, 'provider_reference' => $locked->provider_reference]
            );

            if ($locked->courier_id) {
                CourierEarning::where('payout_transaction_id', $locked->id)
                    ->where('status', 'reserved')
                    ->update([
                        'status' => 'paid',
                        'paid_at' => $now,
                    ]);
            }

            $this->walletManager->writeAuditLog(
                $locked->user_id,
                'system',
                $wallet->id,
                'payout_completed',
                PayoutTransaction::class,
                $locked->id,
                ['status' => 'processing'],
                ['status' => 'completed', 'amount' => (int) $locked->amount, 'provider_reference' => $locked->provider_reference]
            );

            return $locked->fresh();
        });
    }

    public function markPayoutFailedAndRelease(
        PayoutTransaction $payout,
        string $failureCode,
        string $failureReason
    ): PayoutTransaction {
        return DB::transaction(function () use ($payout, $failureCode, $failureReason) {
            $locked = PayoutTransaction::where('id', $payout->id)->lockForUpdate()->firstOrFail();
            if (in_array($locked->status, ['completed', 'failed', 'reversed'], true)) {
                return $locked;
            }

            $locked->status = 'failed';
            $locked->failure_code = $failureCode;
            $locked->failure_reason = $failureReason;
            $locked->failed_at = now();
            $locked->appendStatusHistory('failed', $failureReason);
            $locked->save();

            $wallet = $locked->wallet()->firstOrFail();

            $this->walletManager->releaseReservedPayout(
                $wallet,
                (int) $locked->amount,
                $locked->reference.'-RELEASE',
                'po-release-'.$locked->id,
                "Dana payout dikembalikan (gagal: {$failureReason})",
                PayoutTransaction::class,
                $locked->id,
                $locked->mode,
                ['payout_id' => $locked->id, 'failure_code' => $failureCode]
            );

            if ($locked->courier_id) {
                CourierEarning::where('payout_transaction_id', $locked->id)
                    ->where('status', 'reserved')
                    ->update([
                        'status' => 'available',
                        'payout_transaction_id' => null,
                    ]);
            }

            $this->walletManager->writeAuditLog(
                $locked->user_id,
                'system',
                $wallet->id,
                'payout_failed_released',
                PayoutTransaction::class,
                $locked->id,
                ['status' => 'processing'],
                ['status' => 'failed', 'failure_code' => $failureCode, 'released_amount' => (int) $locked->amount]
            );

            return $locked->fresh();
        });
    }

    public function markPayoutReversed(
        PayoutTransaction $payout,
        string $failureCode,
        string $failureReason
    ): PayoutTransaction {
        return DB::transaction(function () use ($payout, $failureCode, $failureReason) {
            $locked = PayoutTransaction::where('id', $payout->id)->lockForUpdate()->firstOrFail();
            if (in_array($locked->status, ['failed', 'reversed'], true)) {
                return $locked;
            }

            $previousStatus = $locked->status;
            $locked->status = 'reversed';
            $locked->failure_code = $failureCode;
            $locked->failure_reason = $failureReason;
            $locked->failed_at = now();
            $locked->metadata = array_merge($locked->metadata ?? [], [
                'raw_status' => 'REVERSED',
                'requires_action' => false,
            ]);
            $locked->appendStatusHistory('reversed', $failureReason);
            $locked->save();

            $wallet = $locked->wallet()->firstOrFail();

            if ($previousStatus === 'completed') {
                $this->walletManager->creditAvailable(
                    $wallet,
                    (int) $locked->net_amount,
                    \App\Modules\Ledger\Models\WalletLedgerEntry::ACCOUNT_SYSTEM_PAYOUT_CLEARING,
                    'payout_reversal',
                    $locked->reference.'-REVERSAL',
                    'po-reversal-'.$locked->id,
                    "Pengembalian dana payout reversed ({$failureReason})",
                    PayoutTransaction::class,
                    $locked->id,
                    $locked->mode,
                    ['payout_id' => $locked->id, 'failure_code' => $failureCode]
                );
            } else {
                $this->walletManager->releaseReservedPayout(
                    $wallet,
                    (int) $locked->amount,
                    $locked->reference.'-RELEASE',
                    'po-release-'.$locked->id,
                    "Dana payout dikembalikan (reversed: {$failureReason})",
                    PayoutTransaction::class,
                    $locked->id,
                    $locked->mode,
                    ['payout_id' => $locked->id, 'failure_code' => $failureCode]
                );
            }

            if ($locked->courier_id) {
                CourierEarning::where('payout_transaction_id', $locked->id)
                    ->whereIn('status', ['reserved', 'paid'])
                    ->update([
                        'status' => 'available',
                        'payout_transaction_id' => null,
                        'paid_at' => null,
                    ]);
            }

            $this->walletManager->writeAuditLog(
                $locked->user_id,
                'system',
                $wallet->id,
                'payout_reversed_released',
                PayoutTransaction::class,
                $locked->id,
                ['status' => $previousStatus],
                ['status' => 'reversed', 'failure_code' => $failureCode, 'released_amount' => (int) $locked->amount]
            );

            return $locked->fresh();
        });
    }

    public function syncPendingPayoutsForCourier(int $courierId, int $limit = 10, bool $respectCooldown = true): int
    {
        return $this->syncPendingPayoutsQuery(
            PayoutTransaction::where('courier_id', $courierId),
            $limit,
            $respectCooldown
        );
    }

    public function syncPendingPayoutsForCustomer(int $userId, int $limit = 10, bool $respectCooldown = true): int
    {
        return $this->syncPendingPayoutsQuery(
            PayoutTransaction::where('user_id', $userId)->where('owner_type', 'customer'),
            $limit,
            $respectCooldown
        );
    }

    public function syncAllPendingPayouts(int $limit = 50, bool $respectCooldown = false): int
    {
        return $this->syncPendingPayoutsQuery(
            PayoutTransaction::query(),
            $limit,
            $respectCooldown
        );
    }

    private function syncPendingPayoutsQuery(Builder $query, int $limit, bool $respectCooldown): int
    {
        if (! Schema::hasTable('payout_transactions')) {
            return 0;
        }

        $pending = $query
            ->whereIn('status', ['pending', 'processing'])
            ->where('provider', '!=', 'mock')
            ->orderByDesc('id')
            ->limit(max(1, $limit))
            ->get();

        $synced = 0;
        foreach ($pending as $payout) {
            if ($respectCooldown) {
                try {
                    if (! Cache::add("payout_sync_cooldown:{$payout->id}", 1, 5)) {
                        continue;
                    }
                } catch (\Throwable) {
                    // Proceed safely if cache store is unavailable
                }
            }

            try {
                $updated = $this->verifyPayoutStatusWithProvider($payout->id);
                if ($updated->status !== $payout->status) {
                    $synced++;
                }
            } catch (\Throwable $e) {
                Log::warning('Auto payout status sync skipped due to provider error.', [
                    'payout_id' => $payout->id,
                    'reference' => $payout->reference,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        return $synced;
    }

    private function dispatchStatusCheckSafely(int $payoutId, int $delayMinutes): void
    {
        try {
            PayoutStatusCheckJob::dispatch($payoutId)->delay(now()->addMinutes(max(1, $delayMinutes)));
        } catch (\Throwable $e) {
            Log::warning('Payout status check job dispatch skipped cleanly.', [
                'payout_id' => $payoutId,
                'error' => $e->getMessage(),
            ]);
        }
    }
}
