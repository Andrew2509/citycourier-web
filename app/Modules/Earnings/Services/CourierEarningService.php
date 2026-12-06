<?php

namespace App\Modules\Earnings\Services;

use App\Models\Courier;
use App\Models\Order;
use App\Models\Setting;
use App\Models\WalletTransaction;
use App\Modules\Earnings\Models\CourierEarning;
use App\Modules\Ledger\Models\WalletLedgerEntry;
use App\Modules\Payment\Providers\ProviderResolver;
use App\Modules\Wallet\Services\WalletLedgerManager;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

class CourierEarningService
{
    public function __construct(
        private readonly WalletLedgerManager $walletManager,
        private readonly ProviderResolver $providerResolver
    ) {}

    public function commissionRatePercent(): float
    {
        $configured = (float) config('payment_wallet.courier_earnings.default_commission_rate_percent', 10.0);
        if (Schema::hasTable('settings')) {
            $val = Setting::get('courier_commission_rate_percent');
            if ($val !== null && $val !== '') {
                return max(0.0, min(90.0, (float) $val));
            }
        }

        return $configured;
    }

    public function settlementWaitingMinutes(): int
    {
        $configured = (int) config('payment_wallet.courier_earnings.settlement_waiting_minutes', 1440);
        if (Schema::hasTable('settings')) {
            $val = Setting::get('courier_settlement_waiting_minutes');
            if ($val !== null && $val !== '') {
                return max(0, (int) $val);
            }
        }

        return $configured;
    }

    /**
     * Automatically calculate and record courier earning upon verified delivery.
     */
    public function recordDeliveredOrderEarning(int $orderId): ?CourierEarning
    {
        return DB::transaction(function () use ($orderId) {
            $existing = CourierEarning::where('order_id', $orderId)->lockForUpdate()->first();
            if ($existing) {
                return $existing;
            }

            $order = Order::with(['courier', 'shipment'])->where('id', $orderId)->lockForUpdate()->first();
            if (! $order || $order->status !== 'delivered' || ! $order->courier_id || ! $order->courier) {
                return null;
            }

            $grossAmount = (int) round((float) $order->price);
            if ($grossAmount <= 0 && $order->shipment) {
                $grossAmount = (int) round((float) ($order->shipment->shipping_cost ?: $order->shipment->total_cost));
            }
            if ($grossAmount <= 0) {
                return null;
            }

            $commissionRate = $this->commissionRatePercent();
            $commissionAmount = (int) round($grossAmount * ($commissionRate / 100.0));
            $netAmount = max(0, $grossAmount - $commissionAmount);
            if ($netAmount <= 0) {
                return null;
            }

            $wallet = $this->walletManager->getOrCreateCourierWallet($order->courier);
            $mode = $this->providerResolver->currentMode();
            $earnedAt = $order->delivered_at
                ? Carbon::parse($order->delivered_at)
                : ($order->updated_at ? Carbon::parse($order->updated_at) : now());
            $waitingMinutes = $this->settlementWaitingMinutes();
            $availableAt = $earnedAt->copy()->addMinutes($waitingMinutes);
            $reference = 'ERN-ORD-'.$order->id.'-'.strtoupper(substr(md5((string) $order->id), 0, 4));

            $earning = CourierEarning::create([
                'reference' => $reference,
                'courier_id' => $order->courier_id,
                'wallet_id' => $wallet->id,
                'order_id' => $order->id,
                'shipment_id' => $order->shipment?->id ?? (Schema::hasColumn('orders', 'shipment_id') ? $order->shipment_id : null),
                'gross_amount' => $grossAmount,
                'commission_rate' => $commissionRate,
                'commission_amount' => $commissionAmount,
                'net_amount' => $netAmount,
                'status' => 'pending',
                'mode' => $mode,
                'earned_at' => $earnedAt,
                'available_at' => $availableAt,
                'metadata' => [
                    'order_number' => $order->order_number,
                    'waiting_minutes' => $waitingMinutes,
                ],
            ]);

            $this->walletManager->creditPendingEarning(
                $wallet,
                $grossAmount,
                $commissionAmount,
                $netAmount,
                $reference,
                'earning-pending-order-'.$order->id,
                "Pendapatan order #".($order->order_number ?: $order->id)." (masa tunggu settlement)",
                CourierEarning::class,
                $earning->id,
                $mode,
                [
                    'order_id' => $order->id,
                    'gross_amount' => $grossAmount,
                    'commission_amount' => $commissionAmount,
                    'commission_rate' => $commissionRate,
                ]
            );

            $this->walletManager->writeAuditLog(
                $order->courier->user_id,
                'system',
                $wallet->id,
                'courier_earning_recorded',
                CourierEarning::class,
                $earning->id,
                null,
                [
                    'order_id' => $order->id,
                    'gross' => $grossAmount,
                    'commission' => $commissionAmount,
                    'net' => $netAmount,
                    'available_at' => $availableAt->toIso8601String(),
                ]
            );

            if ($waitingMinutes === 0) {
                return $this->releaseSingleEarning($earning);
            }

            return $earning->fresh();
        });
    }

