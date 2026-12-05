<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Courier;
use App\Models\CourierReview;
use App\Models\Order;
use App\Models\Shipment;
use App\Modules\Chat\Support\PhoneNumberNormalizer;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

class ReviewController extends Controller
{
    /**
     * Customer mengirimkan ulasan & rating (1–5) untuk kurir setelah pesanan selesai.
     * POST /api/shipments/{shipment}/review
     */
    public function store(Request $request, Shipment $shipment): JsonResponse
    {
        $user = $request->user('sanctum') ?? $request->user();
        if (! $user) {
            return response()->json([
                'success' => false,
                'message' => 'Silakan login terlebih dahulu untuk memberikan ulasan.',
            ], 401);
        }

        if (! $this->isShipmentOwnedByCustomer($shipment, $user)) {
            return response()->json([
                'success' => false,
                'error_code' => 'forbidden_ownership',
                'message' => 'Anda hanya dapat memberikan ulasan pada pesanan milik Anda sendiri.',
            ], 403);
        }

        $validator = Validator::make($request->all(), [
            'rating' => ['required', 'integer', 'min:1', 'max:5'],
            'comment' => ['nullable', 'string', 'max:1000'],
        ], [
            'rating.required' => 'Rating bintang wajib diisi.',
            'rating.integer' => 'Rating harus berupa angka bulat antara 1 sampai 5.',
            'rating.min' => 'Rating minimal adalah 1 bintang.',
            'rating.max' => 'Rating maksimal adalah 5 bintang.',
            'comment.max' => 'Komentar maksimal 1000 karakter.',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'error_code' => 'validation_failed',
                'message' => $validator->errors()->first() ?: 'Validasi ulasan gagal.',
                'errors' => $validator->errors(),
            ], 422);
        }

        $comment = trim((string) $request->input('comment', ''));

