<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class OrderProgressIssue extends Model
{
    protected $fillable = ['order_collateral_id', 'order_collateral_job_id', 'description', 'evidence_path', 'created_by', 'resolved_at', 'resolved_by', 'resolution_note'];

    protected function casts(): array
    {
        return ['resolved_at' => 'datetime'];
    }

    public function collateral(): BelongsTo { return $this->belongsTo(OrderCollateral::class, 'order_collateral_id'); }
    public function job(): BelongsTo { return $this->belongsTo(OrderCollateralJob::class, 'order_collateral_job_id'); }
    public function creator(): BelongsTo { return $this->belongsTo(User::class, 'created_by'); }
    public function resolver(): BelongsTo { return $this->belongsTo(User::class, 'resolved_by'); }
}
