<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class OrderProgress extends Model
{
    protected $table = 'order_progress';

    protected $fillable = [
        'order_id',
        'order_collateral_id',
        'order_collateral_job_id',
        'status',
        'catatan',
        'kendala',
        'completed_at',
        'evidence_path',
        'created_by',
        'validated_at',
        'validated_by',
    ];

    protected function casts(): array
    {
        return [
            'completed_at' => 'datetime',
            'validated_at' => 'datetime',
        ];
    }

    public function collateral(): BelongsTo
    {
        return $this->belongsTo(OrderCollateral::class, 'order_collateral_id');
    }

    public function job(): BelongsTo
    {
        return $this->belongsTo(OrderCollateralJob::class, 'order_collateral_job_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function validator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'validated_by');
    }
}
