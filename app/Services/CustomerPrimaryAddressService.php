<?php

namespace App\Services;

use App\Models\SavedAddress;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class CustomerPrimaryAddressService
{
    public const HOME_LABEL = 'Rumah';

    /**
     * Sinkronisasi alamat profil Customer menjadi Alamat Utama berlabel "Rumah"
     * sekaligus masuk ke daftar Alamat Favorit secara idempotent (tanpa duplikasi).
     *
     * Kondisi:
     * - A: Customer baru mengisi alamat di profil -> buat baru label Rumah, is_default=true, is_favorite=true.
     * - B & C: Customer menyimpan profil kembali / mengubah alamat -> perbarui record Rumah yang sama (ID tetap).
     * - D: Customer sudah punya alamat favorit lain -> tidak menghapus atau mengubah favorit lain.
     * - E: Alamat kosong -> tidak membuat alamat kosong/tidak valid.
     *
     * @param  array<string, mixed>  $input
     */
    public function syncFromProfile(User $user, array $input): ?SavedAddress
    {
        if (!Schema::hasTable('saved_addresses')) {
            return null;
        }

        $addressText = trim((string) ($input['address'] ?? $user->address ?? ''));
        if ($addressText === '') {
            return $this->getPrimaryAddress($user);
        }

        $hasLabel = Schema::hasColumn('saved_addresses', 'label');
        $hasIsDefault = Schema::hasColumn('saved_addresses', 'is_default');
        $hasIsProfileHome = Schema::hasColumn('saved_addresses', 'is_profile_home');
        $hasStreet = Schema::hasColumn('saved_addresses', 'street_name');
        $hasHouse = Schema::hasColumn('saved_addresses', 'house_number');
        $hasVillage = Schema::hasColumn('saved_addresses', 'village_name');
        $hasPostal = Schema::hasColumn('saved_addresses', 'postal_code');
        $hasNotes = Schema::hasColumn('saved_addresses', 'notes');

        $lat = $this->parseValidCoordinate($input['latitude'] ?? null, -90.0, 90.0);
        $lng = $this->parseValidCoordinate($input['longitude'] ?? null, -180.0, 180.0);
        if ($lat === null || $lng === null || ($lat === 0.0 && $lng === 0.0)) {
            $lat = null;
            $lng = null;
        }

        return DB::transaction(function () use (
            $user,
            $input,
            $addressText,
            $lat,
            $lng,
            $hasLabel,
            $hasIsDefault,
            $hasIsProfileHome,
            $hasStreet,
            $hasHouse,
            $hasVillage,
            $hasPostal,
            $hasNotes
        ) {
            // 1. Cari alamat profil "Rumah" yang sudah ada agar update bersifat idempotent (ID dipertahankan).
            $existing = null;
            if ($hasIsProfileHome) {
                $existing = SavedAddress::where('user_id', $user->id)
                    ->where('is_profile_home', true)
                    ->lockForUpdate()
                    ->first();
            }

            if ($existing === null && $hasLabel) {
                $existing = SavedAddress::where('user_id', $user->id)
                    ->whereRaw('LOWER(label) = ?', [strtolower(self::HOME_LABEL)])
                    ->orderByDesc($hasIsDefault ? 'is_default' : 'id')
                    ->lockForUpdate()
                    ->first();
            }

            if ($existing === null && $hasIsDefault) {
                $existing = SavedAddress::where('user_id', $user->id)
                    ->where('is_default', true)
                    ->lockForUpdate()
                    ->first();
            }

            // Fallback untuk data lama sebelum kolom label/is_default ada: cocokkan alamat persis milik user ini
            if ($existing === null) {
                $existing = SavedAddress::where('user_id', $user->id)
                    ->where('address', $addressText)
                    ->lockForUpdate()
                    ->first();
            }

            $ownerName = trim((string) ($user->name ?: ($input['name'] ?? 'Pemilik Akun')));
            $ownerPhone = $this->nonEmptyOrNull($user->phone ?? ($input['phone'] ?? null));

            $subdistrictName = $this->nonEmptyOrNull(
                $input['subdistrict_name'] ?? $input['district_name'] ?? $input['district'] ?? $input['kecamatan_name'] ?? null
            );
            $cityName = $this->nonEmptyOrNull(
                $input['city_name'] ?? $input['city'] ?? $input['kabupaten_name'] ?? null
            );
            $provinceName = $this->nonEmptyOrNull(
                $input['province_name'] ?? $input['province'] ?? $input['provinsi_name'] ?? null
            );
            $villageName = $this->nonEmptyOrNull(
                $input['village_name'] ?? $input['village'] ?? $input['kelurahan_name'] ?? null
            );
            $streetName = $this->nonEmptyOrNull($input['street_name'] ?? null);
            $houseNumber = $this->nonEmptyOrNull($input['house_number'] ?? null);
            $postalCode = $this->nonEmptyOrNull($input['postal_code'] ?? $input['zip_code'] ?? null);
            $notes = $this->nonEmptyOrNull($input['address_notes'] ?? $input['notes'] ?? null);

            $payload = [
                'name'             => $ownerName,
                'phone'            => $ownerPhone ?? $existing?->phone,
                'address'          => $addressText,
                'province_id'      => $this->nonEmptyOrNull($input['province_id'] ?? null) ?? $existing?->province_id,
                'province_name'    => $provinceName ?? $existing?->province_name,
                'city_id'          => $this->nonEmptyOrNull($input['city_id'] ?? null) ?? $existing?->city_id,
                'city_name'        => $cityName ?? $existing?->city_name,
                'subdistrict_id'   => $this->nonEmptyOrNull($input['subdistrict_id'] ?? null) ?? $existing?->subdistrict_id,
                'subdistrict_name' => $subdistrictName ?? $existing?->subdistrict_name,
                'is_favorite'      => true,
                'latitude'         => $lat ?? $existing?->latitude,
                'longitude'        => $lng ?? $existing?->longitude,
            ];

            if ($hasLabel) {
                $payload['label'] = self::HOME_LABEL;
            }
            if ($hasStreet) {
                $payload['street_name'] = $streetName ?? $existing?->street_name;
            }
            if ($hasHouse) {
                $payload['house_number'] = $houseNumber ?? $existing?->house_number;
            }
            if ($hasVillage) {
                $payload['village_name'] = $villageName ?? $existing?->village_name;
            }
            if ($hasPostal) {
                $payload['postal_code'] = $postalCode ?? $existing?->postal_code;
            }
            if ($hasNotes) {
                $payload['notes'] = array_key_exists('notes', $input) || array_key_exists('address_notes', $input)
                    ? $notes
                    : $existing?->notes;
            }
            if ($hasIsProfileHome) {
                $payload['is_profile_home'] = true;
            }

            // Kondisi D: Jangan ubah alamat favorit lain secara paksa.
            // Jika user belum memiliki alamat utama lain, jadikan Rumah sebagai alamat utama.
            // Jika alamat yang diperbarui memang sudah alamat utama, pertahankan sebagai alamat utama.
            if ($hasIsDefault) {
                $hasOtherDefault = SavedAddress::where('user_id', $user->id)
                    ->when($existing !== null, fn ($q) => $q->whereKeyNot($existing->id))
                    ->where('is_default', true)
                    ->exists();

                $payload['is_default'] = $existing !== null
                    ? ($existing->is_default || !$hasOtherDefault)
                    : !$hasOtherDefault;
            }

            if ($existing !== null) {
                $existing->update($payload);
                return $existing->fresh();
            }

            $payload['user_id'] = $user->id;

            return SavedAddress::create($payload);
        });
    }

    /**
     * Ambil alamat utama milik Customer (prioritas: is_default -> is_profile_home -> label Rumah).
     */
    public function getPrimaryAddress(User $user): ?SavedAddress
    {
        if (!Schema::hasTable('saved_addresses')) {
            return null;
        }

        $query = SavedAddress::where('user_id', $user->id);

        if (Schema::hasColumn('saved_addresses', 'is_default')) {
            $query->orderByDesc('is_default');
        }
        if (Schema::hasColumn('saved_addresses', 'is_profile_home')) {
            $query->orderByDesc('is_profile_home');
        }
        $query->orderByDesc('is_favorite')->orderByDesc('id');

        $first = $query->first();
        if ($first === null) {
            return null;
        }

        $isDefault = Schema::hasColumn('saved_addresses', 'is_default') && (bool) $first->is_default;
        $isProfileHome = Schema::hasColumn('saved_addresses', 'is_profile_home') && (bool) $first->is_profile_home;
        $isRumah = Schema::hasColumn('saved_addresses', 'label')
            && strtolower(trim((string) $first->label)) === strtolower(self::HOME_LABEL);

        return ($isDefault || $isProfileHome || $isRumah) ? $first : null;
    }

    private function nonEmptyOrNull(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }
        $trimmed = trim((string) $value);
        return $trimmed === '' ? null : $trimmed;
    }

    private function parseValidCoordinate(mixed $value, float $min, float $max): ?float
    {
        if ($value === null || $value === '') {
            return null;
        }
        if (!is_numeric($value)) {
            return null;
        }
        $float = (float) $value;
        if (!is_finite($float) || $float < $min || $float > $max) {
            return null;
        }
        return $float;
    }
}
