<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\AccountSecurityLog;
use App\Models\WalletTransaction;
use App\Modules\Payment\Providers\ProviderResolver;
use App\Modules\Payout\Models\PayoutTransaction;
use App\Modules\Payout\Services\PayoutService;
use App\Modules\Wallet\Services\WalletLedgerManager;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

class CustomerWalletController extends Controller
{
    public function __construct(
        private readonly WalletLedgerManager $walletManager,
        private readonly ProviderResolver $providerResolver,
        private readonly ?PayoutService $payoutService = null
    ) {}

    private function safeSyncPendingPayouts(int $userId, int $limit = 10, bool $respectCooldown = true): void
    {
        try {
            ($this->payoutService ?? app(PayoutService::class))->syncPendingPayoutsForCustomer(
                $userId,
                $limit,
                $respectCooldown
            );
        } catch (\Throwable $e) {
            Log::warning('Customer wallet payout sync skipped.', [
                'user_id' => $userId,
                'error' => $e->getMessage(),
            ]);
        }
    }

    public function show(Request $request): JsonResponse
    {
        $user = $request->user();
        $this->safeSyncPendingPayouts($user->id);
        $wallet = $this->walletManager->getOrCreateCustomerWallet($user);
        $balance = $wallet->balanceRecord;
        $mode = $this->providerResolver->currentMode();
        $activeTopupProvider = $this->providerResolver->safePaymentProviderCode();
        $topupProviderEnabled = ! $this->providerResolver->isPaymentProviderDisabled();
        $payoutProviderEnabled = ! $this->providerResolver->isPayoutProviderDisabled();
        $withdrawalEnabled = $this->providerResolver->isCustomerWithdrawalEnabled() && $payoutProviderEnabled;
        $withdrawalBlockedReason = ! $this->providerResolver->isCustomerWithdrawalEnabled()
            ? 'Penarikan dana wallet pelanggan dinonaktifkan di production hingga persetujuan regulasi dan penyedia pembayaran.'
            : (! $payoutProviderEnabled
                ? 'Gateway pencairan sedang dinonaktifkan oleh Admin.'
                : null);

        $available = (int) ($balance?->available_balance ?? round((float) $wallet->available_balance));
        $reserved = (int) ($balance?->reserved_balance ?? ($wallet->reserved_balance ?? 0));
        $pending = (int) ($balance?->pending_balance ?? round((float) $wallet->pending_balance));
        $totalWithdrawn = Schema::hasTable('payout_transactions')
            ? (int) PayoutTransaction::where('user_id', $user->id)
                ->where('owner_type', 'customer')
                ->where('status', 'completed')
                ->sum('amount')
            : 0;

        return response()->json([
            'success' => true,
            'message' => 'Wallet pelanggan berhasil dimuat.',
            'data' => [
                'wallet_id' => $wallet->id,
                'wallet_type' => 'customer',
                'currency' => $wallet->currency ?: 'IDR',
                'status' => $wallet->status,
                'is_frozen' => $wallet->isFrozen(),
                'freeze_reason' => $wallet->freeze_reason,
                'frozen_at' => $wallet->frozen_at ? Carbon::parse($wallet->frozen_at)->toIso8601String() : null,
                'available_balance' => $available,
                'pending_balance' => $pending,
                'reserved_balance' => $reserved,
                'total_balance' => $available + $reserved,
                'total_withdrawn' => $totalWithdrawn,
                'total_credited' => (int) ($balance?->total_credited ?? 0),
                'total_debited' => (int) ($balance?->total_debited ?? 0),
                'mode' => $mode,
                'is_sandbox_or_demo' => $mode !== 'production',
                'active_payment_provider' => $activeTopupProvider,
                'topup_provider_enabled' => $topupProviderEnabled,
                'security' => [
                    'has_transaction_pin' => $user->hasTransactionPin(),
                    'biometric_enabled' => (bool) ($user->getAttribute('biometric_enabled') ?? false),
                    'requires_otp_for_destination_change' => (bool) config('payment_wallet.customer_destination_require_otp', false),
                ],
                'withdrawal_policy' => [
                    'enabled' => $withdrawalEnabled,
                    'provider_enabled' => $payoutProviderEnabled,
                    'blocked_reason' => $withdrawalBlockedReason,
                    'min_amount_idr' => (int) config('payment_wallet.customer_withdrawal_min_amount_idr', 10000),
                    'max_amount_idr' => (int) config('payment_wallet.customer_withdrawal_max_amount_idr', 5000000),
                    'fee_idr' => (int) config('payment_wallet.customer_withdrawal_fee_idr', 0),
                ],
                'topup_policy' => [
                    'min_amount_idr' => (int) config('payment_wallet.topup.min_amount_idr', 10000),
                    'max_amount_idr' => (int) config('payment_wallet.topup.max_amount_idr', 10000000),
                ],
            ],
        ]);
    }

