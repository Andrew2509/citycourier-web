<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Courier;
use App\Models\Order;
use App\Services\CourierAvailabilityService;
use App\Services\TrackingService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Validator;

class CourierController extends Controller
{
    protected TrackingService $trackingService;

    protected CourierAvailabilityService $availabilityService;

    public function __construct(
        TrackingService $trackingService,
        ?CourierAvailabilityService $availabilityService = null
    ) {
        $this->trackingService = $trackingService;
        $this->availabilityService = $availabilityService ?? app(CourierAvailabilityService::class);
    }

    /**
     * Get public list of verified couriers.
     * GET /api/couriers
     */
    public function index(Request $request)
    {
        $couriers = Courier::with('user')
            ->where(function ($query) {
                $query->where('is_active', true)
                    ->orWhereNull('is_active');
            })
            ->get()
            ->map(function ($courier) {
                $photo = $courier->photo;
                if ($photo && !str_starts_with($photo, 'http://') && !str_starts_with($photo, 'https://')) {
                    $photo = url('storage/' . ltrim($photo, '/'));
                }

                $brandModel = trim(($courier->vehicle_brand ?? '') . ' ' . ($courier->vehicle_model ?? ''));
                $vehicleDesc = !empty($brandModel) && !empty($courier->vehicle_plate)
                    ? "{$brandModel} • {$courier->vehicle_plate}"
                    : (!empty($brandModel) ? $brandModel : ($courier->vehicle_plate ?? ''));

                $courierName = $courier->user->name ?? $courier->name ?? 'Kurir';

                $snapshot = $this->availabilityService->getAvailabilitySnapshot($courier);

                return [
                    'id'                      => $courier->id,
                    'name'                    => $courierName,
                    'courier_name'            => $courierName,
                    'phone'                   => $courier->phone ?? $courier->user?->phone,
                    'photo'                   => $photo,
                    'photo_url'               => $photo,
                    'avatar'                  => $photo,
                    'vehicle_type'            => $courier->vehicle_type ?? 'motor',
                    'vehicle_brand'           => $courier->vehicle_brand,
                    'vehicle_model'           => $courier->vehicle_model,
                    'vehicle_plate'           => $courier->vehicle_plate,
                    'plate_number'            => $courier->vehicle_plate,
                    'vehicle_description'     => $vehicleDesc,
                    'city'                    => $courier->city,
                    'rating_avg'              => $courier->rating_avg,
                    'rating_count'            => $courier->rating_count,
                    'is_active'               => $courier->is_active,
                    'work_status'             => $snapshot['work_status'],
                    'is_available_for_orders' => $snapshot['can_accept_orders'],
                    'latitude'                => $courier->latitude,
                    'longitude'               => $courier->longitude,
                ];
            });

        return response()->json([
            'success' => true,
            'data' => $couriers,
        ]);
    }

    /**
     * Get courier details and status.
     * GET /api/courier/details
     */
    public function details(Request $request)
    {
        $courier = $request->user()?->courier()->first();

        if (!$courier) {
            return response()->json([
                'success' => false,
                'message' => 'Profil kurir tidak ditemukan.',
            ], 404);
        }

        $this->availabilityService->syncPersistedStatus($courier);
        $snapshot = $this->availabilityService->getAvailabilitySnapshot($courier->fresh());

        return response()->json([
            'success' => true,
            'data' => $snapshot,
        ]);
    }

    /**
     * Get courier registration status.
     * GET /api/courier/registration-status
     *
     * Returns:
     * - not_registered: User has no courier profile yet
     * - pending: Courier profile exists but not yet verified by admin
     * - verified: Courier is verified and active
     */
    public function registrationStatus(Request $request)
    {
        $courier = $request->user()?->courier()->first();

        if (!$courier) {
            return response()->json([
                'success' => true,
                'data' => [
                    'status' => 'not_registered',
                    'is_verified' => false,
                    'is_active' => false,
                    'message' => 'Anda belum terdaftar sebagai kurir.',
                ],
            ]);
        }

        $status = $courier->is_verified ? 'verified' : 'pending';

        return response()->json([
            'success' => true,
            'data' => [
                'status' => $status,
                'is_verified' => $courier->is_verified,
                'is_active' => $courier->is_active,
                'message' => $courier->is_verified
                    ? 'Pendaftaran telah disetujui.'
                    : 'Pendaftaran sedang menunggu verifikasi admin.',
            ],
        ]);
    }

