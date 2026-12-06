<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Shipment;
use App\Services\TrackingService;
use App\Support\VehicleCapacity;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use App\Services\ShipmentNotificationService;
use Milon\Barcode\Facades\DNS2DFacade;

class ShipmentController extends Controller
{
    protected TrackingService $trackingService;

    protected ShipmentNotificationService $notificationService;

    protected \App\Services\PaymentCancellationService $paymentCancellation;

    public function __construct(
        TrackingService $trackingService,
        ShipmentNotificationService $notificationService,
        \App\Services\PaymentCancellationService $paymentCancellation
    ) {
        $this->trackingService = $trackingService;
        $this->notificationService = $notificationService;
        $this->paymentCancellation = $paymentCancellation;
    }

    /**
     * Create a new shipment request from the Flutter app.
     * POST /api/shipments
     */
    public function store(Request $request)
    {
        $authUser = $request->user('sanctum') ?? $request->user();

        $validator = Validator::make($request->all(), [
            'customer_name'       => ($authUser && trim((string) $authUser->name) !== '') ? 'nullable|string|max:255' : 'required|string|max:255',
            'customer_phone'      => ($authUser && trim((string) ($authUser->phone ?? '')) !== '') ? 'nullable|string|max:20' : 'nullable|string|max:20',
            'sender_name'         => 'nullable|string|max:255',
            'pickup_contact_name' => 'nullable|string|max:255',
            'sender_phone'        => 'required|string|max:20',
            'sender_address'      => 'required|string',
            'receiver_name'       => 'required|string|max:255',
            'receiver_phone'      => 'required|string|max:20',
            'receiver_address'    => 'required|string',
            'package_weight'      => 'required|numeric|min:0.01',
            'courier_code'        => 'required|string',
            'courier_name'        => 'required|string',
            'courier_service'     => 'required|string',
            'shipping_cost'       => 'required|integer|min:0',
            'total_cost'          => 'required|integer|min:0',
            'payment_method'      => 'nullable|in:COD,TUNAI,VA,QRIS',
            'vehicle_type'        => ['nullable', 'string', 'in:' . implode(',', VehicleCapacity::validationTokens())],
            'vehicle'             => ['nullable', 'string', 'in:' . implode(',', VehicleCapacity::validationTokens())],
            'length'              => 'nullable|numeric|min:0',
            'width'               => 'nullable|numeric|min:0',
            'height'              => 'nullable|numeric|min:0',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'message' => 'Validasi gagal.',
                'errors'  => $validator->errors(),
            ], 422);
        }

        $requestedVehicle = $request->input('vehicle_type')
            ?? $request->input('vehicle')
            ?? (VehicleCapacity::isVehicleKey((string) $request->courier_code) ? $request->courier_code : null);

        if ($requestedVehicle !== null) {
            $canonicalVehicle = VehicleCapacity::normalize((string) $requestedVehicle);
            if ($canonicalVehicle !== null) {
                $capacityCheck = VehicleCapacity::validateCapacity(
                    $canonicalVehicle,
                    (float) $request->package_weight,
                    (float) ($request->length ?? 0),
                    (float) ($request->width ?? 0),
                    (float) ($request->height ?? 0),
                );
                if (!$capacityCheck['valid']) {
                    return response()->json([
                        'success'             => false,
                        'error_code'          => 'VEHICLE_CAPACITY_EXCEEDED',
                        'message'             => $capacityCheck['reason'],
                        'recommended_vehicle' => $capacityCheck['recommended_vehicle'],
                        'recommended_name'    => $capacityCheck['recommended_name'],
                        'errors'              => [
                            'vehicle' => [$capacityCheck['reason']],
                        ],
                    ], 422);
                }
            }
        }

        // Identitas pemilik pesanan selalu mengambil nama akun Customer yang sedang login
        // (tidak boleh tertimpa oleh nama kontak penjemputan).
        $authOwnerName = trim((string) ($authUser?->name ?? ''));
        $ownerName = $authOwnerName !== ''
            ? $authOwnerName
            : (trim((string) $request->input('customer_name', '')) ?: trim((string) $request->input('sender_name', '')) ?: 'Pengirim');

        $authOwnerPhone = trim((string) ($authUser?->phone ?? ''));
        $ownerPhone = $authOwnerPhone !== ''
            ? $authOwnerPhone
            : (trim((string) $request->input('customer_phone', '')) ?: trim((string) $request->input('sender_phone', '')));

