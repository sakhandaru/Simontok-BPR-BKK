<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CovernoteExtension extends Model
{
    public $timestamps = false;

    protected $fillable = [
        'order_id', 'order_collateral_id',
        'old_end',
        'new_end',
        'issued_on',
        'extended_by',
        'catatan',
        'file_path',
        'source', 'change_type', 'correction_reason',
        'status', 'approved_by', 'approved_at', 'rejection_reason',
        'created_at',
    ];

    protected function casts(): array
    {
        return [
            'old_end' => 'date',
            'new_end' => 'date',
            'issued_on' => 'date',
            'created_at' => 'datetime',
            'approved_at' => 'datetime',
        ];
    }

    public function isActiveVersion(): bool
    {
        return $this->status === 'aktif';
    }

    public function collateral(): BelongsTo
    {
        return $this->belongsTo(OrderCollateral::class, 'order_collateral_id');
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    public function extender(): BelongsTo
    {
        return $this->belongsTo(User::class, 'extended_by');
    }

    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }
}