    /**
     * Update courier status (Online/Offline).
     * PUT /api/courier/status
     */
    public function updateStatus(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'status' => 'required|in:online,offline,busy,on_delivery',
            'latitude' => 'nullable|numeric',
            'longitude' => 'nullable|numeric',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'message' => 'Validasi gagal.',
                'errors' => $validator->errors(),
            ], 422);
        }

        $courier = $request->user()?->courier()->first();

        if (!$courier) {
            return response()->json([
                'success' => false,
                'message' => 'Profil kurir tidak ditemukan.',
            ], 404);
        }

        $requestedStatus = $request->status;

        return DB::transaction(function () use ($request, $courier, $requestedStatus) {
            $lockedCourier = Courier::where('id', $courier->id)->lockForUpdate()->first();
            if (! $lockedCourier) {
                return response()->json([
                    'success' => false,
                    'message' => 'Profil kurir tidak ditemukan.',
                ], 404);
            }

            $activeOrder = $this->availabilityService->findActiveOrderForCourier($lockedCourier, lock: true);

            // Saat kurir masih mengerjakan pesanan aktif, status Sibuk / On Delivery tetap berlaku
            // sampai pesanan selesai (delivered) atau dibatalkan secara sah.
            if ($activeOrder !== null && in_array($requestedStatus, [Courier::STATUS_ONLINE, Courier::STATUS_OFFLINE], true)) {
                $this->availabilityService->syncPersistedStatus($lockedCourier, $activeOrder, checkDatabase: false);

                return response()->json([
                    'success'    => false,
                    'error_code' => 'courier_has_active_order',
                    'message'    => 'Anda sedang menangani pesanan aktif. Status Sedang Mengantar berlaku sampai pesanan selesai atau dibatalkan.',
                    'data'       => $this->availabilityService->getAvailabilitySnapshot($lockedCourier->fresh(), $activeOrder),
                ], 409);
            }

            if ($requestedStatus === Courier::STATUS_ONLINE && ! $lockedCourier->is_verified) {
                return response()->json([
                    'success'    => false,
                    'error_code' => 'courier_not_verified',
                    'message'    => 'Akun kurir Anda belum terverifikasi atau belum memenuhi syarat operasional.',
                    'data'       => $this->availabilityService->getAvailabilitySnapshot($lockedCourier),
                ], 403);
            }

            $isOnDeliveryRequest = $requestedStatus === Courier::STATUS_ON_DELIVERY;

            // on_delivery tidak pernah disimpan. Status ini hanya efektif saat ada pesanan aktif.
            if (! $isOnDeliveryRequest) {
                $isOnline = $requestedStatus === Courier::STATUS_ONLINE;
                $updateData = ['is_active' => $isOnline];

                if (Schema::hasColumn('couriers', 'work_status')) {
                    $updateData['work_status'] = $requestedStatus;
                }
                if (Schema::hasColumn('couriers', 'status_changed_at')) {
                    $updateData['status_changed_at'] = now();
                }

                if ($request->filled('latitude') && $request->filled('longitude')) {
                    $updateData['latitude'] = $request->latitude;
                    $updateData['longitude'] = $request->longitude;
                }

                $lockedCourier->update($updateData);
            }

            $freshCourier = $lockedCourier->fresh();
            $this->availabilityService->syncPersistedStatus($freshCourier, $activeOrder, checkDatabase: false);
            $snapshot = $this->availabilityService->getAvailabilitySnapshot($freshCourier->fresh(), $activeOrder);

            if ($isOnDeliveryRequest) {
                $snapshot['work_status']  = Courier::STATUS_ON_DELIVERY;
                $snapshot['is_online']    = false;
                $snapshot['is_offline']   = false;
                $snapshot['is_busy']      = true;
                $snapshot['is_on_delivery'] = true;
            }

            return response()->json([
                'success' => true,
                'message' => 'Status berhasil diperbarui.',
                'data'    => $snapshot,
            ]);
        });
    }

    /**
     * Update courier live location dan simpan riwayat GPS.
     * PUT /api/courier/location
     * 
     * Request:
     * {
     *   "shipment_id": 123,          (opsional — untuk konteks pengiriman tertentu)
     *   "latitude": -7.2756,
     *   "longitude": 112.7378,
     *   "accuracy": 8.5,
     *   "speed_kmh": 21.3,
     *   "battery_percent": 86
     * }
     */
    public function updateLocation(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'shipment_id'      => 'nullable|exists:shipments,id',
            'latitude'         => 'required|numeric|between:-90,90',
            'longitude'        => 'required|numeric|between:-180,180',
            'accuracy'         => 'nullable|numeric|min:0',
            'speed_kmh'        => 'nullable|numeric|min:0',
            'battery_percent'  => 'nullable|integer|min:0|max:100',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'message' => 'Validasi gagal.',
                'errors'  => $validator->errors(),
            ], 422);
        }

        $courier = $request->user()?->courier()->first();

        if (!$courier) {
            return response()->json([
                'success' => false,
                'message' => 'Profil kurir tidak ditemukan.',
            ], 404);
        }

        $shipmentId = $request->input('shipment_id');

        if ($shipmentId !== null) {
            // Validasi bahwa shipment milik kurir ini
            $shipment = \App\Models\Shipment::find($shipmentId);
            if (!$shipment) {
                return response()->json([
                    'success' => false,
                    'message' => 'Shipment tidak ditemukan.',
                ], 404);
            }

            // Cek apakah ada order aktif untuk kurir ini dengan shipment ini
            $order = Order::where('courier_id', $courier->id)
                ->where('order_number', $shipment->shipment_number)
                ->whereIn('status', Order::ACTIVE_STATUSES)
                ->first();

            if (!$order) {
                return response()->json([
                    'success' => false,
                    'message' => 'Tidak ada pengiriman aktif untuk shipment ini.',
                ], 403);
            }
        }

        try {
            // Simpan lokasi GPS ke courier_locations.
            // Tanpa shipment_id → simpan sebagai lokasi umum (kurir online/navigasi).
            $location = $this->trackingService->saveCourierLocation(
                $courier->id,
                $shipmentId,
                $request->latitude,
                $request->longitude,
                $request->accuracy,
                $request->speed_kmh,
                $request->battery_percent
            );

            return response()->json([
                'success' => true,
                'message' => 'Lokasi berhasil diperbarui.',
                'data' => [
                    'latitude'        => $location->latitude,
                    'longitude'       => $location->longitude,
                    'speed_kmh'       => $location->speed_kmh,
                    'battery_percent' => $location->battery_percent,
                    'recorded_at'     => $location->recorded_at->toIso8601String(),
                ],
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Gagal menyimpan lokasi: ' . $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Get courier statistics (earnings, balance, tasks).
     * GET /api/courier/stats
     */
    public function stats(Request $request)
    {
        $courier = $request->user()?->courier()->first();

        if (!$courier) {
            return response()->json([
                'success' => false,
                'message' => 'Profil kurir tidak ditemukan.',
            ], 404);
        }

        // Calculate total earnings (90% of order price)
        $totalEarnings = \App\Models\Order::where('courier_id', $courier->id)
            ->where('status', 'delivered')
            ->sum('price');
        
        $netEarnings = $totalEarnings * 0.9;

        // Calculate total withdrawals (completed)
        $totalWithdrawals = \App\Models\Withdrawal::where('courier_id', $courier->id)
            ->where('status', 'completed')
            ->sum('amount');
        
        $pendingWithdrawals = \App\Models\Withdrawal::where('courier_id', $courier->id)
            ->whereIn('status', ['pending', 'approved'])
            ->sum('amount');

        $currentBalance = $netEarnings - $totalWithdrawals - $pendingWithdrawals;

        // Today's stats
        $todayEarnings = \App\Models\Order::where('courier_id', $courier->id)
            ->where('status', 'delivered')
            ->whereDate('delivered_at', today())
            ->sum('price') * 0.9;

        $todayOrders = \App\Models\Order::where('courier_id', $courier->id)
            ->where('status', 'delivered')
            ->whereDate('delivered_at', today())
            ->count();

        // Active orders (in progress for this courier)
        $activeOrders = Order::where('courier_id', $courier->id)
            ->whereIn('status', Order::ACTIVE_STATUSES)
            ->count();

        // Total delivered shipments for this courier
        $totalShipments = \App\Models\Order::where('courier_id', $courier->id)
            ->where('status', 'delivered')
            ->count();

        return response()->json([
            'success' => true,
            'data' => [
                'total_balance' => $currentBalance,
                'today_earnings' => $todayEarnings,
                'today_orders' => $todayOrders,
                'total_earnings' => $netEarnings,
                'total_withdrawals' => $totalWithdrawals,
                'active_orders' => $activeOrders,
                'total_shipments' => $totalShipments,
            ],
        ]);
    }

    /**
     * Get courier earnings summary for the Dompet/Pendapatan screen.
     * GET /api/courier/earnings
     */
    public function earnings(Request $request)
    {
        $courier = $request->user()?->courier()->first();

        if (!$courier) {
            return response()->json([
                'success' => false,
                'message' => 'Profil kurir tidak ditemukan.',
            ], 404);
        }

        // Pendapatan bersih kurir = 90% dari harga order yang selesai diantar.
        $delivered = \App\Models\Order::where('courier_id', $courier->id)
            ->where('status', 'delivered');

        $totalEarnings = (clone $delivered)->sum('price') * 0.9;
        $todayEarnings = (clone $delivered)->whereDate('delivered_at', today())->sum('price') * 0.9;
        $weekEarnings = (clone $delivered)
            ->whereBetween('delivered_at', [now()->startOfWeek(), now()->endOfWeek()])
            ->sum('price') * 0.9;
        $monthEarnings = (clone $delivered)
            ->whereBetween('delivered_at', [now()->startOfMonth(), now()->endOfMonth()])
            ->sum('price') * 0.9;

        $todayOrders = (clone $delivered)->whereDate('delivered_at', today())->count();

        // Withdrawals
        $totalWithdrawals = \App\Models\Withdrawal::where('courier_id', $courier->id)
            ->where('status', 'completed')
            ->sum('amount');
        $pendingWithdrawals = \App\Models\Withdrawal::where('courier_id', $courier->id)
            ->whereIn('status', ['pending', 'approved'])
            ->sum('amount');

        // Saldo: gunakan wallet bila sudah punya saldo, jika tidak hitung dari pendapatan - penarikan.
        $wallet = \App\Models\Wallet::where('courier_id', $courier->id)->first();
        $computedBalance = $totalEarnings - $totalWithdrawals - $pendingWithdrawals;
        $balance = ($wallet && (float) $wallet->available_balance > 0)
            ? (float) $wallet->available_balance
            : max($computedBalance, 0);

        // Aktivitas terbaru (pendapatan order + penarikan dana), digabung dan diurutkan terbaru dulu.
        $recentOrders = (clone $delivered)->latest('delivered_at')->limit(50)->get();
        $recentWithdrawals = \App\Models\Withdrawal::where('courier_id', $courier->id)
            ->latest('created_at')
            ->limit(50)
            ->get();

        $activities = [];

        foreach ($recentOrders as $order) {
            $activities[] = [
                'at' => $order->delivered_at ? $order->delivered_at->format('Y-m-d H:i:s') : null,
                'type' => 'income',
                'title' => 'Pengantaran #' . $order->order_number,
                'amount' => round($order->price * 0.9, 2),
                'time' => $order->delivered_at ? $order->delivered_at->format('H:i') : '-',
                'date_label' => $this->dateLabel($order->delivered_at),
                'status' => 'Pesanan selesai',
            ];
        }

        foreach ($recentWithdrawals as $withdrawal) {
            $activities[] = [
                'at' => $withdrawal->created_at->format('Y-m-d H:i:s'),
                'type' => 'withdrawal',
                'title' => 'Penarikan Dana',
                'amount' => -1 * (float) $withdrawal->amount,
                'time' => $withdrawal->created_at->format('H:i'),
                'date_label' => $this->dateLabel($withdrawal->created_at),
                'status' => $this->withdrawalStatusLabel($withdrawal->status),
            ];
        }

        usort($activities, function ($a, $b) {
            return strcmp($b['at'] ?? '', $a['at'] ?? '');
        });

        return response()->json([
            'success' => true,
            'data' => [
                'today' => round($todayEarnings),
                'week' => round($weekEarnings),
                'month' => round($monthEarnings),
                'total' => round($totalEarnings),
                'balance' => round($balance),
                'pending_balance' => round((float) ($wallet->pending_balance ?? 0)),
                'today_orders' => $todayOrders,
                'total_withdrawals' => round($totalWithdrawals),
                'recent_activity' => array_slice($activities, 0, 20),
            ],
        ]);
    }

    /**
     * Short human label for an activity date.
     */
    private function dateLabel($dt)
    {
        if (!$dt) return '-';
        if ($dt->isToday()) return 'HARI INI';
        if ($dt->isYesterday()) return 'KEMARIN';
        return $dt->format('d M');
    }

    /**
     * Indonesian label for withdrawal status.
     */
    private function withdrawalStatusLabel($status)
    {
        $labels = [
            'completed' => 'Berhasil',
            'approved' => 'Disetujui',
            'pending' => 'Menunggu',
            'rejected' => 'Ditolak',
            'cancelled' => 'Dibatalkan',
        ];
        return $labels[$status] ?? ucfirst((string) $status);
    }

    /**
     * Get courier profile details and stats for mobile app.
     * GET /api/courier/profile
     */
    public function profile(Request $request)
    {
        $user = $request->user();
        $courier = $user->courier;

        if (!$courier) {
            return response()->json([
                'success' => false,
                'message' => 'Profil kurir tidak ditemukan.',
            ], 404);
        }

        // Calculate total shipments (delivered)
        $totalShipments = \App\Models\Order::where('courier_id', $courier->id)
            ->where('status', 'delivered')
            ->count();

        // Total routes (all orders assigned)
        $totalRoutes = \App\Models\Order::where('courier_id', $courier->id)
            ->count();

        // Account age (days + months)
        $createdAt = $courier->created_at;
        $days = $createdAt ? $createdAt->diffInDays(now()) : 0;
        $months = $createdAt ? $createdAt->diffInMonths(now()) : 0;
        $remainingDays = $days - ($months * 30);
        $accountAge = $months > 0 ? "$months Bulan $remainingDays Hari" : "$days Hari";

        return response()->json([
            'success' => true,
            'data' => [
                'user' => [
                    'id' => $user->id,
                    'name' => $user->name,
                    'email' => $user->email,
                    'phone' => $courier->phone ?? $user->phone,
                    'photo' => $courier->photo,
                ],
                'courier_details' => [
                    'id' => $courier->id,
                    'nik' => $courier->nik,
                    'phone' => $courier->phone ?? $user->phone,
                    'address' => $courier->address ?? $user->address ?? '',
                    'city' => $courier->city ?? $user->city ?? '',
                    'vehicle_type' => $courier->vehicle_type,
                    'vehicle_brand' => $courier->vehicle_brand,
                    'vehicle_model' => $courier->vehicle_model,
                    'vehicle_year' => $courier->vehicle_year,
                    'vehicle_color' => $courier->vehicle_color,
                    'vehicle_plate' => $courier->vehicle_plate,
                    'is_verified' => $courier->is_verified,
                    'is_active' => $courier->is_active,
                ],
                'stats' => [
                    'total_shipments' => $totalShipments,
                    'total_ratings' => $totalRoutes, // Using total routes as rating count for now
                    'rating' => '4.8', // Static for now, can add rating system later
                    'account_age' => $accountAge,
                    'total_routes' => $totalRoutes,
                ]
            ],
        ]);
    }

    /**
     * Update courier profile (name, phone, vehicle info, etc.)
     */
    public function updateProfile(Request $request)
    {
        $user = $request->user();
        $courier = $user->courier;

        if (!$courier) {
            return response()->json([
                'success' => false,
                'message' => 'Profil kurir tidak ditemukan.',
            ], 404);
        }

        $validated = $request->validate([
            'name' => 'sometimes|string|max:255',
            'phone' => 'sometimes|string|max:20',
            'email' => 'sometimes|email|max:255',
            'nik' => 'sometimes|string|max:20',
            'address' => 'sometimes|string|max:500',
            'city' => 'sometimes|string|max:100',
            'vehicle_type' => 'sometimes|string|max:50',
            'vehicle_brand' => 'sometimes|string|max:100',
            'vehicle_model' => 'sometimes|string|max:100',
            'vehicle_year' => 'sometimes|string|max:4',
            'vehicle_color' => 'sometimes|string|max:100',
            'vehicle_plate' => 'sometimes|string|max:20',
            'photo' => 'sometimes|image|max:5120',
        ]);

        // Update user name/email if provided
        if (isset($validated['name'])) {
            $user->update(['name' => $validated['name']]);
        }
        if (isset($validated['email'])) {
            $user->update(['email' => $validated['email']]);
        }

        // Handle photo upload
        if ($request->hasFile('photo')) {
            $path = $request->file('photo')->store('courier-photos', 'public');
            $courier->update(['photo' => $path]);
        }

        // Update courier fields
        $courierFields = ['phone', 'nik', 'address', 'city', 'vehicle_type', 'vehicle_brand', 'vehicle_model', 'vehicle_year', 'vehicle_color', 'vehicle_plate'];
        $updateData = [];
        foreach ($courierFields as $field) {
            if (array_key_exists($field, $validated)) {
                $updateData[$field] = $validated[$field];
            }
        }

        if (!empty($updateData)) {
            $courier->update($updateData);
        }

        return response()->json([
            'success' => true,
            'message' => 'Profil berhasil diperbarui.',
        ]);
    }
}