    public function releaseSingleEarning(CourierEarning $earning): CourierEarning
    {
        return DB::transaction(function () use ($earning) {
            $locked = CourierEarning::where('id', $earning->id)->lockForUpdate()->firstOrFail();
            if ($locked->status !== 'pending') {
                return $locked;
            }

            $wallet = $locked->wallet()->firstOrFail();

            $this->walletManager->releasePendingToAvailable(
                $wallet,
                (int) $locked->net_amount,
                $locked->reference.'-AVAIL',
                'earning-release-'.$locked->id,
                "Pendapatan order #{$locked->order_id} siap dicairkan",
                CourierEarning::class,
                $locked->id,
                $locked->mode,
                ['courier_earning_id' => $locked->id, 'order_id' => $locked->order_id]
            );

            $locked->status = 'available';
            $locked->released_at = now();
            $locked->save();

            return $locked->fresh();
        });
    }

    /**
     * Release all pending earnings whose settlement waiting period has elapsed.
     */
    public function releaseMatureEarnings(): int
    {
        return $this->releaseMatureEarningsQuery(null);
    }

    public function releaseMatureEarningsForCourier(int $courierId): int
    {
        return $this->releaseMatureEarningsQuery($courierId);
    }

    /**
     * Synchronize delivered courier orders missing from courier_earnings / ledger
     * (e.g. orders completed before queue worker or v1 ledger ran) and release mature ones.
     */
    public function syncDeliveredOrdersForCourier(Courier $courier): int
    {
        if (
            ! Schema::hasTable('orders')
            || ! Schema::hasTable('courier_earnings')
            || ! Schema::hasTable('wallet_balances')
            || ! Schema::hasTable('wallet_ledger_entries')
        ) {
            return 0;
        }

        $runSync = function () use ($courier): int {
            $wallet = $this->walletManager->getOrCreateCourierWallet($courier);
            $openingEntry = Schema::hasColumn('wallet_ledger_entries', 'journal_reference')
                ? WalletLedgerEntry::where('journal_reference', 'OPENING-WALLET-'.$wallet->id)->first()
                : null;
            $openingCutoff = $openingEntry?->created_at;

            $existingOrderIds = CourierEarning::where('courier_id', $courier->id)
                ->pluck('order_id')
                ->map(fn ($id) => (int) $id)
                ->all();

            $legacyTxOrderIds = [];
            if (Schema::hasTable('wallet_transactions') && Schema::hasColumn('wallet_transactions', 'order_id')) {
                $legacyTxOrderIds = WalletTransaction::where('wallet_id', $wallet->id)
                    ->where('type', 'earning')
                    ->whereNotNull('order_id')
                    ->pluck('order_id')
                    ->map(fn ($id) => (int) $id)
                    ->all();
            }

            $skipOrderIds = array_flip(array_merge($existingOrderIds, $legacyTxOrderIds));
            $deliveredOrders = Order::where('courier_id', $courier->id)
                ->where('status', 'delivered')
                ->orderBy('id')
                ->get();

            $syncedCount = 0;
            foreach ($deliveredOrders as $order) {
                if (isset($skipOrderIds[(int) $order->id])) {
                    continue;
                }

                $orderTime = $order->delivered_at ?? $order->updated_at ?? $order->created_at;
                if ($openingCutoff !== null && $orderTime !== null && Carbon::parse($orderTime)->lte($openingCutoff)) {
                    continue;
                }

                try {
                    if ($this->recordDeliveredOrderEarning((int) $order->id) !== null) {
                        $syncedCount++;
                    }
                } catch (\Throwable $e) {
                    Log::warning('[CourierEarningService] Skip syncing delivered order', [
                        'courier_id' => $courier->id,
                        'order_id' => $order->id,
                        'error' => $e->getMessage(),
                    ]);
                }
            }

            $this->releaseMatureEarningsForCourier($courier->id);

            return $syncedCount;
        };

        try {
            return (int) Cache::lock('courier-earning-sync-'.$courier->id, 10)->block(3, $runSync);
        } catch (\Throwable) {
            return $runSync();
        }
    }

