<?php

namespace App\Support;

use App\Enums\TrackAStatus;
use App\Enums\TrackCCovernoteStatus;
use App\Models\Order;
use App\Models\OrderCollateral;
use Carbon\CarbonInterface;

final class OrderRisk
{
    public static function isAtRisk(Order $order, ?CarbonInterface $now = null): bool
    {
        $now ??= now();

        if (in_array($order->status?->value ?? $order->status, [
            TrackAStatus::Selesai->value,
            TrackAStatus::Dibatalkan->value,
            TrackAStatus::DitolakNotaris->value,
            TrackAStatus::PerluPengalihanNotaris->value,
        ], true)) {
            return false;
        }

        $order->loadMissing(['collaterals.jobs.progress', 'stepFees']);

        foreach ($order->collaterals as $collateral) {
            if ($collateral->covernote_status !== TrackCCovernoteStatus::DigantiSertifikat
                && $collateral->covernote_end?->lt($now->toDateString())) {
                return true;
            }

            if (self::hasOverdueActiveWork($order, $collateral, $now)) {
                return true;
            }
        }

        return false;
    }

    public static function refresh(Order $order, ?CarbonInterface $now = null): bool
    {
        $risk = self::isAtRisk($order, $now);

        if ((bool) $order->risk_flag !== $risk) {
            $order->update(['risk_flag' => $risk]);
        }

        return $risk;
    }

    private static function hasOverdueActiveWork(Order $order, OrderCollateral $collateral, CarbonInterface $now): bool
    {
        $steps = $order->stepFees
            ->where('order_collateral_id', $collateral->id)
            ->sortBy(fn ($fee) => [$fee->sort_order, $fee->id])
            ->pluck('step_name')
            ->filter()
            ->values();

        if ($steps->isEmpty()) {
            return false;
        }

        foreach ($collateral->jobs as $job) {
            if (! $job->sla_due_at || ! $job->sla_due_at->lt($now)) {
                continue;
            }

            $completed = $job->progress
                ->whereNotNull('completed_at')
                ->pluck('status')
                ->filter(fn (string $status) => $steps->contains($status))
                ->unique()
                ->count();

            if ($completed < $steps->count()) {
                return true;
            }
        }

        return false;
    }
}
