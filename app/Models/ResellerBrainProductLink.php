<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ResellerBrainProductLink extends Model
{
    protected $table = 'resellerbrain_product_links';

    protected $fillable = [
        'product_id', 'rb_product_id', 'rb_category_id', 'wholesale_price', 'max_price', 'suggested_price',
        'price_mode', 'price_value', 'rb_stock', 'sync_status', 'hidden_by_sync', 'variant_map', 'synced_at',
    ];

    protected function casts(): array
    {
        return [
            'rb_category_id' => 'integer',
            'wholesale_price' => 'float',
            'max_price' => 'float',
            'suggested_price' => 'float',
            'price_value' => 'float',
            'rb_stock' => 'integer',
            'hidden_by_sync' => 'boolean',
            'variant_map' => 'array',
            'synced_at' => 'datetime',
        ];
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }
}