        // Nama kontak penjemputan bersifat opsional; jika kosong, otomatis memakai nama pemilik akun.
        $rawPickupContact = trim((string) $request->input('pickup_contact_name', ''));
        if ($rawPickupContact !== '') {
            $pickupContactName = $rawPickupContact;
        } elseif ($request->exists('pickup_contact_name')) {
            $pickupContactName = $ownerName;
        } else {
            $legacySender = trim((string) $request->input('sender_name', ''));
            $pickupContactName = $legacySender !== '' ? $legacySender : $ownerName;
        }

        $paymentMethod = $request->payment_method;

        // COD/TUNAI: status langsung confirmed (bayar nanti)
        // VA/QRIS: status pending (tunggu pembayaran online)
        $initialStatus = in_array($paymentMethod, ['COD', 'TUNAI']) ? 'confirmed' : 'pending';

        $pickupScheduledAt = null;
        if (!empty($request->pickup_scheduled_at)) {
            $pickupScheduledAt = \Carbon\Carbon::parse($request->pickup_scheduled_at, 'Asia/Jakarta')->timezone('Asia/Jakarta');
        }

        $shipmentPayload = [
            'user_id'             => $authUser?->id,
            'customer_name'       => $ownerName,
            'customer_phone'      => $ownerPhone,
            'sender_name'         => $pickupContactName,
            'sender_phone'        => $request->sender_phone,
            'sender_address'      => $request->sender_address,
            'sender_latitude'     => $request->sender_latitude,
            'sender_longitude'    => $request->sender_longitude,
            'origin_name'         => $request->origin_name,
            'origin_id'           => $request->origin_id,
            'receiver_name'       => $request->receiver_name,
            'receiver_phone'      => $request->receiver_phone,
            'receiver_address'    => $request->receiver_address,
            'receiver_latitude'   => $request->receiver_latitude,
            'receiver_longitude'  => $request->receiver_longitude,
            'destination_name'    => $request->destination_name,
            'destination_id'      => $request->destination_id,
            'package_description' => $request->package_description,
            'package_weight'      => $request->package_weight,
            'courier_code'        => $request->courier_code,
            'courier_name'        => $request->courier_name,
            'courier_service'     => $request->courier_service,
            'vehicle'             => VehicleCapacity::resolve($request->input('vehicle_type') ?? $request->input('vehicle') ?? $request->courier_code),
            'length'              => $request->length,
            'width'               => $request->width,
            'height'              => $request->height,
            'volume'              => $request->volume,
            'scheduled_pickup'    => $request->boolean('scheduled_pickup'),
            'pickup_time'         => $request->pickup_time,
            'pickup_scheduled_at' => $pickupScheduledAt,
            'estimated_delivery'  => $request->estimated_delivery,
            'etd'                 => $request->etd,
            'shipping_cost'       => $request->shipping_cost,
            'insurance'           => $request->boolean('insurance'),
            'wood_packing'        => $request->boolean('wood_packing'),
            'total_cost'          => $request->total_cost,
            'notes'               => $request->notes,
            'payment_method'      => $paymentMethod,
            'status'              => $initialStatus,
        ];

        if (\Illuminate\Support\Facades\Schema::hasColumn('shipments', 'pickup_contact_name')) {
            $shipmentPayload['pickup_contact_name'] = $pickupContactName;
        }

        $shipment = Shipment::create($shipmentPayload);

        // Riwayat pelacakan
        $paymentDescs = [
            'COD'   => 'Pesanan dibuat. Pembayaran Cash on Delivery (COD).',
            'TUNAI' => 'Pesanan dibuat. Pembayaran tunai saat pickup.',
            'VA'    => 'Pesanan dibuat. Menunggu pembayaran via Virtual Account.',
            'QRIS'  => 'Pesanan dibuat. Menunggu pembayaran via QRIS.',
        ];
        $desc = $paymentDescs[$paymentMethod] ?? 'Pesanan berhasil dibuat.';
        $this->trackingService->createStatusHistory($shipment, 'pending', null, null, null, null, $desc);

        // Jika COD/TUNAI, langsung buat riwayat confirmed juga
        if ($initialStatus === 'confirmed') {
            $this->trackingService->createStatusHistory(
                $shipment, 'confirmed', null, null, null, null,
                $paymentMethod === 'COD'
                    ? 'Pesanan dikonfirmasi. Pembayaran saat pengiriman (COD).'
                    : 'Pesanan dikonfirmasi. Pembayaran tunai saat pickup.'
            );
        }

        // Kirim notifikasi WhatsApp otomatis ke pengirim
        $this->notificationService->sendOrderSuccessNotification($shipment);