    public function transactions(Request $request): JsonResponse
    {
        $user = $request->user();
        $this->safeSyncPendingPayouts($user->id);
        $wallet = $this->walletManager->getOrCreateCustomerWallet($user);

        $page = max(1, (int) $request->integer('page', 1));
        $perPage = min(50, max(1, (int) $request->integer('per_page', 15)));
        $type = strtolower(trim($request->string('type')->toString()));
        $status = strtolower(trim($request->string('status')->toString()));

        $query = WalletTransaction::where('wallet_id', $wallet->id)
            ->orderByDesc('id');

        if ($type !== '' && $type !== 'all') {
            if ($type === 'withdrawal') {
                $query->whereIn('type', ['withdrawal', 'payout', 'payout_reversal']);
            } elseif (in_array($type, ['order_payment', 'payment'], true)) {
                $query->whereIn('type', ['order_payment', 'payment']);
            } else {
                $query->where('type', $type);
            }
        }
        if ($status !== '' && $status !== 'all') {
            $query->where('status', $status);
        }

        $paginator = $query->paginate($perPage, ['*'], 'page', $page);

        $items = collect($paginator->items())->map(fn (WalletTransaction $tx) => [
            'id' => $tx->id,
            'type' => $tx->type,
            'direction' => $tx->direction ?? ((float) $tx->amount >= 0 ? 'credit' : 'debit'),
            'amount' => $tx->amount_idr !== null ? (int) $tx->amount_idr : abs((int) round((float) $tx->amount)),
            'signed_amount' => (int) round((float) $tx->amount),
            'balance_after' => $tx->balance_after !== null ? (int) $tx->balance_after : null,
            'status' => $tx->status ?: 'completed',
            'reference_id' => $tx->reference ?? $tx->reference_id,
            'description' => (string) ($tx->description ?? ''),
            'mode' => $tx->mode ?? 'sandbox',
            'metadata' => is_array($tx->metadata) ? $tx->metadata : [],
            'created_at' => $tx->created_at?->toIso8601String(),
        ])->values();

        return response()->json([
            'success' => true,
            'message' => 'Riwayat transaksi wallet berhasil dimuat.',
            'data' => [
                'items' => $items,
                'pagination' => [
                    'current_page' => $paginator->currentPage(),
                    'last_page' => $paginator->lastPage(),
                    'per_page' => $paginator->perPage(),
                    'total' => $paginator->total(),
                ],
            ],
        ]);
    }

    public function transactionDetail(Request $request, int $id): JsonResponse
    {
        $user = $request->user();
        $this->safeSyncPendingPayouts($user->id, 10, false);
        $wallet = $this->walletManager->getOrCreateCustomerWallet($user);

        $tx = WalletTransaction::where('wallet_id', $wallet->id)->findOrFail($id);

        return response()->json([
            'success' => true,
            'message' => 'Detail transaksi ditemukan.',
            'data' => [
                'id' => $tx->id,
                'wallet_id' => $tx->wallet_id,
                'type' => $tx->type,
                'direction' => $tx->direction ?? ((float) $tx->amount >= 0 ? 'credit' : 'debit'),
                'amount' => (int) ($tx->amount_idr ?? abs((int) round((float) $tx->amount))),
                'balance_after' => $tx->balance_after !== null ? (int) $tx->balance_after : null,
                'status' => $tx->status,
                'reference_id' => $tx->reference ?? $tx->reference_id,
                'idempotency_key' => $tx->idempotency_key,
                'description' => $tx->description,
                'mode' => $tx->mode ?? 'sandbox',
                'metadata' => $tx->metadata ?? [],
                'created_at' => $tx->created_at?->toIso8601String(),
            ],
        ]);
    }

