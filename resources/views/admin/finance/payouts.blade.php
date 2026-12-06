@extends('layouts.admin')

@section('title', 'Monitor Real-Time Courier Payouts')

@section('content')
@include('admin.finance._nav', ['mode' => $mode ?? null])

<div class="mb-4 rounded-xl border border-emerald-200 bg-emerald-50/70 p-4 text-xs text-emerald-950">
    <div class="flex flex-wrap items-center justify-between gap-2">
        <div>
            <strong class="text-sm font-semibold">Pencairan Real-Time Otomatis (Xendit Disbursement)</strong>
            <div class="mt-0.5 text-emerald-800">
                Penarikan saldo kurir langsung dikirim otomatis ke <strong>{{ strtoupper($activeProvider ?? 'xendit') }}</strong>
                dan diselesaikan real-time via Webhook / Rekonsiliasi Terjadwal tanpa perlu verifikasi manual admin.
            </div>
        </div>
        @if (($stuckCount ?? 0) > 0)
            <span class="badge badge-amber">{{ $stuckCount }} transaksi perlu rekonsiliasi</span>
        @endif
    </div>
</div>

<div class="rounded-xl border border-slate-200 bg-white p-4 shadow-sm">
    <div class="mb-4 flex flex-wrap items-center justify-between gap-3">
        <div>
            <h2 class="text-sm font-semibold text-slate-900">Monitor Penarikan &amp; Payout Kurir</h2>
            <p class="text-xs text-slate-500">
                Auto-Scheduler: <strong>{{ $autoEnabled ? 'AKTIF' : 'NONAKTIF' }}</strong>
                &bull; Minimum Payout: <strong>Rp {{ number_format($minPayout, 0, ',', '.') }}</strong>
            </p>
        </div>
        <div class="flex flex-wrap items-center gap-2">
            <form method="GET" class="flex items-center gap-2">
                <select name="status" class="form-select w-auto">
                    <option value="all">Semua Status</option>
                    @foreach (['pending', 'processing', 'completed', 'failed', 'reversed'] as $st)
                        <option value="{{ $st }}" @selected($status === $st)>{{ strtoupper($st) }}</option>
                    @endforeach
                </select>
                <button type="submit" class="rounded-lg bg-primary-600 px-3 py-1.5 text-sm font-medium text-white hover:bg-primary-700">Filter</button>
            </form>
            <form method="POST" action="{{ route('admin.finance.payouts.run-auto') }}">
                @csrf
                <button type="submit" class="btn btn-sm btn-secondary" title="Opsi manual scheduler untuk pelepasan pendapatan & auto-payout">
                    Jalankan Scheduler Sekarang
                </button>
            </form>
        </div>
    </div>

    <div class="table-wrap">
        <table class="data-table">
            <thead>
                <tr>
                    <th>Reference &amp; Xendit ID</th>
                    <th>Kurir</th>
                    <th>Tujuan</th>
                    <th class="text-right">Nominal &amp; Biaya</th>
                    <th>Waktu</th>
                    <th>Status Xendit</th>
                    <th>Pemrosesan Otomatis</th>
                </tr>
            </thead>
            <tbody>
                @forelse ($payouts as $p)
                    <tr>
                        <td>
                            <div class="cell-mono font-medium">{{ $p->reference }}</div>
                            <div class="cell-mono text-[11px] text-slate-500">
                                Xendit: {{ $p->provider_reference ?: 'Menunggu ID' }}
                            </div>
                            <div class="text-[10px] uppercase text-slate-400">
                                {{ $p->provider }} &bull; {{ $p->mode }}
                            </div>
                        </td>
                        <td class="cell-primary">{{ $p->courier?->user?->name ?? $p->user?->name ?? '#'.$p->user_id }}</td>
                        <td>
                            <div>{{ $p->channel_code }} &bull; {{ $p->account_number_masked }}</div>
                            <div class="text-[11px] text-slate-500">{{ $p->account_holder_name }}</div>
                        </td>
                        <td class="text-right tabular-nums">
                            <div class="font-semibold text-slate-900">Net Rp {{ number_format($p->net_amount, 0, ',', '.') }}</div>
                            <div class="text-[11px] text-slate-500">
                                Bruto Rp {{ number_format($p->amount, 0, ',', '.') }}
                                @if ($p->fee > 0)
                                    &bull; Fee Rp {{ number_format($p->fee, 0, ',', '.') }}
                                @endif
                            </div>
                        </td>
                        <td class="text-xs text-slate-600 tabular-nums">
                            <div>Ajuan: {{ ($p->submitted_at ?? $p->created_at)?->format('d/m/Y H:i') ?? '-' }}</div>
                            @if ($p->completed_at)
                                <div class="text-emerald-700">Selesai: {{ $p->completed_at->format('d/m/Y H:i') }}</div>
                            @elseif ($p->failed_at)
                                <div class="text-red-600">Gagal: {{ $p->failed_at->format('d/m/Y H:i') }}</div>
                            @else
                                <div class="text-amber-700">Selesai: -</div>
                            @endif
                        </td>
                        <td>
                            @php
                                $stBadge = match ($p->status) {
                                    'completed' => 'badge-green',
                                    'failed' => 'badge-red',
                                    'reversed' => 'badge-indigo',
                                    default => 'badge-amber',
                                };
                                $rawStatus = $p->metadata['raw_status'] ?? null;
                            @endphp
                            <span class="badge {{ $stBadge }}">
                                <span class="badge-dot"></span>{{ strtoupper($p->status) }}
                            </span>
                            @if ($rawStatus && strtoupper((string) $rawStatus) !== strtoupper($p->status))
                                <div class="text-[10px] text-slate-500 mt-0.5">Xendit: {{ strtoupper((string) $rawStatus) }}</div>
                            @endif
                            @if ($p->failure_reason)
                                <div class="text-[10px] text-red-500 mt-0.5 max-w-[220px]">{{ $p->failure_reason }}</div>
                            @endif
                        </td>
                        <td>
                            @if ($p->status === 'completed')
                                <span class="text-xs font-medium text-emerald-700">Selesai Otomatis</span>
                            @elseif (in_array($p->status, ['failed', 'reversed'], true))
                                <span class="text-xs font-medium text-slate-600">Saldo Dikembalikan</span>
                            @elseif ($p->needsAdminAttention())
                                <div class="text-[10px] font-medium text-amber-700 mb-1">
                                    {{ $p->requiresAction() ? 'Butuh Tindakan Xendit' : 'Melebihi SLA / Timeout' }}
                                </div>
                                <form method="POST" action="{{ route('admin.finance.payouts.verify', $p) }}">
                                    @csrf
                                    <button type="submit" class="btn btn-sm btn-secondary" title="Rekonsiliasi status langsung ke Xendit karena webhook tertunda atau timeout">
                                        Rekonsiliasi Status
                                    </button>
                                </form>
                            @else
                                <span class="text-xs text-amber-700">Diproses Otomatis (Webhook)</span>
                            @endif
                        </td>
                    </tr>
                @empty
                @endforelse
            </tbody>
        </table>
        @if ($payouts->isEmpty())
            <div class="empty-state">
                <span class="cc-icon">send_money</span>
                <div class="empty-title">Belum ada transaksi payout kurir</div>
                <div class="empty-text">Penarikan real-time dan payout otomatis kurir akan muncul di sini.</div>
            </div>
        @endif
    </div>
    <div class="mt-4">{{ $payouts->links() }}</div>
</div>
@endsection