    private function releaseMatureEarningsQuery(?int $courierId): int
    {
        $query = CourierEarning::where('status', 'pending')
            ->where(function ($q) {
                $q->whereNull('available_at')->orWhere('available_at', '<=', now());
            });

        if ($courierId !== null) {
            $query->where('courier_id', $courierId);
        }

        $matureIds = $query->pluck('id');

        $releasedCount = 0;
        foreach ($matureIds as $id) {
            try {
                $earning = CourierEarning::find($id);
                if ($earning && $earning->status === 'pending') {
                    $this->releaseSingleEarning($earning);
                    $releasedCount++;
                }
            } catch (\Throwable $e) {
                Log::warning('[CourierEarningService] Failed releasing pending earning', [
                    'earning_id' => $id,
                    'courier_id' => $courierId,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        return $releasedCount;
    }

    public function getCourierEarningsSummary(Courier $courier): array
    {
        $pending = (int) CourierEarning::where('courier_id', $courier->id)
            ->where('status', 'pending')
            ->sum('net_amount');

        $available = (int) CourierEarning::where('courier_id', $courier->id)
            ->where('status', 'available')
            ->sum('net_amount');

        $reserved = (int) CourierEarning::where('courier_id', $courier->id)
            ->where('status', 'reserved')
            ->sum('net_amount');

        $paid = (int) CourierEarning::where('courier_id', $courier->id)
            ->where('status', 'paid')
            ->sum('net_amount');

        $totalGross = (int) CourierEarning::where('courier_id', $courier->id)->sum('gross_amount');
        $totalCommission = (int) CourierEarning::where('courier_id', $courier->id)->sum('commission_amount');

        return [
            'pending_earnings' => $pending,
            'available_earnings' => $available,
            'reserved_earnings' => $reserved,
            'paid_earnings' => $paid,
            'total_gross_earnings' => $totalGross,
            'total_commission_deducted' => $totalCommission,
            'commission_rate_percent' => $this->commissionRatePercent(),
            'settlement_waiting_minutes' => $this->settlementWaitingMinutes(),
        ];
    }

    /**
     * Laporan pendapatan komprehensif untuk kurir dengan filter periode (Asia/Jakarta),
     * grafik aktual, pemisahan pendapatan kotor/komisi/bersih, statistik pesanan,
     * saldo wallet (tersedia vs diproses penarikan vs menunggu settlement),
     * serta riwayat pendapatan dan riwayat penarikan.
     */
    public function getCourierEarningsReport(
        Courier $courier,
        string $period = 'month',
        ?string $startDate = null,
        ?string $endDate = null
    ): array {
        $tz = 'Asia/Jakarta';
        $now = Carbon::now($tz);

        // Sinkronisasi pesanan delivered ke courier_earnings bila tabel tersedia
        $this->syncDeliveredOrdersForCourier($courier);

        // Tentukan rentang periode yang dipilih
        $normalizedPeriod = in_array($period, ['today', 'week', 'month', 'year', 'custom'], true)
            ? $period
            : 'month';

        if ($normalizedPeriod === 'today') {
            $rangeStart = $now->copy()->startOfDay();
            $rangeEnd = $now->copy()->endOfDay();
            $prevStart = $now->copy()->subDay()->startOfDay();
            $prevEnd = $now->copy()->subDay()->endOfDay();
            $comparisonLabel = 'dari kemarin';
            $periodLabel = 'Hari Ini ('.$now->format('d M Y').')';
        } elseif ($normalizedPeriod === 'week') {
            $rangeStart = $now->copy()->startOfWeek(Carbon::MONDAY)->startOfDay();
            $rangeEnd = $now->copy()->endOfWeek(Carbon::SUNDAY)->endOfDay();
            $prevStart = $rangeStart->copy()->subWeek()->startOfDay();
            $prevEnd = $rangeEnd->copy()->subWeek()->endOfDay();
            $comparisonLabel = 'dari minggu lalu';
            $periodLabel = 'Minggu Ini ('.$rangeStart->format('d M').' - '.$rangeEnd->format('d M Y').')';
        } elseif ($normalizedPeriod === 'year') {
            $rangeStart = $now->copy()->startOfYear()->startOfDay();
            $rangeEnd = $now->copy()->endOfYear()->endOfDay();
            $prevStart = $now->copy()->subYear()->startOfYear()->startOfDay();
            $prevEnd = $now->copy()->subYear()->endOfYear()->endOfDay();
            $comparisonLabel = 'dari tahun lalu';
            $periodLabel = 'Tahun Ini ('.$now->format('Y').')';
        } elseif ($normalizedPeriod === 'custom' && $startDate && $endDate) {
            try {
                $parsedStart = Carbon::parse($startDate, $tz)->startOfDay();
                $parsedEnd = Carbon::parse($endDate, $tz)->endOfDay();
                if ($parsedEnd->lt($parsedStart)) {
                    [$parsedStart, $parsedEnd] = [$parsedEnd->copy()->startOfDay(), $parsedStart->copy()->endOfDay()];
                }
                // Batasi rentang custom maksimal 366 hari agar query & grafik tetap efisien
                if ($parsedStart->diffInDays($parsedEnd) > 366) {
                    $parsedStart = $parsedEnd->copy()->subDays(366)->startOfDay();
                }
                $rangeStart = $parsedStart;
                $rangeEnd = $parsedEnd;
                $spanDays = max(1, (int) $rangeStart->diffInDays($rangeEnd) + 1);
                $prevStart = $rangeStart->copy()->subDays($spanDays)->startOfDay();
                $prevEnd = $rangeStart->copy()->subSecond();
                $comparisonLabel = 'dari periode sebelumnya';
                $periodLabel = $rangeStart->toDateString() === $rangeEnd->toDateString()
                    ? $rangeStart->format('d M Y')
                    : $rangeStart->format('d M Y').' - '.$rangeEnd->format('d M Y');
            } catch (\Throwable) {
                $normalizedPeriod = 'month';
                $rangeStart = $now->copy()->startOfMonth()->startOfDay();
                $rangeEnd = $now->copy()->endOfMonth()->endOfDay();
                $prevStart = $now->copy()->subMonthNoOverflow()->startOfMonth()->startOfDay();
                $prevEnd = $now->copy()->subMonthNoOverflow()->endOfMonth()->endOfDay();
                $comparisonLabel = 'dari bulan lalu';
                $periodLabel = 'Bulan Ini ('.$now->format('M Y').')';
            }
        } else {
            $normalizedPeriod = 'month';
            $rangeStart = $now->copy()->startOfMonth()->startOfDay();
            $rangeEnd = $now->copy()->endOfMonth()->endOfDay();
            $prevStart = $now->copy()->subMonthNoOverflow()->startOfMonth()->startOfDay();
            $prevEnd = $now->copy()->subMonthNoOverflow()->endOfMonth()->endOfDay();
            $comparisonLabel = 'dari bulan lalu';
            $periodLabel = 'Bulan Ini ('.$now->format('M Y').')';
        }

        // Kumpulkan seluruh entri pendapatan valid (unik per order_id, pesanan dibatalkan TIDAK dihitung)
        $recordsByOrderId = [];
        $commissionRate = $this->commissionRatePercent();

        if (Schema::hasTable('courier_earnings')) {
            $earningRows = CourierEarning::with(['order', 'shipment'])
                ->where('courier_id', $courier->id)
                ->orderByDesc('earned_at')
                ->orderByDesc('id')
                ->get();

            foreach ($earningRows as $row) {
                if ($row->order && strtolower((string) $row->order->status) !== 'delivered') {
                    continue;
                }
                $key = $row->order_id ? 'order-'.$row->order_id : 'earning-'.$row->id;
                if (isset($recordsByOrderId[$key])) {
                    continue;
                }

                $earnedAt = $row->earned_at
                    ? Carbon::parse($row->earned_at)->timezone($tz)
                    : ($row->order?->delivered_at
                        ? Carbon::parse($row->order->delivered_at)->timezone($tz)
                        : ($row->created_at ? Carbon::parse($row->created_at)->timezone($tz) : $now->copy()));

                $senderName = $row->shipment?->sender_name
                    ?: ($row->order?->pickup_contact_name ?: $row->order?->customer_name);
                $receiverName = $row->shipment?->receiver_name ?: $row->order?->receiver_name;
                $pickupAddress = $row->order?->pickup_address ?: $row->shipment?->sender_address;
                $deliveryAddress = $row->order?->delivery_address ?: $row->shipment?->receiver_address;

                $recordsByOrderId[$key] = [
                    'id' => $row->id,
                    'order_id' => $row->order_id,
                    'shipment_id' => $row->shipment_id,
                    'reference' => $row->reference,
                    'order_number' => $row->order?->order_number ?? ($row->metadata['order_number'] ?? ('#'.$row->order_id)),
                    'tracking_number' => $row->shipment?->tracking_number ?? $row->order?->tracking_number ?? $row->order?->order_number,
                    'sender_name' => $senderName ?: null,
                    'receiver_name' => $receiverName ?: null,
                    'pickup_address' => $pickupAddress ?: null,
                    'delivery_address' => $deliveryAddress ?: null,
                    'payment_method' => $row->shipment?->payment_method,
                    'gross_amount' => (int) $row->gross_amount,
                    'commission_rate' => (float) $row->commission_rate,
                    'commission_amount' => (int) $row->commission_amount,
                    'net_amount' => (int) $row->net_amount,
                    'status' => (string) $row->status,
                    'earned_at' => $earnedAt,
                    'available_at' => $row->available_at ? Carbon::parse($row->available_at)->timezone($tz) : null,
                ];
            }
        }

        // Sertakan pesanan delivered lama yang belum ada di courier_earnings tanpa duplikasi
        if (Schema::hasTable('orders')) {
            $deliveredOrders = Order::with('shipment')
                ->where('courier_id', $courier->id)
                ->where('status', 'delivered')
                ->orderByDesc('delivered_at')
                ->orderByDesc('id')
                ->get();

            foreach ($deliveredOrders as $order) {
                $key = 'order-'.$order->id;
                if (isset($recordsByOrderId[$key])) {
                    continue;
                }

                $gross = (int) round((float) $order->price);
                if ($gross <= 0 && $order->shipment) {
                    $gross = (int) round((float) ($order->shipment->shipping_cost ?: $order->shipment->total_cost));
                }
                $commission = (int) round($gross * ($commissionRate / 100.0));
                $net = max(0, $gross - $commission);
                $earnedAt = $order->delivered_at
                    ? Carbon::parse($order->delivered_at)->timezone($tz)
                    : ($order->updated_at ? Carbon::parse($order->updated_at)->timezone($tz) : $now->copy());

                $recordsByOrderId[$key] = [
                    'id' => null,
                    'order_id' => $order->id,
                    'shipment_id' => $order->shipment?->id,
                    'reference' => 'ORD-'.$order->id,
                    'order_number' => $order->order_number,
                    'tracking_number' => $order->tracking_number,
                    'sender_name' => ($order->shipment?->sender_name ?: ($order->pickup_contact_name ?: $order->customer_name)) ?: null,
                    'receiver_name' => ($order->shipment?->receiver_name ?: $order->receiver_name) ?: null,
                    'pickup_address' => ($order->pickup_address ?: $order->shipment?->sender_address) ?: null,
                    'delivery_address' => ($order->delivery_address ?: $order->shipment?->receiver_address) ?: null,
                    'payment_method' => $order->shipment?->payment_method,
                    'gross_amount' => $gross,
                    'commission_rate' => $commissionRate,
                    'commission_amount' => $commission,
                    'net_amount' => $net,
                    'status' => 'available',
                    'earned_at' => $earnedAt,
                    'available_at' => $earnedAt,
                ];
            }
        }

        $allRecords = array_values($recordsByOrderId);
        usort($allRecords, fn ($a, $b) => $b['earned_at']->getTimestamp() <=> $a['earned_at']->getTimestamp());

        $todayStart = $now->copy()->startOfDay();
        $todayEnd = $now->copy()->endOfDay();
        $weekStart = $now->copy()->startOfWeek(Carbon::MONDAY)->startOfDay();
        $weekEnd = $now->copy()->endOfWeek(Carbon::SUNDAY)->endOfDay();
        $monthStart = $now->copy()->startOfMonth()->startOfDay();
        $monthEnd = $now->copy()->endOfMonth()->endOfDay();
        $yearStart = $now->copy()->startOfYear()->startOfDay();
        $yearEnd = $now->copy()->endOfYear()->endOfDay();

        $totalGross = 0;
        $totalCommission = 0;
        $totalNet = 0;
        $todayEarnings = 0;
        $weekEarnings = 0;
        $monthEarnings = 0;
        $yearEarnings = 0;
        $todayOrdersCount = 0;
        $completedOrdersCount = count($allRecords);
        $earningOrdersCount = 0;

        $periodGross = 0;
        $periodCommission = 0;
        $periodNet = 0;
        $periodCompletedCount = 0;
        $periodEarningCount = 0;
        $prevPeriodNet = 0;
        $prevPeriodOrdersCount = 0;
        $periodRecords = [];
        $calendarDays = [];
        $monthlyMap = [];
        $monthNamesId = [
            1 => 'Januari', 2 => 'Februari', 3 => 'Maret', 4 => 'April',
            5 => 'Mei', 6 => 'Juni', 7 => 'Juli', 8 => 'Agustus',
            9 => 'September', 10 => 'Oktober', 11 => 'November', 12 => 'Desember',
        ];

        foreach ($allRecords as $rec) {
            $dt = $rec['earned_at'];
            $gross = $rec['gross_amount'];
            $comm = $rec['commission_amount'];
            $net = $rec['net_amount'];

            $totalGross += $gross;
            $totalCommission += $comm;
            $totalNet += $net;
            if ($net > 0) {
                $earningOrdersCount++;
            }

            if ($dt->between($todayStart, $todayEnd)) {
                $todayEarnings += $net;
                $todayOrdersCount++;
            }
            if ($dt->between($weekStart, $weekEnd)) {
                $weekEarnings += $net;
            }
            if ($dt->between($monthStart, $monthEnd)) {
                $monthEarnings += $net;
            }
            if ($dt->between($yearStart, $yearEnd)) {
                $yearEarnings += $net;
            }

            $dayKey = $dt->toDateString();
            if (!isset($calendarDays[$dayKey])) {
                $calendarDays[$dayKey] = [
                    'date' => $dayKey,
                    'net_amount' => 0,
                    'gross_amount' => 0,
                    'orders_count' => 0,
                ];
            }
            $calendarDays[$dayKey]['net_amount'] += $net;
            $calendarDays[$dayKey]['gross_amount'] += $gross;
            $calendarDays[$dayKey]['orders_count']++;

            $monthKey = $dt->format('Y-m');
            if (!isset($monthlyMap[$monthKey])) {
                $monthlyMap[$monthKey] = [
                    'month_key' => $monthKey,
                    'label' => ($monthNamesId[(int) $dt->month] ?? $dt->format('M')).' '.$dt->year,
                    'net_amount' => 0,
                    'gross_amount' => 0,
                    'orders_count' => 0,
                ];
            }
            $monthlyMap[$monthKey]['net_amount'] += $net;
            $monthlyMap[$monthKey]['gross_amount'] += $gross;
            $monthlyMap[$monthKey]['orders_count']++;

            if ($dt->between($prevStart, $prevEnd)) {
                $prevPeriodNet += $net;
                $prevPeriodOrdersCount++;
            }

            if ($dt->between($rangeStart, $rangeEnd)) {
                $periodGross += $gross;
                $periodCommission += $comm;
                $periodNet += $net;
                $periodCompletedCount++;
                if ($net > 0) {
                    $periodEarningCount++;
                }
                $periodRecords[] = $rec;
            }
        }

        krsort($monthlyMap);
        $monthlyBreakdown = array_values($monthlyMap);
        $comparisonPercent = $prevPeriodNet > 0
            ? round((($periodNet - $prevPeriodNet) / $prevPeriodNet) * 100, 1)
            : null;

        // Bangun data grafik berdasarkan periode aktual
        $chart = $this->buildEarningsChartSeries($normalizedPeriod, $rangeStart, $rangeEnd, $periodRecords);
        $hasChartData = collect($chart)->contains(fn ($pt) => $pt['net_amount'] > 0 || $pt['orders_count'] > 0);

        // Kumpulkan riwayat penarikan (v1 payout_transactions + legacy withdrawals tanpa duplikasi)
        $withdrawalsAll = $this->collectCourierWithdrawals($courier->id, $tz);
        $withdrawalsInPeriod = array_values(array_filter(
            $withdrawalsAll,
            fn ($w) => $w['created_at_carbon']->between($rangeStart, $rangeEnd)
        ));

        $totalWithdrawn = 0;
        $processingWithdrawalAmount = 0;
        foreach ($withdrawalsAll as $w) {
            if (in_array($w['status'], ['completed', 'success'], true)) {
                $totalWithdrawn += $w['amount'];
            } elseif (in_array($w['status'], ['pending', 'approved', 'processing'], true)) {
                $processingWithdrawalAmount += $w['amount'];
            }
        }

        // Saldo wallet terpisah dari total pendapatan
        $availableBalance = 0;
        $pendingSettlementBalance = 0;
        if (Schema::hasTable('wallets')) {
            $wallet = \App\Models\Wallet::where('courier_id', $courier->id)->first();
            if ($wallet) {
                $balanceRec = Schema::hasTable('wallet_balances') ? $wallet->balanceRecord : null;
                $availableBalance = (int) ($balanceRec?->available_balance ?? round((float) $wallet->available_balance));
                $pendingSettlementBalance = (int) ($balanceRec?->pending_balance ?? round((float) $wallet->pending_balance));
                $reservedInWallet = (int) ($balanceRec?->reserved_balance ?? ($wallet->reserved_balance ?? 0));
                if ($reservedInWallet > $processingWithdrawalAmount) {
                    $processingWithdrawalAmount = $reservedInWallet;
                }
            }
        }

        // Jika pending settlement di courier_earnings tersedia, gunakan yang akurat
        if (Schema::hasTable('courier_earnings')) {
            $pendingEarningSum = (int) CourierEarning::where('courier_id', $courier->id)
                ->where('status', 'pending')
                ->sum('net_amount');
            if ($pendingEarningSum > 0 && $pendingSettlementBalance === 0) {
                $pendingSettlementBalance = $pendingEarningSum;
            }
        }

        $earningsHistory = array_map(fn ($r) => [
            'id' => $r['id'],
            'order_id' => $r['order_id'],
            'shipment_id' => $r['shipment_id'],
            'reference' => $r['reference'],
            'order_number' => $r['order_number'],
            'tracking_number' => $r['tracking_number'],
            'sender_name' => $r['sender_name'],
            'receiver_name' => $r['receiver_name'],
            'pickup_address' => $r['pickup_address'],
            'delivery_address' => $r['delivery_address'],
            'payment_method' => $r['payment_method'],
            'gross_amount' => $r['gross_amount'],
            'commission_rate' => $r['commission_rate'],
            'commission_amount' => $r['commission_amount'],
            'net_amount' => $r['net_amount'],
            'status' => $r['status'],
            'status_label' => match ($r['status']) {
                'pending' => 'Menunggu Settlement',
                'available' => 'Siap Dicairkan',
                'reserved' => 'Dalam Proses Payout',
                'paid' => 'Sudah Dicairkan',
                default => ucfirst((string) $r['status']),
            },
            'earned_at' => $r['earned_at']->toIso8601String(),
        ], array_slice($periodRecords, 0, 100));

        $withdrawalsHistory = array_map(function ($w) {
            unset($w['created_at_carbon']);

            return $w;
        }, array_slice($withdrawalsInPeriod, 0, 50));

        return [
            'timezone' => $tz,
            'period' => [
                'type' => $normalizedPeriod,
                'label' => $periodLabel,
                'start_date' => $rangeStart->toDateString(),
                'end_date' => $rangeEnd->toDateString(),
            ],
            'summary' => [
                'total_net_earnings' => $totalNet,
                'total_gross_earnings' => $totalGross,
                'total_commission' => $totalCommission,
                'commission_rate_percent' => $commissionRate,
                'today_earnings' => $todayEarnings,
                'week_earnings' => $weekEarnings,
                'month_earnings' => $monthEarnings,
                'year_earnings' => $yearEarnings,
                'today_orders_count' => $todayOrdersCount,
                'completed_orders_count' => $completedOrdersCount,
                'earning_orders_count' => $earningOrdersCount,
                'period_net_earnings' => $periodNet,
                'period_gross_earnings' => $periodGross,
                'period_commission' => $periodCommission,
                'period_completed_orders_count' => $periodCompletedCount,
                'period_earning_orders_count' => $periodEarningCount,
                'previous_period_net_earnings' => $prevPeriodNet,
                'previous_period_orders_count' => $prevPeriodOrdersCount,
                'comparison_percent' => $comparisonPercent,
                'comparison_label' => $comparisonLabel,
            ],
            'wallet' => [
                'available_balance' => $availableBalance,
                'pending_settlement_balance' => $pendingSettlementBalance,
                'processing_withdrawal_balance' => $processingWithdrawalAmount,
                'total_withdrawn' => $totalWithdrawn,
            ],
            'has_chart_data' => $hasChartData,
            'chart' => $chart,
            'calendar_days' => $calendarDays,
            'monthly_breakdown' => $monthlyBreakdown,
            'earnings_history' => $earningsHistory,
            'withdrawals_history' => $withdrawalsHistory,
        ];
    }

    /**
     * @param  array<int, array<string, mixed>>  $records
     * @return array<int, array<string, mixed>>
     */
    private function buildEarningsChartSeries(
        string $period,
        Carbon $rangeStart,
        Carbon $rangeEnd,
        array $records
    ): array {
        $buckets = [];

        if ($period === 'today') {
            for ($hour = 0; $hour <= 23; $hour++) {
                $hStr = str_pad((string) $hour, 2, '0', STR_PAD_LEFT);
                $buckets[$hStr] = [
                    'date_key' => $rangeStart->toDateString().' '.$hStr.':00',
                    'label' => $hStr.':00',
                    'gross_amount' => 0,
                    'commission_amount' => 0,
                    'net_amount' => 0,
                    'orders_count' => 0,
                ];
            }
            foreach ($records as $rec) {
                $hStr = str_pad((string) $rec['earned_at']->hour, 2, '0', STR_PAD_LEFT);
                if (isset($buckets[$hStr])) {
                    $buckets[$hStr]['gross_amount'] += $rec['gross_amount'];
                    $buckets[$hStr]['commission_amount'] += $rec['commission_amount'];
                    $buckets[$hStr]['net_amount'] += $rec['net_amount'];
                    $buckets[$hStr]['orders_count']++;
                }
            }

            return array_values($buckets);
        }

        if ($period === 'week') {
            $dayNames = [1 => 'Sen', 2 => 'Sel', 3 => 'Rab', 4 => 'Kam', 5 => 'Jum', 6 => 'Sab', 7 => 'Min'];
            $cursor = $rangeStart->copy();
            while ($cursor->lte($rangeEnd)) {
                $key = $cursor->toDateString();
                $buckets[$key] = [
                    'date_key' => $key,
                    'label' => $dayNames[$cursor->dayOfWeekIso] ?? $cursor->format('D'),
                    'gross_amount' => 0,
                    'commission_amount' => 0,
                    'net_amount' => 0,
                    'orders_count' => 0,
                ];
                $cursor->addDay();
            }
            foreach ($records as $rec) {
                $key = $rec['earned_at']->toDateString();
                if (isset($buckets[$key])) {
                    $buckets[$key]['gross_amount'] += $rec['gross_amount'];
                    $buckets[$key]['commission_amount'] += $rec['commission_amount'];
                    $buckets[$key]['net_amount'] += $rec['net_amount'];
                    $buckets[$key]['orders_count']++;
                }
            }

            return array_values($buckets);
        }

        if ($period === 'month') {
            $cursor = $rangeStart->copy();
            while ($cursor->lte($rangeEnd)) {
                $key = $cursor->toDateString();
                $buckets[$key] = [
                    'date_key' => $key,
                    'label' => (string) $cursor->day,
                    'gross_amount' => 0,
                    'commission_amount' => 0,
                    'net_amount' => 0,
                    'orders_count' => 0,
                ];
                $cursor->addDay();
            }
            foreach ($records as $rec) {
                $key = $rec['earned_at']->toDateString();
                if (isset($buckets[$key])) {
                    $buckets[$key]['gross_amount'] += $rec['gross_amount'];
                    $buckets[$key]['commission_amount'] += $rec['commission_amount'];
                    $buckets[$key]['net_amount'] += $rec['net_amount'];
                    $buckets[$key]['orders_count']++;
                }
            }

            return array_values($buckets);
        }

        if ($period === 'year') {
            $monthShort = [
                1 => 'Jan', 2 => 'Feb', 3 => 'Mar', 4 => 'Apr',
                5 => 'Mei', 6 => 'Jun', 7 => 'Jul', 8 => 'Agu',
                9 => 'Sep', 10 => 'Okt', 11 => 'Nov', 12 => 'Des',
            ];
            for ($m = 1; $m <= 12; $m++) {
                $mKey = $rangeStart->year.'-'.str_pad((string) $m, 2, '0', STR_PAD_LEFT);
                $buckets[$mKey] = [
                    'date_key' => $mKey,
                    'label' => $monthShort[$m] ?? (string) $m,
                    'gross_amount' => 0,
                    'commission_amount' => 0,
                    'net_amount' => 0,
                    'orders_count' => 0,
                ];
            }
            foreach ($records as $rec) {
                $mKey = $rec['earned_at']->format('Y-m');
                if (isset($buckets[$mKey])) {
                    $buckets[$mKey]['gross_amount'] += $rec['gross_amount'];
                    $buckets[$mKey]['commission_amount'] += $rec['commission_amount'];
                    $buckets[$mKey]['net_amount'] += $rec['net_amount'];
                    $buckets[$mKey]['orders_count']++;
                }
            }

            return array_values($buckets);
        }

        $totalDays = (int) $rangeStart->diffInDays($rangeEnd) + 1;
        if ($totalDays === 1) {
            for ($hour = 0; $hour <= 23; $hour++) {
                $hStr = str_pad((string) $hour, 2, '0', STR_PAD_LEFT);
                $buckets[$hStr] = [
                    'date_key' => $rangeStart->toDateString().' '.$hStr.':00',
                    'label' => $hStr.':00',
                    'gross_amount' => 0,
                    'commission_amount' => 0,
                    'net_amount' => 0,
                    'orders_count' => 0,
                ];
            }
            foreach ($records as $rec) {
                $hStr = str_pad((string) $rec['earned_at']->hour, 2, '0', STR_PAD_LEFT);
                if (isset($buckets[$hStr])) {
                    $buckets[$hStr]['gross_amount'] += $rec['gross_amount'];
                    $buckets[$hStr]['commission_amount'] += $rec['commission_amount'];
                    $buckets[$hStr]['net_amount'] += $rec['net_amount'];
                    $buckets[$hStr]['orders_count']++;
                }
            }

            return array_values($buckets);
        }

        if ($period === 'custom' && $totalDays <= 31) {
            $cursor = $rangeStart->copy();
            while ($cursor->lte($rangeEnd)) {
                $key = $cursor->toDateString();
                $buckets[$key] = [
                    'date_key' => $key,
                    'label' => $cursor->format('d/m'),
                    'gross_amount' => 0,
                    'commission_amount' => 0,
                    'net_amount' => 0,
                    'orders_count' => 0,
                ];
                $cursor->addDay();
            }
            foreach ($records as $rec) {
                $key = $rec['earned_at']->toDateString();
                if (isset($buckets[$key])) {
                    $buckets[$key]['gross_amount'] += $rec['gross_amount'];
                    $buckets[$key]['commission_amount'] += $rec['commission_amount'];
                    $buckets[$key]['net_amount'] += $rec['net_amount'];
                    $buckets[$key]['orders_count']++;
                }
            }

            return array_values($buckets);
        }

        // Bulanan atau custom > 14 hari: kelompokkan per minggu (7 hari)
        $weekNum = 1;
        $cursor = $rangeStart->copy();
        $weekRanges = [];
        while ($cursor->lte($rangeEnd)) {
            $wStart = $cursor->copy()->startOfDay();
            $wEnd = $cursor->copy()->addDays(6)->endOfDay();
            if ($wEnd->gt($rangeEnd)) {
                $wEnd = $rangeEnd->copy()->endOfDay();
            }
            $key = 'W'.$weekNum;
            $weekRanges[$key] = [$wStart, $wEnd];
            $buckets[$key] = [
                'date_key' => $wStart->toDateString().'..'.$wEnd->toDateString(),
                'label' => 'Mgg '.$weekNum,
                'gross_amount' => 0,
                'commission_amount' => 0,
                'net_amount' => 0,
                'orders_count' => 0,
            ];
            $cursor->addDays(7);
            $weekNum++;
        }

        foreach ($records as $rec) {
            foreach ($weekRanges as $key => [$wStart, $wEnd]) {
                if ($rec['earned_at']->between($wStart, $wEnd)) {
                    $buckets[$key]['gross_amount'] += $rec['gross_amount'];
                    $buckets[$key]['commission_amount'] += $rec['commission_amount'];
                    $buckets[$key]['net_amount'] += $rec['net_amount'];
                    $buckets[$key]['orders_count']++;
                    break;
                }
            }
        }

        return array_values($buckets);
    }

    /**
     * Kumpulkan riwayat penarikan saldo kurir dari payout_transactions (v1) dan withdrawals (legacy)
     * tanpa duplikasi.
     *
     * @return array<int, array<string, mixed>>
     */
    private function collectCourierWithdrawals(int $courierId, string $tz): array
    {
        $items = [];
        $linkedLegacyIds = [];

        if (Schema::hasTable('payout_transactions')) {
            $payouts = \App\Modules\Payout\Models\PayoutTransaction::where('courier_id', $courierId)
                ->orderByDesc('created_at')
                ->orderByDesc('id')
                ->get();

            foreach ($payouts as $p) {
                if ($p->legacy_withdrawal_id) {
                    $linkedLegacyIds[(int) $p->legacy_withdrawal_id] = true;
                }
                $createdAt = $p->created_at
                    ? Carbon::parse($p->created_at)->timezone($tz)
                    : Carbon::now($tz);
                $status = strtolower((string) $p->status);
                $items[] = [
                    'id' => $p->id,
                    'source' => 'v1',
                    'reference' => $p->reference,
                    'channel' => trim(($p->channel_name ?: $p->channel_code) ?: 'Transfer'),
                    'account_masked' => $p->account_number_masked,
                    'amount' => (int) $p->amount,
                    'fee' => (int) $p->fee,
                    'net_amount' => (int) $p->net_amount,
                    'status' => $status,
                    'status_label' => $this->withdrawalStatusLabel($status),
                    'failure_reason' => $p->failure_reason,
                    'created_at' => $createdAt->toIso8601String(),
                    'created_at_carbon' => $createdAt,
                ];
            }
        }

        if (Schema::hasTable('withdrawals')) {
            $legacy = \App\Models\Withdrawal::where('courier_id', $courierId)
                ->orderByDesc('created_at')
                ->orderByDesc('id')
                ->get();

            foreach ($legacy as $w) {
                if (isset($linkedLegacyIds[(int) $w->id])) {
                    continue;
                }
                $createdAt = $w->created_at
                    ? Carbon::parse($w->created_at)->timezone($tz)
                    : Carbon::now($tz);
                $status = strtolower((string) $w->status);
                $items[] = [
                    'id' => $w->id,
                    'source' => 'legacy',
                    'reference' => $w->reference ?: ('WD-'.$w->id),
                    'channel' => strtoupper((string) ($w->bank_name ?: $w->provider ?: 'DANA')),
                    'account_masked' => $w->account_number,
                    'amount' => (int) round((float) $w->amount),
                    'fee' => (int) round((float) ($w->fee ?? 0)),
                    'net_amount' => (int) round((float) ($w->net_amount ?? $w->amount)),
                    'status' => $status,
                    'status_label' => $this->withdrawalStatusLabel($status),
                    'failure_reason' => $w->failure_reason,
                    'created_at' => $createdAt->toIso8601String(),
                    'created_at_carbon' => $createdAt,
                ];
            }
        }

        usort($items, fn ($a, $b) => $b['created_at_carbon']->getTimestamp() <=> $a['created_at_carbon']->getTimestamp());

        return $items;
    }

    private function withdrawalStatusLabel(string $status): string
    {
        return match ($status) {
            'completed', 'success' => 'Berhasil',
            'processing' => 'Diproses',
            'approved' => 'Disetujui',
            'pending' => 'Menunggu',
            'failed', 'reversed' => 'Gagal',
            'rejected' => 'Ditolak',
            'cancelled' => 'Dibatalkan',
            default => ucfirst($status),
        };
    }
}
