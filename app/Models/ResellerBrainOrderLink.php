<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ResellerBrainOrderLink extends Model
{
    protected $table = 'resellerbrain_order_links';

    protected $fillable = [
        'order_id', 'external_order_id', 'status', 'rb_order_number', 'rb_status_name', 'rb_status_type',
        'rb_total_cod', 'rb_profit', 'attempts', 'last_error', 'sent_at',
    ];

    protected function casts(): array
    {
        return [
            'rb_total_cod' => 'float',
            'rb_profit' => 'float',
            'attempts' => 'integer',
            'sent_at' => 'datetime',
        ];
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }
}