        return response()->json([
            'success' => true,
            'message' => 'Permintaan pengiriman berhasil dibuat.',
            'data'    => $shipment->fresh(),
        ], 201);
    }

    /**
     * Get shipment history for the authenticated user.
     * GET /api/shipments
     */
    public function index(Request $request)
    {
        $user = $request->user('sanctum') ?? $request->user();
        if (!$user) {
            return response()->json([
                'success' => false,
                'message' => 'Unauthorized',
            ], 401);
        }

        $relations = ['user', 'order.courier.user'];
        $hasReviewsTable = \Illuminate\Support\Facades\Schema::hasTable('courier_reviews');
        if ($hasReviewsTable) {
            $relations[] = 'review';
            $relations[] = 'order.review';
        }

        $query = Shipment::with($relations)->latest();

        $query->where(function ($q) use ($user) {
            $q->where('user_id', $user->id);
            $userPhone = trim((string) ($user->phone ?? ''));
            if ($userPhone !== '') {
                $q->orWhere(function ($legacy) use ($userPhone) {
                    $legacy->whereNull('user_id')
                        ->where('customer_phone', $userPhone);
                });
            }
        });

        if ($request->filled('status') && strtolower((string) $request->status) !== 'all') {
            $statuses = array_values(array_filter(array_map('trim', explode(',', (string) $request->status))));
            if ($statuses !== []) {
                $query->whereIn('status', $statuses);
            }
        }

        if ($request->filled('search')) {
            $term = '%' . trim((string) $request->search) . '%';
            $query->where(function ($sq) use ($term) {
                $sq->where('tracking_number', 'like', $term)
                    ->orWhere('shipment_number', 'like', $term)
                    ->orWhere('receiver_name', 'like', $term)
                    ->orWhere('sender_name', 'like', $term);
                if (\Illuminate\Support\Facades\Schema::hasColumn('shipments', 'pickup_contact_name')) {
                    $sq->orWhere('pickup_contact_name', 'like', $term);
                }
            });
        }

        $perPage = min(50, max(1, (int) $request->integer('per_page', 15)));
        $shipments = $query->paginate($perPage);

        $shipments->setCollection(
            $shipments->getCollection()->map(fn (Shipment $s) => $this->serializeShipmentForCustomer($s, $hasReviewsTable))
        );

        return response()->json([
            'success' => true,
            'data'    => $shipments,
        ]);
    }

    /**
     * Format satu shipment secara konsisten untuk halaman riwayat & detail Customer.
     */
    private function serializeShipmentForCustomer(Shipment $shipment, bool $hasReviewsTable): array
    {
        $data = $shipment->toArray();
        $order = $shipment->relationLoaded('order') ? $shipment->order : null;
        $courier = $order?->courier;

        $data['order_owner_name'] = $shipment->order_owner_name;
        $data['pickup_contact_name'] = $shipment->pickup_contact_name;
        $data['order_id'] = $order?->id;
        $data['picked_up_at'] = $order?->picked_up_at?->toIso8601String();
        $data['delivered_at'] = $order?->delivered_at?->toIso8601String();

        if ($courier) {
            $cName = $courier->user?->name ?? $courier->name ?? 'Kurir';
            $cPhone = $courier->phone ?? $courier->user?->phone;
            $cPhoto = $courier->photo
                ? (str_starts_with($courier->photo, 'http') ? $courier->photo : url('storage/' . $courier->photo))
                : null;
            $data['courier_id'] = $courier->id;
            $data['courier_name'] = $cName;
            $data['courier_phone'] = $cPhone;
            $data['courier_photo'] = $cPhoto;
            $data['courier_rating_avg'] = $courier->rating_avg !== null ? (float) $courier->rating_avg : null;
            $data['courier_rating_count'] = (int) ($courier->rating_count ?? 0);
            $data['courier'] = [
                'id'           => $courier->id,
                'name'         => $cName,
                'phone'        => $cPhone,
                'photo'        => $cPhoto,
                'rating_avg'   => $courier->rating_avg !== null ? (float) $courier->rating_avg : null,
                'rating_count' => (int) ($courier->rating_count ?? 0),
            ];
        } elseif (!empty($data['courier_name']) && VehicleCapacity::isVehicleKey((string) $data['courier_name'])) {
            // Belum ada kurir manusia yang ditugaskan (field courier_name lama menyimpan jenis kendaraan)
            $data['assigned_courier_name'] = null;
        }

        $data['vehicle'] = VehicleCapacity::resolve($data['vehicle'] ?? $data['courier_code'] ?? null);
        $data['vehicle_display_name'] = $shipment->vehicle_display_name;

        $review = null;
        if ($hasReviewsTable) {
            $review = $shipment->relationLoaded('review') ? $shipment->review : null;
            if (!$review && $order && $order->relationLoaded('review')) {
                $review = $order->review;
            }
        }

        $isDelivered = strtolower((string) $shipment->status) === 'delivered'
            || ($order && strtolower((string) $order->status) === 'delivered');

        $data['has_review'] = $review !== null;
        $data['can_review'] = $isDelivered && $courier !== null && $review === null;
        $data['review'] = $review ? $review->toApiArray(false) : null;

        unset($data['order'], $data['user']);

        return $data;
    }

    /**
     * Get details of a single shipment.
     * GET /api/shipments/{id}
     */
    public function show(Request $request, Shipment $shipment)
    {
        $user = $request->user('sanctum') ?? $request->user();
        $order = \App\Models\Order::with('courier.user')->where('order_number', $shipment->shipment_number)->first();

        if (!$shipment->isContactAccessibleBy($user, $order)) {
            return response()->json([
                'success' => false,
                'message' => 'Anda tidak memiliki hak akses untuk melihat detail pesanan ini.',
            ], 403);
        }

        $hasReviewsTable = \Illuminate\Support\Facades\Schema::hasTable('courier_reviews');
        $shipment->loadMissing('user');
        if ($order) {
            $shipment->setRelation('order', $order);
        }
        if ($hasReviewsTable) {
            $shipment->loadMissing('review');
            if ($order) {
                $order->loadMissing('review');
            }
        }

        $data = $this->serializeShipmentForCustomer($shipment, $hasReviewsTable);
        $courierId = $order?->courier_id;
        if (!$courierId) {
            $lastLog = $shipment->logs()->whereNotNull('courier_id')->latest()->first();
            if ($lastLog) {
                $courierId = $lastLog->courier_id;
            }
        }

        if ($courierId && empty($data['courier'])) {
            $courier = \App\Models\Courier::with('user')->find($courierId);
            if ($courier) {
                $cName = $courier->user->name ?? $courier->name ?? 'Kurir';
                $cPhone = $courier->phone ?? $courier->user?->phone;
                $cPhoto = $courier->photo
                    ? (str_starts_with($courier->photo, 'http') ? $courier->photo : url('storage/' . $courier->photo))
                    : null;
                $data['courier_id'] = $courier->id;
                $data['courier_name'] = $cName;
                $data['courier_phone'] = $cPhone;
                $data['courier_photo'] = $cPhoto;
                $data['courier'] = [
                    'id'           => $courier->id,
                    'name'         => $cName,
                    'phone'        => $cPhone,
                    'photo'        => $cPhoto,
                    'rating_avg'   => $courier->rating_avg !== null ? (float) $courier->rating_avg : null,
                    'rating_count' => (int) ($courier->rating_count ?? 0),
                ];
            }
        }

        $data['contacts_authorized'] = true;

        return response()->json([
            'success' => true,
            'data'    => $data,
        ]);
    }

    /**
     * Track a shipment by its number (legacy).
     * GET /api/shipments/track/{number}
     */
    public function track(Request $request, $number)
    {
        $shipment = Shipment::where('shipment_number', $number)
            ->orWhere('tracking_number', $number)
            ->with(['logs' => function ($query) {
                $query->latest();
            }])
            ->first();

        if (!$shipment) {
            return response()->json([
                'success' => false,
                'message' => 'Nomor resi tidak ditemukan.',
            ], 404);
        }

        $user = $request->user('sanctum') ?? $request->user();
        $order = \App\Models\Order::where('order_number', $shipment->shipment_number)->first();
        $authorized = $shipment->isContactAccessibleBy($user, $order);

        // Sumber lokasi pemesanan (pengiriman → penerima).
        // Bila koordinat/alamat shipment kosong, ambil dari Order terkait
        // agar peta menampilkan lokasi yang benar.
        $originLat = $shipment->sender_latitude;
        $originLng = $shipment->sender_longitude;
        $destLat   = $shipment->receiver_latitude;
        $destLng   = $shipment->receiver_longitude;
        $originAddress = $shipment->sender_address;
        $destAddress   = $shipment->receiver_address;

        if (($originLat === null || $destLat === null) ||
            ($originAddress === null || $destAddress === null)) {
            if ($order) {
                $originAddress = $originAddress ?? $order->pickup_address;
                $destAddress   = $destAddress   ?? $order->delivery_address;
                if ($originLat === null) {
                    $originLat = $order->pickup_latitude;
                    $originLng = $order->pickup_longitude;
                }
                if ($destLat === null) {
                    $destLat = $order->delivery_latitude;
                    $destLng = $order->delivery_longitude;
                }
            }
        }

        $data = $shipment->toArray();
        // Jamin field lokasi terisi dari sumber pemesanan.
        $data['sender_address']   = $originAddress;
        $data['receiver_address'] = $destAddress;
        $data['sender_latitude']  = $originLat;
        $data['sender_longitude'] = $originLng;
        $data['receiver_latitude']  = $destLat;
        $data['receiver_longitude'] = $destLng;

        // Perkaya info kurir jika pesanan sudah diambil kurir
        $courierId = null;
        if ($order && $order->courier_id) {
            $courierId = $order->courier_id;
        } else {
            $lastLog = $shipment->logs()->whereNotNull('courier_id')->latest()->first();
            if ($lastLog) {
                $courierId = $lastLog->courier_id;
            }
        }

        if ($courierId) {
            $courier = \App\Models\Courier::with('user')->find($courierId);
            if ($courier) {
                $cPhoto = $courier->photo
                    ? (str_starts_with($courier->photo, 'http') ? $courier->photo : url('storage/' . $courier->photo))
                    : null;
                $cName = $courier->user->name ?? $courier->name ?? 'Kurir';
                $brandModel = trim(($courier->vehicle_brand ?? '') . ' ' . ($courier->vehicle_model ?? ''));
                $vDesc = !empty($brandModel) && !empty($courier->vehicle_plate)
                    ? "{$brandModel} • {$courier->vehicle_plate}"
                    : (!empty($brandModel) ? $brandModel : ($courier->vehicle_plate ?? ''));

                $cPhone = $authorized ? ($courier->phone ?? $courier->user?->phone) : null;

                $data['courier_name'] = $cName;
                $data['courier_phone'] = $cPhone;
                $data['courier_photo'] = $cPhoto;
                $data['courier_avatar'] = $cPhoto;
                $data['courier_vehicle_brand'] = $courier->vehicle_brand;
                $data['courier_vehicle_model'] = $courier->vehicle_model;
                $data['courier_vehicle_plate'] = $courier->vehicle_plate;
                $data['vehicle_brand'] = $courier->vehicle_brand;
                $data['vehicle_model'] = $courier->vehicle_model;
                $data['vehicle_plate'] = $courier->vehicle_plate;
                $data['courier'] = [
                    'id'                  => $courier->id,
                    'name'                => $cName,
                    'phone'               => $cPhone,
                    'photo'               => $cPhoto,
                    'photo_url'           => $cPhoto,
                    'avatar'              => $cPhoto,
                    'vehicle_type'        => $courier->vehicle_type ?? 'motor',
                    'vehicle_brand'       => $courier->vehicle_brand,
                    'vehicle_model'       => $courier->vehicle_model,
                    'vehicle_plate'       => $courier->vehicle_plate,
                    'plate_number'        => $courier->vehicle_plate,
                    'vehicle_description' => $vDesc,
                ];
                if (!empty($vDesc)) {
                    $data['vehicle'] = $vDesc;
                }
            }
        }

        if (!$authorized) {
            $data['customer_phone'] = null;
            $data['sender_phone'] = null;
            $data['receiver_phone'] = null;
            $data['courier_phone'] = null;
        }
        $data['contacts_authorized'] = $authorized;

        $normalizedTimeline = $this->trackingService->buildNormalizedTimeline($shipment, $order, $authorized, 'customer');
        $data['timeline'] = $normalizedTimeline;
        $data['logs'] = $normalizedTimeline;

        return response()->json([
            'success' => true,
            'data'    => $data,
        ]);
    }

    /**
     * Get detailed tracking data for customer.
     * GET /api/shipments/{tracking_number}/tracking
     */
    public function tracking(Request $request, $trackingNumber)
    {
        $user = $request->user('sanctum') ?? $request->user();
        $trackingData = $this->trackingService->getTrackingData($trackingNumber, $user);

        if (!$trackingData) {
            return response()->json([
                'success' => false,
                'message' => 'Nomor resi tidak ditemukan.',
            ], 404);
        }

        return response()->json([
            'success' => true,
            'data'    => $trackingData,
        ]);
    }

    /**
     * Get shipment counts by status.
     * GET /api/shipments/stats
     */
    public function stats(Request $request)
    {
        $user = $request->user();
        if (!$user) {
            return response()->json(['success' => false, 'message' => 'Unauthorized'], 401);
        }

        $query = Shipment::where(function ($q) use ($user) {
            $q->where('user_id', $user->id);
            $userPhone = trim((string) ($user->phone ?? ''));
            if ($userPhone !== '') {
                $q->orWhere(function ($legacy) use ($userPhone) {
                    $legacy->whereNull('user_id')
                        ->where('customer_phone', $userPhone);
                });
            }
        });

        $stats = [
            'pending'     => (clone $query)->where('status', 'pending')->count(),
            'confirmed'   => (clone $query)->where('status', 'confirmed')->count(),
            'assigned'    => (clone $query)->where('status', 'assigned')->count(),
            'picking_up'  => (clone $query)->where('status', 'picking_up')->count(),
            'picked_up'   => (clone $query)->where('status', 'picked_up')->count(),
            'delivering'  => (clone $query)->where('status', 'delivering')->count(),
            'delivered'   => (clone $query)->where('status', 'delivered')->count(),
            'cancelled'   => (clone $query)->where('status', 'cancelled')->count(),
        ];

        return response()->json([
            'success' => true,
            'data'    => $stats,
        ]);
    }

    /**
     * Confirm payment.
     * POST /api/shipments/{shipment}/confirm-payment
     *
     * Flow:
     * - VA/QRIS: Customer bayar online, konfirmasi saat buat order
     * - COD: Bayar tunai saat kurir mengantar (dikonfirmasi kurir)
     * - TUNAI: Bayar tunai saat pickup (dikonfirmasi kurir)
     */
    public function confirmPayment(Request $request, Shipment $shipment)
    {
        $validator = Validator::make($request->all(), [
            'payment_method' => 'required|in:COD,TUNAI,VA,QRIS',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'message' => 'Validasi gagal.',
                'errors'  => $validator->errors(),
            ], 422);
        }

        $paymentMethod = $request->payment_method;

        // ── VA/QRIS: Konfirmasi di awal (saat buat order) ──
        if (in_array($paymentMethod, ['VA', 'QRIS'])) {
            if ($shipment->status !== 'pending') {
                return response()->json([
                    'success' => false,
                    'message' => 'Pesanan ini sudah diproses.',
                ], 400);
            }

            $shipment->update([
                'status' => 'confirmed',
                'payment_method' => $paymentMethod,
            ]);

            $desc = $paymentMethod === 'VA'
                ? 'Pembayaran via Virtual Account berhasil.'
                : 'Pembayaran via QRIS berhasil.';

            $this->trackingService->createStatusHistory(
                $shipment, 'confirmed', null, null, null, null, $desc
            );

            return response()->json([
                'success' => true,
                'message' => 'Pembayaran ' . $paymentMethod . ' dikonfirmasi.',
                'data'    => $shipment->fresh(),
            ]);
        }

        // ── COD/TUNAI: Bisa dari pending (saat buat order) ──
        // Jika status pending, langsung confirmed (bayar nanti)
        // Jika status delivering/delivered, tandai pembayaran diterima
        if ($shipment->status === 'pending') {
            // Saat customer pilih COD/TUNAI di payment method screen
            $shipment->update([
                'status' => 'confirmed',
                'payment_method' => $paymentMethod,
            ]);

            $desc = $paymentMethod === 'COD'
                ? 'Pesanan dikonfirmasi. Pembayaran Cash on Delivery (COD).'
                : 'Pesanan dikonfirmasi. Pembayaran tunai saat pickup.';

            $this->trackingService->createStatusHistory(
                $shipment, 'confirmed', null, null, null, null, $desc
            );

            return response()->json([
                'success' => true,
                'message' => 'Pesanan dikonfirmasi. Pembayaran ' . $paymentMethod . ' saat pengiriman.',
                'data'    => $shipment->fresh(),
            ]);
        }

        // Jika sudah delivering/delivered, tandai pembayaran diterima
        $shipment->update([
            'payment_method' => $paymentMethod,
        ]);

        $desc = $paymentMethod === 'COD'
            ? 'Pembayaran COD berhasil diterima kurir.'
            : 'Pembayaran tunai berhasil diterima kurir.';

        $this->trackingService->createStatusHistory(
            $shipment, $shipment->status, null, null, null, null, $desc
        );

        return response()->json([
            'success' => true,
            'message' => 'Pembayaran ' . $paymentMethod . ' berhasil.',
            'data'    => $shipment->fresh(),
        ]);
    }

    /**
     * Get QR Code image (PNG) for a shipment.
     * GET /api/shipments/{number}/qrcode.png
     */
    public function qrcode($number)
    {
        $shipment = Shipment::where('tracking_number', $number)
            ->orWhere('shipment_number', $number)
            ->first();

        $code = $shipment ? $shipment->tracking_number : $number;
        $base64 = DNS2DFacade::getBarcodePNG($code, 'QRCODE', 10, 10);
        $image = base64_decode($base64);

        return response($image, 200, [
            'Content-Type' => 'image/png',
            'Cache-Control' => 'public, max-age=86400',
        ]);
    }

    /**
     * Resend WhatsApp order notification manually.
     * POST /api/shipments/{shipment}/send-whatsapp
     */
    public function sendWhatsapp(Request $request, Shipment $shipment)
    {
        $result = $this->notificationService->sendOrderSuccessNotification($shipment, true);
        return response()->json($result);
    }

    /**
     * Cancel a shipment directly from mobile tracking screen or customer portal.
     * POST /api/shipments/{identifier}/cancel
     *
     * Membatalkan pesanan pengiriman dengan validasi:
     * 1. Kepemilikan pesanan (user_id / nomor telepon pelanggan).
     * 2. Status pengiriman masih 'pending', 'confirmed', atau 'assigned' (sebelum pickup dimulai).
     * 3. Batas waktu minimal > 120 menit (2 jam) sebelum jadwal pickup di database (zona waktu Asia/Jakarta).
     * 4. Locking transaksi database (lockForUpdate) untuk mencegah kondisi balapan (race condition).
     */
    public function cancel(Request $request, $identifier)
    {
        return DB::transaction(function () use ($request, $identifier) {
            // 1. Cari & kunci baris shipment (id, tracking_number, atau shipment_number)
            $shipment = Shipment::where(function ($q) use ($identifier) {
                if (is_numeric($identifier)) {
                    $q->where('id', (int) $identifier);
                }
                $q->orWhere('tracking_number', $identifier)
                  ->orWhere('shipment_number', $identifier);
            })->lockForUpdate()->first();

            if (!$shipment) {
                return response()->json([
                    'success' => false,
                    'message' => 'Pesanan atau nomor resi pengiriman tidak ditemukan.',
                ], 404);
            }

            // 2. Kunci baris Order terkait jika sudah terbentuk
            $order = \App\Models\Order::where('order_number', $shipment->shipment_number)
                ->lockForUpdate()
                ->first();

            // 3. Validasi kepemilikan pesanan
            $user = $request->user('sanctum') ?? $request->user();
            $isAdmin = $user && (
                ($user->role ?? null) === 'admin'
                || (method_exists($user, 'hasRole') && $user->hasRole('admin'))
            );

            if (!$isAdmin) {
                if ($shipment->user_id !== null) {
                    if ($user) {
                        if ((int) $shipment->user_id !== (int) $user->id) {
                            return response()->json([
                                'success'    => false,
                                'error_code' => 'forbidden_ownership',
                                'message'    => 'Anda tidak memiliki hak akses untuk membatalkan pesanan milik pengguna lain.',
                            ], 403);
                        }
                    } else {
                        $reqPhone = preg_replace('/[^0-9]/', '', (string) $request->input('phone', ''));
                        $customerPhone = preg_replace('/[^0-9]/', '', (string) ($shipment->customer_phone ?? ''));
                        $senderPhone = preg_replace('/[^0-9]/', '', (string) ($shipment->sender_phone ?? ''));
                        if (!empty($reqPhone) && $reqPhone !== $customerPhone && $reqPhone !== $senderPhone) {
                            return response()->json([
                                'success'    => false,
                                'error_code' => 'forbidden_ownership',
                                'message'    => 'Anda tidak memiliki hak akses untuk membatalkan pesanan milik pengguna lain.',
                            ], 403);
                        }
                    }
                } elseif ($user) {
                    $userPhone = preg_replace('/[^0-9]/', '', (string) ($user->phone ?? ''));
                    $customerPhone = preg_replace('/[^0-9]/', '', (string) ($shipment->customer_phone ?? ''));
                    $senderPhone = preg_replace('/[^0-9]/', '', (string) ($shipment->sender_phone ?? ''));
                    if (!empty($userPhone) && !empty($customerPhone) && $userPhone !== $customerPhone && $userPhone !== $senderPhone) {
                        return response()->json([
                            'success'    => false,
                            'error_code' => 'forbidden_ownership',
                            'message'    => 'Anda tidak memiliki hak akses untuk membatalkan pesanan milik pengguna lain.',
                        ], 403);
                    }
                }
            }

            // 4. Idempotensi: jika pesanan sudah dibatalkan sebelumnya, jangan timpa data / log
            if (strtolower((string) $shipment->status) === 'cancelled') {
                return response()->json([
                    'success'           => true,
                    'already_cancelled' => true,
                    'message'           => 'Pesanan ini sudah dibatalkan sebelumnya.',
                    'data'              => $shipment,
                ], 200);
            }

            $now = \Carbon\Carbon::now('Asia/Jakarta');

            // 5. Evaluasi aturan pembatalan pelanggan (status & batas waktu > 120 menit sebelum pickup)
            if (!$isAdmin) {
                $eval = $shipment->evaluateCustomerCancellation($now, $order);
                if (!$eval['allowed']) {
                    return response()->json([
                        'success'              => false,
                        'error_code'           => $eval['reason_code'],
                        'minutes_until_pickup' => $eval['minutes_until_pickup'],
                        'message'              => $eval['message'],
                    ], 422);
                }
            }

            $cancelledBy = $isAdmin ? 'admin' : 'customer';
            $defaultReason = $isAdmin
                ? 'Pesanan dibatalkan oleh Admin City Courier.'
                : 'Pesanan dibatalkan oleh pelanggan melalui aplikasi.';
            $reason = trim((string) $request->input('reason', '')) ?: $defaultReason;
            $previousShipmentStatus = $shipment->status;

            // 6. Sinkronkan transaksi pembayaran ke iPaymu SEBELUM status diubah.
            //    Tidak ada API cancel/refund di iPaymu, jadi status resmi
            //    diambil lewat Check Transaction dan hasilnya menentukan apakah
            //    pembatalan aman dilanjutkan.
            $paymentOutcome = $this->paymentCancellation->cancelForShipment($shipment, $cancelledBy, $reason);

            if ($paymentOutcome['result'] === \App\Services\PaymentCancellationService::UNVERIFIED) {
                // Status tidak pasti → jangan ubah status apa pun (rollback).
                return response()->json([
                    'success'    => false,
                    'error_code' => 'payment_status_unknown',
                    'message'    => $paymentOutcome['message'],
                    'payment'    => $paymentOutcome['payment'],
                ], 409);
            }

            if ($paymentOutcome['result'] === \App\Services\PaymentCancellationService::REQUIRES_REFUND) {
                // Uang sudah diterima iPaymu: pembatalan = refund manual, bukan
                // pembatalan biasa. Pesanan tidak diubah.
                return response()->json([
                    'success'    => false,
                    'error_code' => 'payment_already_paid',
                    'message'    => $paymentOutcome['message'],
                    'payment'    => $paymentOutcome['payment'],
                ], 422);
            }

            // 7. Update status & metadata pembatalan pada Shipment
            $shipment->update([
                'status'                => 'cancelled',
                'cancelled_at'          => $now,
                'cancelled_by'          => $cancelledBy,
                'cancellation_reason'   => $reason,
                'cancelled_from_status' => $previousShipmentStatus,
            ]);

            // 8. Sinkronkan pembatalan ke Order terkait (agar hilang dari daftar aktif kurir)
            $courierId = null;
            if ($order) {
                $courierId = $order->courier_id;
                $previousOrderStatus = $order->status;
                $order->update([
                    'status'                => 'cancelled',
                    'cancelled_at'          => $now,
                    'cancelled_by'          => $cancelledBy,
                    'cancellation_reason'   => $reason,
                    'cancelled_from_status' => $previousOrderStatus,
                ]);

                if ($courierId) {
                    $lockedCourier = \App\Models\Courier::where('id', $courierId)->lockForUpdate()->first();
                    if ($lockedCourier) {
                        app(\App\Services\CourierAvailabilityService::class)->syncPersistedStatus($lockedCourier);
                    }
                }
            } else {
                $lastLog = $shipment->logs()->whereNotNull('courier_id')->latest()->first();
                if ($lastLog) {
                    $courierId = $lastLog->courier_id;
                }
            }

            // 9. Catat riwayat pembatalan ke shipment_logs
            $actorLabel = $isAdmin ? 'Admin' : 'Pelanggan';
            $this->trackingService->createStatusHistory(
                $shipment,
                'cancelled',
                $courierId,
                null,
                null,
                null,
                "Pesanan dibatalkan oleh {$actorLabel} (status sebelumnya: {$previousShipmentStatus}). Alasan: {$reason}"
            );

            return response()->json([
                'success' => true,
                'message' => $paymentOutcome['result'] === \App\Services\PaymentCancellationService::NO_PAYMENT
                    ? 'Pesanan berhasil dibatalkan.'
                    : $paymentOutcome['message'],
                'payment' => $paymentOutcome['payment'],
                'data'    => $shipment->fresh(),
            ], 200);
        });
    }
}
