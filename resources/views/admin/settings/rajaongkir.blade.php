@extends('layouts.admin')

@section('title', 'Provider RajaOngkir')

@section('content')
<div class="space-y-5">
    {{-- Header Halaman --}}
    <div class="page-header">
        <div class="flex items-center gap-3">
            <a href="{{ route('admin.settings.providers') }}" class="back-link" title="Kembali ke Daftar Provider">
                <span class="cc-icon text-[18px]">arrow_back</span>
            </a>
            <div>
                <h1 class="page-title">Provider RajaOngkir</h1>
                <p class="page-subtitle">Kelola konfigurasi API referensi tarif ekspedisi nasional dan basis data kecamatan.</p>
            </div>
        </div>

        <div class="page-actions">
            <span class="badge {{ ($rajaongkir['provider'] ?? 'komerce') === 'komerce' ? 'badge-green' : 'badge-amber' }}">
                Provider: {{ ($rajaongkir['provider'] ?? 'komerce') === 'komerce' ? 'KOMERCE V2' : 'LEGACY (' . strtoupper($rajaongkir['account_type'] ?? 'STARTER') . ')' }}
            </span>
        </div>
    </div>

    <div class="grid grid-cols-1 lg:grid-cols-3 gap-5">
        {{-- Form Kredensial RajaOngkir (2 Kolom) --}}
        <div class="lg:col-span-2 card">
            <div class="card-header">
                <div class="card-title">Kredensial Akun RajaOngkir</div>
            </div>
            <div class="card-body">
                <div class="mb-4 rounded-md border border-amber-200 bg-amber-50 p-3 text-xs text-amber-900 leading-relaxed">
                    <strong>Info Migrasi RajaOngkir V2 (Komerce):</strong> Endpoint lama <code class="font-mono">api.rajaongkir.com</code> telah dinonaktifkan oleh RajaOngkir (menyebabkan <em>cURL error 28 timeout</em>). Pilih driver <strong>RajaOngkir Komerce (V2)</strong> dan gunakan API Key dari dashboard <code class="font-mono">collaborator.komerce.id</code> (<code class="font-mono">https://rajaongkir.komerce.id/api/v1</code>).
                </div>

                <form action="{{ route('admin.settings.rajaongkir.update') }}" method="POST" id="rajaongkirConfigForm" class="space-y-4">
                    @csrf

                    <div>
                        <label class="form-label" for="rajaongkir_api_key">API Key RajaOngkir <span class="text-red-500">*</span></label>
                        <input type="text"
                               name="rajaongkir_api_key"
                               id="rajaongkir_api_key"
                               value="{{ old('rajaongkir_api_key', $rajaongkir['api_key'] ?? '') }}"
                               required
                               placeholder="Masukkan API Key RajaOngkir / Komerce Anda..."
                               class="form-input font-mono text-xs">
                        <p class="form-help">Dapatkan API Key dari dashboard Komerce (RajaOngkir V2) Anda.</p>
                    </div>

                    <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                        <div>
                            <label class="form-label" for="rajaongkir_provider">Driver Provider <span class="text-red-500">*</span></label>
                            <select name="rajaongkir_provider" id="rajaongkir_provider" class="form-select">
                                <option value="komerce" {{ old('rajaongkir_provider', $rajaongkir['provider'] ?? 'komerce') === 'komerce' ? 'selected' : '' }}>RajaOngkir Komerce (V2 - Aktif &amp; Rekomendasi)</option>
                                <option value="rajaongkir" {{ old('rajaongkir_provider', $rajaongkir['provider'] ?? 'komerce') === 'rajaongkir' ? 'selected' : '' }}>RajaOngkir Legacy (api.rajaongkir.com - Deprecated)</option>
                            </select>
                            <p class="form-help">Gunakan <strong>RajaOngkir Komerce (V2)</strong> agar koneksi ke <code class="font-mono">rajaongkir.komerce.id</code> berjalan normal.</p>
                        </div>

                        <div>
                            <label class="form-label" for="rajaongkir_account_type">Tipe Lisensi Akun (Legacy)</label>
                            <select name="rajaongkir_account_type" id="rajaongkir_account_type" class="form-select">
                                <option value="starter" {{ old('rajaongkir_account_type', $rajaongkir['account_type'] ?? 'starter') === 'starter' ? 'selected' : '' }}>Starter (Gratis - Kota saja)</option>
                                <option value="basic" {{ old('rajaongkir_account_type', $rajaongkir['account_type'] ?? 'starter') === 'basic' ? 'selected' : '' }}>Basic (Internasional &amp; Berat)</option>
                                <option value="pro" {{ old('rajaongkir_account_type', $rajaongkir['account_type'] ?? 'starter') === 'pro' ? 'selected' : '' }}>Pro (Mendukung Tingkat Kecamatan / Sub-district)</option>
                            </select>
                            <p class="form-help">Hanya digunakan untuk driver Legacy; Komerce V2 sudah mendukung tingkat kecamatan/kelurahan.</p>
                        </div>
                    </div>

                    <div class="pt-2">
                        <label class="inline-flex items-center gap-2 cursor-pointer text-xs font-medium text-slate-700">
                            <input type="checkbox"
                                   name="rajaongkir_sandbox"
                                   value="1"
                                   {{ !empty($rajaongkir_sandbox) ? 'checked' : '' }}
                                   class="form-check">
                            <span>Gunakan mode Sandbox untuk pengujian tarif</span>
                        </label>
                    </div>

                    <div class="pt-3 border-t border-slate-200 flex items-center justify-end gap-2">
                        <a href="{{ route('admin.settings.providers') }}" class="btn btn-secondary">Batal</a>
                        <button type="submit" class="btn btn-primary">
                            <span class="cc-icon">save</span>
                            Simpan Kredensial RajaOngkir
                        </button>
                    </div>
                </form>
            </div>
        </div>

        {{-- Uji Coba RajaOngkir (1 Kolom) --}}
        <div class="space-y-5">
            <div class="card">
                <div class="card-header">
                    <div class="card-title">Uji Coba Cek Ongkir</div>
                </div>
                <div class="card-body space-y-3">
                    <p class="text-xs text-slate-500">
                        Cek koneksi API RajaOngkir menggunakan konfigurasi pada form di sebelah kiri (termasuk sebelum disimpan).
                    </p>
                    <button type="button"
                            id="btnTestRajaongkir"
                            onclick="testRajaongkirConnection()"
                            class="btn btn-secondary w-full">
                        <span class="cc-icon">local_shipping</span>
                        Tes Koneksi API Ongkir
                    </button>
                    <div id="rajaongkirTestResult" class="hidden rounded-md p-2.5 text-xs leading-relaxed"></div>
                </div>
            </div>

            <div class="card p-4 space-y-2 text-xs">
                <div class="font-semibold text-slate-900 border-b border-slate-100 pb-2">Catatan RajaOngkir Komerce V2</div>
                <p class="text-slate-500 leading-relaxed">
                    Pengiriman instan City Courier menggunakan perhitungan jarak koordinat (per-km). RajaOngkir Komerce V2 digunakan untuk referensi wilayah (provinsi, kota, kecamatan, kelurahan) serta pembanding tarif ekspedisi antar-kota.
                </p>
            </div>
        </div>
    </div>
</div>

@push('scripts')
<script>
async function testRajaongkirConnection() {
    const form = document.getElementById('rajaongkirConfigForm');
    const box = document.getElementById('rajaongkirTestResult');
    const btn = document.getElementById('btnTestRajaongkir');
    if (!form || !box) return;

    box.className = 'rounded-md p-2.5 text-xs bg-slate-100 text-slate-700 border border-slate-200';
    box.textContent = 'Menguji koneksi ke server RajaOngkir...';
    if (btn) btn.disabled = true;

    try {
        const res = await fetch('{{ route('admin.settings.rajaongkir.test') }}', {
            method: 'POST',
            headers: {
                'Accept': 'application/json',
                'X-CSRF-TOKEN': form.querySelector('input[name="_token"]').value,
            },
            body: new FormData(form),
        });
        const text = await res.text();
        let json = {};
        try {
            json = JSON.parse(text);
        } catch (_) {
            json = { success: false, message: 'Server merespons HTTP ' + res.status + ' (non-JSON).' };
        }
        box.className = json.success
            ? 'rounded-md p-2.5 text-xs bg-emerald-50 text-emerald-800 border border-emerald-200 leading-relaxed'
            : 'rounded-md p-2.5 text-xs bg-red-50 text-red-800 border border-red-200 leading-relaxed';
        box.textContent = json.message || ('HTTP ' + res.status);
    } catch (err) {
        box.className = 'rounded-md p-2.5 text-xs bg-red-50 text-red-800 border border-red-200 leading-relaxed';
        box.textContent = 'Gagal menguji koneksi: ' + err.message;
    } finally {
        if (btn) btn.disabled = false;
    }
}
</script>
@endpush
@endsection