        return DB::transaction(function () use ($shipment, $user, $request, $comment) {
            $lockedShipment = Shipment::where('id', $shipment->id)->lockForUpdate()->firstOrFail();
            $order = Order::where('order_number', $lockedShipment->shipment_number)->lockForUpdate()->first();

            // 1. Validasi pesanan benar-benar selesai (delivered)
            $shipmentDelivered = strtolower((string) $lockedShipment->status) === 'delivered';
            $orderDelivered = $order === null || strtolower((string) $order->status) === 'delivered';

            if (! $shipmentDelivered || ! $orderDelivered) {
                return response()->json([
                    'success' => false,
                    'error_code' => 'order_not_completed',
                    'message' => 'Ulasan hanya dapat diberikan setelah pengiriman selesai.',
                ], 422);
            }

            // 2. Pastikan pesanan ditangani oleh seorang kurir
            $courierId = $order?->courier_id;
            if (! $courierId) {
                $lastLog = $lockedShipment->logs()->whereNotNull('courier_id')->latest()->first();
                $courierId = $lastLog?->courier_id;
            }

            if (! $courierId || ! $order) {
                return response()->json([
                    'success' => false,
                    'error_code' => 'courier_not_assigned',
                    'message' => 'Pesanan ini tidak memiliki kurir yang dapat diulas.',
                ], 422);
            }

            // 3. Cegah review ganda untuk pesanan yang sama
            $existing = CourierReview::where('order_id', $order->id)
                ->orWhere('shipment_id', $lockedShipment->id)
                ->first();

            if ($existing) {
                return response()->json([
                    'success' => false,
                    'error_code' => 'review_already_exists',
                    'message' => 'Anda sudah memberikan ulasan untuk pesanan ini.',
                    'data' => [
                        'review' => $existing->load(['customer', 'order', 'shipment'])->toApiArray(false),
                    ],
                ], 409);
            }

            // 4. Simpan ulasan dan perbarui rating rata-rata kurir secara atomik
            $review = CourierReview::create([
                'order_id' => $order->id,
                'shipment_id' => $lockedShipment->id,
                'courier_id' => $courierId,
                'customer_id' => $user->id,
                'rating' => (int) $request->input('rating'),
                'comment' => $comment !== '' ? $comment : null,
            ]);

            $stats = CourierReview::recalculateCourierRating((int) $courierId);

            return response()->json([
                'success' => true,
                'message' => 'Terima kasih! Ulasan Anda berhasil disimpan.',
                'data' => [
                    'review' => $review->load(['customer', 'order', 'shipment'])->toApiArray(false),
                    'courier_rating' => $stats,
                ],
            ], 201);
        });
    }

    /**
     * Customer melihat status & isi ulasan pada satu pesanan miliknya.
     * GET /api/shipments/{shipment}/review
     */
    public function showForShipment(Request $request, Shipment $shipment): JsonResponse
    {
        $user = $request->user('sanctum') ?? $request->user();
        if (! $user) {
            return response()->json([
                'success' => false,
                'message' => 'Unauthorized',
            ], 401);
        }

        if (! $this->isShipmentOwnedByCustomer($shipment, $user)) {
            return response()->json([
                'success' => false,
                'error_code' => 'forbidden_ownership',
                'message' => 'Anda tidak memiliki hak akses untuk melihat ulasan pesanan ini.',
            ], 403);
        }

        $order = Order::with('courier.user')->where('order_number', $shipment->shipment_number)->first();
        $review = CourierReview::with(['customer', 'order', 'shipment'])
            ->where('shipment_id', $shipment->id)
            ->when($order, fn ($q) => $q->orWhere('order_id', $order->id))
            ->first();

        $courier = $order?->courier;
        if (! $courier) {
            $lastLog = $shipment->logs()->whereNotNull('courier_id')->latest()->first();
            if ($lastLog?->courier_id) {
                $courier = Courier::with('user')->find($lastLog->courier_id);
            }
        }

        $isDelivered = strtolower((string) $shipment->status) === 'delivered'
            && ($order === null || strtolower((string) $order->status) === 'delivered');

        return response()->json([
            'success' => true,
            'data' => [
                'has_reviewed' => $review !== null,
                'can_review' => $isDelivered && $courier !== null && $order !== null && $review === null,
                'review' => $review ? $review->toApiArray(false) : null,
                'courier' => $courier ? [
                    'id' => $courier->id,
                    'name' => $courier->user?->name ?? $courier->name ?? 'Kurir',
                    'photo' => $courier->photo
                        ? (str_starts_with($courier->photo, 'http') ? $courier->photo : url('storage/'.$courier->photo))
                        : null,
                    'rating_avg' => $courier->rating_avg !== null ? (float) $courier->rating_avg : null,
                    'rating_count' => (int) ($courier->rating_count ?? 0),
                ] : null,
            ],
        ]);
    }

    /**
     * Courier melihat rating rata-rata, distribusi bintang 1–5, dan daftar ulasan yang diterimanya.
     * Dibatasi ketat hanya untuk profil kurir milik pengguna yang sedang login.
     * GET /api/courier/reviews
     */
    public function courierReviews(Request $request): JsonResponse
    {
        $courier = $request->user()?->courier()->first();
        if (! $courier) {
            return response()->json([
                'success' => false,
                'error_code' => 'courier_profile_required',
                'message' => 'Akses ditolak. Hanya kurir yang dapat melihat halaman ulasan kurir.',
            ], 403);
        }

        // Tolak percobaan mengakses ulasan kurir lain melalui parameter query
        if ($request->filled('courier_id') && (int) $request->input('courier_id') !== (int) $courier->id) {
            return response()->json([
                'success' => false,
                'error_code' => 'forbidden_courier_scope',
                'message' => 'Anda tidak memiliki hak akses untuk melihat ulasan kurir lain.',
            ], 403);
        }

        $baseQuery = CourierReview::where('courier_id', $courier->id)
            ->whereBetween('rating', [1, 5]);

        $totalReviews = (clone $baseQuery)->count();
        $avgRaw = $totalReviews > 0 ? (clone $baseQuery)->avg('rating') : null;
        $ratingAvg = $avgRaw !== null ? round((float) $avgRaw, 1) : null;

        // Distribusi rating bintang 5 sampai 1
        $rawCounts = (clone $baseQuery)
            ->selectRaw('rating, COUNT(*) as total')
            ->groupBy('rating')
            ->pluck('total', 'rating')
            ->all();

        $distribution = [
            '5' => (int) ($rawCounts[5] ?? 0),
            '4' => (int) ($rawCounts[4] ?? 0),
            '3' => (int) ($rawCounts[3] ?? 0),
            '2' => (int) ($rawCounts[2] ?? 0),
            '1' => (int) ($rawCounts[1] ?? 0),
        ];

        $listQuery = CourierReview::with(['customer', 'order', 'shipment'])
            ->where('courier_id', $courier->id)
            ->whereBetween('rating', [1, 5])
            ->latest('created_at')
            ->latest('id');

        if ($request->filled('rating')) {
            $star = (int) $request->input('rating');
            if ($star >= 1 && $star <= 5) {
                $listQuery->where('rating', $star);
            }
        }

        $perPage = min(50, max(1, (int) $request->integer('per_page', 15)));
        $paginator = $listQuery->paginate($perPage);

        return response()->json([
            'success' => true,
            'message' => 'Data ulasan kurir berhasil dimuat.',
            'data' => [
                'rating_avg' => $ratingAvg,
                'rating_count' => $totalReviews,
                'distribution' => $distribution,
                'items' => collect($paginator->items())
                    ->map(fn (CourierReview $r) => $r->toApiArray(true))
                    ->values()
                    ->all(),
                'pagination' => [
                    'current_page' => $paginator->currentPage(),
                    'last_page' => $paginator->lastPage(),
                    'per_page' => $paginator->perPage(),
                    'total' => $paginator->total(),
                ],
            ],
        ]);
    }

    private function isShipmentOwnedByCustomer(Shipment $shipment, $user): bool
    {
        if ($shipment->user_id !== null) {
            return (int) $shipment->user_id === (int) $user->id;
        }

        $userPhone = PhoneNumberNormalizer::toE164($user->phone ?? null);
        if ($userPhone !== null) {
            $customerPhone = PhoneNumberNormalizer::toE164($shipment->customer_phone ?? null);
            $senderPhone = PhoneNumberNormalizer::toE164($shipment->sender_phone ?? null);

            return $userPhone === $customerPhone || $userPhone === $senderPhone;
        }

        return false;
    }
}