    public function notifications(Request $request): JsonResponse
    {
        $user = $request->user();
        $this->safeSyncPendingPayouts($user->id);

        $items = collect();

        if (Schema::hasTable('payout_transactions')) {
            $payouts = PayoutTransaction::where('user_id', $user->id)
                ->where('owner_type', 'customer')
                ->orderByDesc('id')
                ->limit(25)
                ->get();

            foreach ($payouts as $p) {
                $amountFmt = 'Rp '.number_format((int) $p->net_amount, 0, ',', '.');
                [$title, $message, $level] = match ($p->status) {
                    'completed' => [
                        'Penarikan Berhasil Dikirim',
                        "Dana {$amountFmt} telah dikirim ke {$p->channel_code} ({$p->account_number_masked}).",
                        'success',
                    ],
                    'failed', 'reversed' => [
                        'Penarikan Gagal — Saldo Dikembalikan',
                        "Penarikan {$amountFmt} ke {$p->channel_code} gagal".($p->failure_reason ? ": {$p->failure_reason}" : '.').' Saldo tersedia telah dikembalikan.',
                        'error',
                    ],
                    'processing' => $p->requiresAction()
                        ? [
                            'Penarikan Membutuhkan Tindakan',
                            "Penarikan {$amountFmt} ke {$p->channel_code} menunggu tindakan lanjutan pada kanal pembayaran.",
                            'warning',
                        ]
                        : [
                            'Penarikan Sedang Diproses',
                            "Permintaan penarikan {$amountFmt} ke {$p->channel_code} ({$p->account_number_masked}) sedang diproses oleh Xendit.",
                            'info',
                        ],
                    default => [
                        'Permintaan Penarikan Diterima',
                        "Permintaan penarikan {$amountFmt} ke {$p->channel_code} ({$p->account_number_masked}) sedang disiapkan.",
                        'info',
                    ],
                };

                $eventAt = $p->completed_at ?? $p->failed_at ?? $p->submitted_at ?? $p->created_at;
                $items->push([
                    'id' => "cust-payout-{$p->id}-{$p->status}",
                    'payout_id' => $p->id,
                    'reference' => $p->reference,
                    'type' => 'withdrawal_'.$p->status,
                    'level' => $level,
                    'status' => $p->status,
                    'title' => $title,
                    'message' => $message,
                    'created_at' => $eventAt?->toIso8601String(),
                ]);
            }
        }

        if (Schema::hasTable('account_security_logs')) {
            $securityEvents = AccountSecurityLog::where('user_id', $user->id)
                ->whereIn('event_type', [
                    'payout_destination_added',
                    'payout_destination_updated',
                    'pin_locked',
                    'pin_changed',
                ])
                ->orderByDesc('id')
                ->limit(15)
                ->get();

            foreach ($securityEvents as $log) {
                $level = $log->status === 'alert' || $log->event_type === 'pin_locked' ? 'warning' : 'info';
                $items->push([
                    'id' => "sec-{$log->id}",
                    'payout_id' => null,
                    'reference' => null,
                    'type' => $log->event_type,
                    'level' => $level,
                    'status' => $log->status ?? 'info',
                    'title' => $log->title,
                    'message' => $log->description ?: $log->title,
                    'created_at' => $log->created_at?->toIso8601String(),
                ]);
            }
        }

        $sorted = $items
            ->sortByDesc(fn (array $item) => $item['created_at'] ?? '')
            ->values()
            ->take(30);

        return response()->json([
            'success' => true,
            'message' => 'Notifikasi wallet pelanggan berhasil dimuat.',
            'data' => [
                'items' => $sorted,
            ],
        ]);
    }
}
