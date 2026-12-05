<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Schema;

class CourierReview extends Model
{
    use HasFactory;

    protected $table = 'courier_reviews';

    protected $fillable = [
        'order_id',
        'shipment_id',
        'courier_id',
        'customer_id',
        'rating',
        'comment',
    ];

    protected function casts(): array
    {
        return [
            'rating' => 'integer',
        ];
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class, 'order_id');
    }

    public function shipment(): BelongsTo
    {
        return $this->belongsTo(Shipment::class, 'shipment_id');
    }

    public function courier(): BelongsTo
    {
        return $this->belongsTo(Courier::class, 'courier_id');
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'customer_id');
    }

    /**
     * Hitung ulang rating rata-rata dan jumlah ulasan valid milik kurir.
     *
     * @return array{rating_avg: float|null, rating_count: int}
     */
    public static function recalculateCourierRating(int $courierId): array
    {
        $stats = self::where('courier_id', $courierId)
            ->whereBetween('rating', [1, 5])
            ->selectRaw('COUNT(*) as total_count, AVG(rating) as avg_rating')
            ->first();

        $count = (int) ($stats?->total_count ?? 0);
        $avg = $count > 0 && $stats?->avg_rating !== null
            ? round((float) $stats->avg_rating, 1)
            : null;

        if (Schema::hasTable('couriers')) {
            $update = [];
            if (Schema::hasColumn('couriers', 'rating_avg')) {
                $update['rating_avg'] = $avg;
            }
            if (Schema::hasColumn('couriers', 'rating_count')) {
                $update['rating_count'] = $count;
            }
            if ($update !== []) {
                Courier::where('id', $courierId)->update($update);
            }
        }

        return [
            'rating_avg' => $avg,
            'rating_count' => $count,
        ];
    }

    /**
     * Nama tampilan customer yang aman untuk ditampilkan ke kurir
     * (tidak mengekspos nomor telepon, email, atau data pribadi sensitif).
     */
    public function safeCustomerDisplayName(): string
    {
        $raw = trim((string) ($this->customer?->name ?? $this->shipment?->customer_name ?? $this->order?->customer_name ?? ''));
        if ($raw === '') {
            return 'Pelanggan City Courier';
        }

        $parts = preg_split('/\s+/', $raw) ?: [$raw];
        if (count($parts) === 1) {
            return $parts[0];
        }

        $first = $parts[0];
        $lastInitial = mb_strtoupper(mb_substr($parts[count($parts) - 1], 0, 1));

        return "{$first} {$lastInitial}.";
    }

    public function toApiArray(bool $forCourier = false): array
    {
        $orderNumber = $this->order?->order_number ?? $this->shipment?->shipment_number;
        $trackingNumber = $this->shipment?->tracking_number ?? $orderNumber;

        return [
            'id' => $this->id,
            'order_id' => $this->order_id,
            'shipment_id' => $this->shipment_id,
            'courier_id' => $this->courier_id,
            'rating' => (int) $this->rating,
            'comment' => $this->comment,
            'customer_name' => $forCourier
                ? $this->safeCustomerDisplayName()
                : ($this->customer?->name ?? $this->shipment?->customer_name ?? 'Pelanggan'),
            'order_number' => $orderNumber,
            'tracking_number' => $trackingNumber,
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
