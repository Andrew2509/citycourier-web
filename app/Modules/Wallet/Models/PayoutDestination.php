<?php

namespace App\Modules\Wallet\Models;

use App\Models\Courier;
use App\Models\User;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Crypt;

class PayoutDestination extends Model
{
    private const ENC_PREFIX = 'enc:';

    protected $table = 'payout_destinations';

    protected $fillable = [
        'owner_type',
        'user_id',
        'courier_id',
        'destination_type',
        'channel_code',
        'channel_name',
        'account_number',
        'account_number_masked',
        'account_holder_name',
        'is_verified',
        'verification_status',
        'verified_at',
        'is_default',
        'is_active',
        'metadata',
    ];

    protected $casts = [
        'is_verified' => 'boolean',
        'verified_at' => 'datetime',
        'is_default' => 'boolean',
        'is_active' => 'boolean',
        'metadata' => 'array',
    ];

    protected $hidden = [
        'account_number',
    ];

    protected function accountNumber(): Attribute
    {
        return Attribute::make(
            get: function ($value): string {
                $raw = (string) ($value ?? '');
                if ($raw === '' || ! str_starts_with($raw, self::ENC_PREFIX)) {
                    return $raw;
                }
                try {
                    return Crypt::decryptString(substr($raw, strlen(self::ENC_PREFIX)));
                } catch (\Throwable) {
                    return '';
                }
            },
            set: function ($value): string {
                $plain = trim((string) ($value ?? ''));
                if ($plain === '' || str_starts_with($plain, self::ENC_PREFIX)) {
                    return $plain;
                }

                return self::ENC_PREFIX.Crypt::encryptString($plain);
            },
        );
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function courier(): BelongsTo
    {
        return $this->belongsTo(Courier::class, 'courier_id');
    }

    public function toApiArray(): array
    {
        return [
            'id' => $this->id,
            'owner_type' => $this->owner_type,
            'destination_type' => $this->destination_type,
            'channel_code' => $this->channel_code,
            'channel_name' => $this->channel_name,
            'account_number_masked' => $this->account_number_masked,
            'account_holder_name' => $this->account_holder_name,
            'is_verified' => (bool) $this->is_verified,
            'verification_status' => $this->verification_status,
            'verified_at' => $this->verified_at?->toIso8601String(),
            'is_default' => (bool) $this->is_default,
            'is_active' => (bool) $this->is_active,
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
