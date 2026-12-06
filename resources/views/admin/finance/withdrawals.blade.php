@extends('layouts.admin')

@section('title', 'Monitor Customer Withdrawals')

@section('content')
@include('admin.finance._nav', ['mode' => $mode])

@if (! $withdrawalEnabled)
    <div class="mb-4 rounded-xl border border-amber-300 bg-amber-50 p-4 text-sm text-amber-900">
        <strong>Kebijakan Regulasi Aktif:</strong> Penarikan dana wallet pelanggan dinonaktifkan di mode production hingga struktur entitas hukum dan persetujuan penyedia pembayaran terpenuhi.
    </div>
@else
    <div class="mb-4 rounded-xl border border-emerald-200 bg-emerald-50/70 p-4 text-xs text-emerald-950">
        <div class="flex flex-wrap items-center justify-between gap-2">
            <div>
                <strong class="text-sm font-semibold">Penarikan Otomatis Real-Time Pelanggan (Xendit Disbursement)</strong>
                <div class="mt-0.5 text-emerald-800">
                    Permintaan penarikan Customer dikirim langsung otomatis ke <strong>{{ strtoupper($activeProvider ?? 'xendit') }}</strong>
                    dan diselesaikan oleh Webhook / Rekonsiliasi tanpa persetujuan manual Admin. Admin tidak diperkenankan memaksa status ke COMPLETED.
                </div>
            </div>
            @if (($stuckCount ?? 0) > 0)
                <span class="badge badge-amber">{{ $stuckCount }} transaksi perlu rekonsiliasi</span>
            @endif
        </div>
    </div>
@endif

<div class="rounded-xl border border-slate-200 bg-white p-4 shadow-sm">
    <div class="mb-4 flex flex-wrap items-center justify-between gap-3">
        <div>
            <h2 class="text-sm font-semibold text-slate-900">Riwayat Penarikan Dana Pelanggan</h2>
            <p class="text-xs text-slate-500">Audit real-time status Xendit, ID referensi, rincian biaya, waktu pencairan, dan penanganan kendala.</p>
        </div>
        <form method="GET" class="flex items-center gap-2">
            <select name="status" class="form-select w-auto">
                <option value="all">Semua Status</option>
                @foreach (['pending', 'processing', 'completed', 'failed', 'reversed'] as $st)
                    <option value="{{ $st }}" @selected(($status ?? 'all') === $st)>{{ strtoupper($st) }}</option>
                @endforeach
            </select>
            <button type="submit" class="rounded-lg bg-primary-600 px-3 py-1.5 text-sm font-medium text-white hover:bg-primary-700">Filter</button>
        </form>
    </div>
    <div class="table-wrap">
        <table class="data-table">
            <thead>
                <tr>
                    <th>Reference &amp; Xendit ID</th>
                    <th>Pelanggan</th>
                    <th>Tujuan</th>
                    <th class="text-right">Nominal &amp; Biaya</th>
                    <th>Waktu</th>
                    <th>Status Xendit</th>
                    <th>Pemrosesan Otomatis</th>
                </tr>
            </thead>
            <tbody>
                @forelse ($withdrawals as $w)
                    <tr>
                        <td>
                            <div class="cell-mono font-medium">{{ $w->reference }}</div>
                            <div class="cell-mono text-[11px] text-slate-500">
                                Xendit: {{ $w->provider_reference ?: 'Belum dikirim' }}
                            </div>
                            <div class="text-[10px] uppercase text-slate-400">
                                {{ $w->provider }} &bull; {{ $w->mode }}
                            </div>
                        </td>
                        <td class="cell-primary">{{ $w->user?->name ?? '#'.$w->user_id }}</td>
                        <td>
                            <div>{{ $w->channel_code }} &bull; {{ $w->account_number_masked }}</div>
                            <div class="text-[11px] text-slate-500">{{ $w->account_holder_name }}</div>
                        </td>
                        <td class="text-right tabular-nums">
                            <div class="font-semibold text-slate-900">Net Rp {{ number_format($w->net_amount, 0, ',', '.') }}</div>
                            <div class="text-[11px] text-slate-500">
                                Bruto Rp {{ number_format($w->amount, 0, ',', '.') }}
                                @if ($w->fee > 0)
                                    &bull; Fee Rp {{ number_format($w->fee, 0, ',', '.') }}
                                @endif
                            </div>
                        </td>
                        <td class="text-xs text-slate-600 tabular-nums">
                            <div>Ajuan: {{ ($w->submitted_at ?? $w->created_at)?->format('d/m/Y H:i') ?? '-' }}</div>
                            @if ($w->completed_at)
                                <div class="text-emerald-700">Selesai: {{ $w->completed_at->format('d/m/Y H:i') }}</div>
                            @elseif ($w->failed_at)
                                <div class="text-red-600">Gagal: {{ $w->failed_at->format('d/m/Y H:i') }}</div>
                            @else
                                <div class="text-amber-700">Selesai: -</div>
                            @endif
                        </td>
                        <td>
                            @php
                                $stBadge = match ($w->status) {
                                    'completed', 'success', 'paid', 'settled' => 'badge-green',
                                    'failed', 'rejected' => 'badge-red',
                                    'reversed' => 'badge-indigo',
                                    default => 'badge-amber',
                                };
                                $rawStatus = $w->metadata['raw_status'] ?? null;
                            @endphp
                            <span class="badge {{ $stBadge }}"><span class="badge-dot"></span>{{ strtoupper($w->status) }}</span>
                            @if ($rawStatus && strtoupper((string) $rawStatus) !== strtoupper($w->status))
                                <div class="text-[10px] text-slate-500 mt-0.5">Xendit: {{ strtoupper((string) $rawStatus) }}</div>
                            @endif
                            @if ($w->failure_reason)
                                <div class="text-[10px] text-red-500 mt-0.5 max-w-[220px]">{{ $w->failure_reason }}</div>
                            @endif
                        </td>
                        <td>
                            @if (in_array($w->status, ['completed', 'success', 'paid', 'settled'], true))
                                <span class="text-xs font-medium text-emerald-700">Selesai Otomatis</span>
                            @elseif (in_array($w->status, ['failed', 'rejected', 'reversed'], true))
                                <span class="text-xs font-medium text-slate-600">Saldo Dikembalikan</span>
                            @elseif ($w->needsAdminAttention())
                                <div class="text-[10px] font-medium text-amber-700 mb-1">
                                    {{ $w->requiresAction() ? 'Butuh Tindakan Xendit' : ($w->provider_reference ? 'Melebihi SLA / Timeout' : 'Pending Belum Terkirim') }}
                                </div>
                                <form method="POST" action="{{ route('admin.finance.payouts.verify', $w) }}">
                                    @csrf
                                    <button type="submit" class="btn btn-sm btn-secondary">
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
        @if ($withdrawals->isEmpty())
            <div class="empty-state">
                <span class="cc-icon">payments</span>
                <div class="empty-title">Belum ada permintaan withdrawal</div>
                <div class="empty-text">Penarikan dana pelanggan akan muncul di sini.</div>
            </div>
        @endif
    </div>
    <div class="mt-4">{{ $withdrawals->links() }}</div>
</div>
@endsection
