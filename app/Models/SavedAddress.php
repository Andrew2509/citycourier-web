<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class SavedAddress extends Model
{
    use HasFactory;

    protected $fillable = [
        'user_id', 'label', 'name', 'phone', 'address',
        'street_name', 'house_number', 'village_name',
        'province_id', 'province_name', 'city_id', 'city_name',
        'subdistrict_id', 'subdistrict_name', 'postal_code', 'notes',
        'location_source', 'is_manual_address',
        'is_favorite', 'is_default', 'is_profile_home',
        'latitude', 'longitude',
    ];

    protected function casts(): array
    {
        return [
            'is_favorite'       => 'boolean',
            'is_default'        => 'boolean',
            'is_profile_home'   => 'boolean',
            'is_manual_address' => 'boolean',
            'latitude'          => 'decimal:8',
            'longitude'         => 'decimal:8',
        ];
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }
}
