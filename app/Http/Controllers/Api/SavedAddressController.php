<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\SavedAddress;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Validator;

class SavedAddressController extends Controller
{
    /**
     * Get all saved addresses for the authenticated user.
     * Alamat utama selalu tampil di urutan teratas, diikuti alamat favorit.
     * GET /api/addresses
     */
    public function index(Request $request)
    {
        $query = SavedAddress::where('user_id', $request->user()->id);

        if (Schema::hasColumn('saved_addresses', 'is_default')) {
            $query->orderByDesc('is_default');
        }
        if (Schema::hasColumn('saved_addresses', 'is_profile_home')) {
            $query->orderByDesc('is_profile_home');
        }

        $addresses = $query
            ->orderByDesc('is_favorite')
            ->orderByDesc('created_at')
            ->get();

        return response()->json([
            'success' => true,
            'data'    => $addresses,
        ]);
    }

    /**
     * Save a new address.
     * POST /api/addresses
     */
    public function store(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'name'         => 'required|string|max:255',
            'label'        => 'nullable|string|max:50',
            'phone'        => 'nullable|string|max:20',
            'address'      => 'nullable|string|max:1000',
            'street_name'  => 'nullable|string|max:255',
            'house_number' => 'nullable|string|max:50',
            'village_name' => 'nullable|string|max:120',
            'postal_code'       => 'nullable|string|max:20',
            'notes'             => 'nullable|string|max:500',
            'location_source'   => 'nullable|string|max:40',
            'is_manual_address' => 'nullable|boolean',
            'is_favorite'       => 'nullable|boolean',
            'is_default'        => 'nullable|boolean',
            'latitude'          => 'nullable|numeric|between:-90,90',
            'longitude'         => 'nullable|numeric|between:-180,180',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'message' => 'Validasi gagal.',
                'errors'  => $validator->errors(),
            ], 422);
        }

        $userId = $request->user()->id;
        $hasDefaultCol = Schema::hasColumn('saved_addresses', 'is_default');
        $wantsDefault = $hasDefaultCol && $request->boolean('is_default');

        $payload = [
            'user_id'          => $userId,
            'name'             => trim((string) $request->name),
            'phone'            => $request->phone,
            'address'          => $request->address,
            'province_id'      => $request->province_id,
            'province_name'    => $request->province_name,
            'city_id'          => $request->city_id,
            'city_name'        => $request->city_name,
            'subdistrict_id'   => $request->subdistrict_id,
            'subdistrict_name' => $request->subdistrict_name,
            'is_favorite'      => $wantsDefault ? true : $request->boolean('is_favorite'),
            'latitude'         => $request->latitude,
            'longitude'        => $request->longitude,
        ];

        if (Schema::hasColumn('saved_addresses', 'label')) {
            $payload['label'] = $request->filled('label') ? trim((string) $request->label) : null;
        }
        if (Schema::hasColumn('saved_addresses', 'street_name')) {
            $payload['street_name'] = $request->street_name;
        }
        if (Schema::hasColumn('saved_addresses', 'house_number')) {
            $payload['house_number'] = $request->house_number;
        }
        if (Schema::hasColumn('saved_addresses', 'village_name')) {
            $payload['village_name'] = $request->village_name;
        }
        if (Schema::hasColumn('saved_addresses', 'postal_code')) {
            $payload['postal_code'] = $request->postal_code;
        }
        if (Schema::hasColumn('saved_addresses', 'notes')) {
            $payload['notes'] = $request->notes;
        }
        $locationSource = $request->filled('location_source')
            ? trim((string) $request->location_source)
            : ($request->boolean('is_manual_address') ? 'manual_user' : null);
        $isManual = $request->boolean('is_manual_address') || $locationSource === 'manual_user';
        if (Schema::hasColumn('saved_addresses', 'location_source') && $locationSource !== null) {
            $payload['location_source'] = $locationSource;
        }
        if (Schema::hasColumn('saved_addresses', 'is_manual_address')) {
            $payload['is_manual_address'] = $isManual;
        }
        if ($hasDefaultCol) {
            $payload['is_default'] = $wantsDefault;
        }

        $address = DB::transaction(function () use ($userId, $wantsDefault, $payload) {
            if ($wantsDefault) {
                SavedAddress::where('user_id', $userId)
                    ->where('is_default', true)
                    ->update(['is_default' => false]);
            }

            return SavedAddress::create($payload);
        });

        return response()->json([
            'success' => true,
            'message' => 'Alamat berhasil disimpan.',
            'data'    => $address,
        ], 201);
    }

    /**
     * Update an existing address.
     * PUT /api/addresses/{id}
     */
    public function update(Request $request, SavedAddress $address)
    {
        if ($address->user_id !== $request->user()->id) {
            return response()->json(['success' => false, 'message' => 'Tidak diizinkan.'], 403);
        }

        $hasDefaultCol = Schema::hasColumn('saved_addresses', 'is_default');
        $wantsDefault = $hasDefaultCol && $request->has('is_default') && $request->boolean('is_default');

        $payload = [
            'name'             => $request->name ?? $address->name,
            'phone'            => $request->phone ?? $address->phone,
            'address'          => $request->address ?? $address->address,
            'province_id'      => $request->province_id ?? $address->province_id,
            'province_name'    => $request->province_name ?? $address->province_name,
            'city_id'          => $request->city_id ?? $address->city_id,
            'city_name'        => $request->city_name ?? $address->city_name,
            'subdistrict_id'   => $request->subdistrict_id ?? $address->subdistrict_id,
            'subdistrict_name' => $request->subdistrict_name ?? $address->subdistrict_name,
            'is_favorite'      => $request->has('is_favorite') ? $request->boolean('is_favorite') : $address->is_favorite,
            'latitude'         => $request->latitude ?? $address->latitude,
            'longitude'        => $request->longitude ?? $address->longitude,
        ];

        if (Schema::hasColumn('saved_addresses', 'label') && $request->has('label')) {
            $payload['label'] = $request->filled('label') ? trim((string) $request->label) : null;
        }
        if (Schema::hasColumn('saved_addresses', 'street_name') && $request->has('street_name')) {
            $payload['street_name'] = $request->street_name;
        }
        if (Schema::hasColumn('saved_addresses', 'house_number') && $request->has('house_number')) {
            $payload['house_number'] = $request->house_number;
        }
        if (Schema::hasColumn('saved_addresses', 'village_name') && $request->has('village_name')) {
            $payload['village_name'] = $request->village_name;
        }
        if (Schema::hasColumn('saved_addresses', 'postal_code') && $request->has('postal_code')) {
            $payload['postal_code'] = $request->postal_code;
        }
        if (Schema::hasColumn('saved_addresses', 'notes') && $request->has('notes')) {
            $payload['notes'] = $request->notes;
        }
        if (Schema::hasColumn('saved_addresses', 'location_source') && $request->has('location_source')) {
            $payload['location_source'] = $request->filled('location_source')
                ? trim((string) $request->location_source)
                : $address->location_source;
        }
        if (Schema::hasColumn('saved_addresses', 'is_manual_address') && ($request->has('is_manual_address') || $request->has('location_source'))) {
            $payload['is_manual_address'] = $request->boolean('is_manual_address')
                || trim((string) $request->input('location_source', '')) === 'manual_user';
        }
        if ($hasDefaultCol && $request->has('is_default')) {
            $payload['is_default'] = $request->boolean('is_default');
        }

        DB::transaction(function () use ($address, $wantsDefault, $payload) {
            if ($wantsDefault) {
                SavedAddress::where('user_id', $address->user_id)
                    ->whereKeyNot($address->id)
                    ->where('is_default', true)
                    ->update(['is_default' => false]);
            }

            $address->update($payload);
        });

        return response()->json([
            'success' => true,
            'message' => 'Alamat berhasil diperbarui.',
            'data'    => $address->fresh(),
        ]);
    }

    /**
     * Delete an address.
     * DELETE /api/addresses/{id}
     */
    public function destroy(Request $request, SavedAddress $address)
    {
        if ($address->user_id !== $request->user()->id) {
            return response()->json(['success' => false, 'message' => 'Tidak diizinkan.'], 403);
        }

        $address->delete();

        return response()->json([
            'success' => true,
            'message' => 'Alamat berhasil dihapus.',
        ]);
    }

    /**
     * Toggle favorite status.
     * PATCH /api/addresses/{id}/favorite
     */
    public function toggleFavorite(Request $request, SavedAddress $address)
    {
        if ($address->user_id !== $request->user()->id) {
            return response()->json(['success' => false, 'message' => 'Tidak diizinkan.'], 403);
        }

        $address->update(['is_favorite' => !$address->is_favorite]);

        return response()->json([
            'success'     => true,
            'is_favorite' => $address->fresh()->is_favorite,
        ]);
    }

    /**
     * Set an address explicitly as the user's primary/default address.
     * PATCH /api/addresses/{id}/default
     */
    public function setDefault(Request $request, SavedAddress $address)
    {
        if ($address->user_id !== $request->user()->id) {
            return response()->json(['success' => false, 'message' => 'Tidak diizinkan.'], 403);
        }

        if (!Schema::hasColumn('saved_addresses', 'is_default')) {
            return response()->json([
                'success' => false,
                'message' => 'Fitur alamat utama belum tersedia di skema database saat ini.',
            ], 503);
        }

        DB::transaction(function () use ($address) {
            SavedAddress::where('user_id', $address->user_id)
                ->whereKeyNot($address->id)
                ->where('is_default', true)
                ->update(['is_default' => false]);

            $address->update([
                'is_default'  => true,
                'is_favorite' => true,
            ]);
        });

        return response()->json([
            'success' => true,
            'message' => 'Alamat utama berhasil diperbarui.',
            'data'    => $address->fresh(),
        ]);
    }

    /**
     * Simpan alamat manual beserta koordinat pin & patokan ketika nama jalan
     * tidak ditemukan oleh layanan geocoding.
     * POST /api/addresses/manual
     */
    public function storeManual(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'name'              => 'nullable|string|max:255',
            'label'             => 'nullable|string|max:50',
            'phone'             => 'nullable|string|max:20',
            'street_name'       => 'required|string|max:255',
            'house_number'      => 'nullable|string|max:50',
            'address_detail'    => 'nullable|string|max:500',
            'notes'             => 'nullable|string|max:500',
            'village_name'      => 'nullable|string|max:120',
            'subdistrict_name'  => 'nullable|string|max:120',
            'city_name'         => 'nullable|string|max:120',
            'province_name'     => 'nullable|string|max:120',
            'postal_code'       => 'nullable|string|max:20',
            'latitude'          => 'required|numeric|between:-90,90',
            'longitude'         => 'required|numeric|between:-180,180',
            'is_favorite'       => 'nullable|boolean',
            'is_default'        => 'nullable|boolean',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'message' => 'Data alamat manual belum lengkap atau tidak valid.',
                'errors'  => $validator->errors(),
            ], 422);
        }

        $streetName = trim((string) $request->street_name);
        $houseNumber = trim((string) $request->input('house_number', ''));
        $detail = trim((string) $request->input('address_detail', ''));
        $parts = array_filter([
            $houseNumber !== '' ? "{$streetName} No. {$houseNumber}" : $streetName,
            $detail,
            trim((string) $request->input('village_name', '')),
            trim((string) $request->input('subdistrict_name', '')),
            trim((string) $request->input('city_name', '')),
            trim((string) $request->input('province_name', '')),
            trim((string) $request->input('postal_code', '')),
        ], fn (string $v) => $v !== '');

        $request->merge([
            'name'              => trim((string) ($request->input('name') ?: $request->user()->name ?: 'Alamat Manual')),
            'address'           => $request->filled('address') ? trim((string) $request->address) : implode(', ', $parts),
            'location_source'   => 'manual_user',
            'is_manual_address' => true,
        ]);

        return $this->store($request);
    }
}
