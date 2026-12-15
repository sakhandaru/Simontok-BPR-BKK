<?php

namespace App\Support;

use App\Enums\TrackAStatus;
use App\Enums\TrackCCovernoteStatus;
use App\Models\Order;
use App\Models\OrderCollateral;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;

final class OrderRisk
{
    public static function refreshMatching(Builder $orders): void
    {
        (clone $orders)
            ->where(function (Builder $query): void {
                $query->where('orders.risk_flag', true)
                    ->orWhereDate('orders.covernote_end', '<', today())
                    ->orWhereHas('collaterals', fn (Builder $collaterals) => $collaterals
                        ->where('sla_due_at', '<', now()))
                    ->orWhereHas('collaterals.jobs', fn (Builder $jobs) => self::constrainOverdueJobs($jobs));
            })
            ->select('orders.*')
            ->with(['collaterals.jobs.progress', 'stepFees'])
            ->chunkById(100, function ($batch): void {
                foreach ($batch as $order) {
                    self::refresh($order);
                }
            }, 'orders.id', 'id');
    }

    public static function constrainOverdueJobs(Builder $jobs): Builder
    {
        return $jobs
            ->whereNotNull('sla_due_at')
            ->where('sla_due_at', '<', now())
            ->whereRaw("(SELECT COUNT(DISTINCT risk_fee.step_name) FROM order_step_fees risk_fee WHERE risk_fee.order_collateral_job_id = order_collateral_jobs.id AND risk_fee.step_name IS NOT NULL) > (SELECT COUNT(DISTINCT risk_progress.status) FROM order_progress risk_progress WHERE risk_progress.order_collateral_job_id = order_collateral_jobs.id AND risk_progress.completed_at IS NOT NULL AND EXISTS (SELECT 1 FROM order_step_fees risk_completed_fee WHERE risk_completed_fee.order_collateral_job_id = order_collateral_jobs.id AND risk_completed_fee.step_name = risk_progress.status))");
    }

    public static function isAtRisk(Order $order, ?CarbonInterface $now = null): bool
    {
        return self::reasons($order, $now) !== [];
    }

    public static function activeSlaDueAt(Order $order): ?CarbonInterface
    {
        if (in_array($order->status?->value ?? $order->status, [
            TrackAStatus::Selesai->value,
            TrackAStatus::Dibatalkan->value,
            TrackAStatus::DitolakNotaris->value,
            TrackAStatus::PerluPengalihanNotaris->value,
        ], true)) {
            return null;
        }

        $order->loadMissing(['collaterals.jobs.progress', 'stepFees']);

        return $order->collaterals
            ->map(fn (OrderCollateral $collateral) => self::activeSlaDueAtForCollateral($order, $collateral))
            ->filter()
            ->sortBy(fn (CarbonInterface $dueAt) => $dueAt->getTimestamp())
            ->first();
    }

    /** @return list<string> */
    public static function reasons(Order $order, ?CarbonInterface $now = null): array
    {
        $now ??= now();

        if (in_array($order->status?->value ?? $order->status, [
            TrackAStatus::Selesai->value,
            TrackAStatus::Dibatalkan->value,
            TrackAStatus::DitolakNotaris->value,
            TrackAStatus::PerluPengalihanNotaris->value,
        ], true)) {
            return [];
        }

        $order->loadMissing(['collaterals.jobs.progress', 'stepFees']);
        $reasons = [];

        $covernoteReplacedForAllCollaterals = $order->collaterals->isNotEmpty()
            && $order->collaterals->every(fn (OrderCollateral $collateral): bool => $collateral->covernote_status === TrackCCovernoteStatus::DigantiSertifikat);
        if (! $covernoteReplacedForAllCollaterals && $order->covernote_end?->lt($now->toDateString())) {
            $reasons[] = 'Covernote order kedaluwarsa';
        }

        foreach ($order->collaterals as $collateral) {
            if (self::hasOverdueActiveWork($order, $collateral, $now)) {
                $reasons[] = $collateral->nama_agunan
                    ? "SLA pekerjaan {$collateral->nama_agunan} terlewati"
                    : 'SLA pekerjaan terlewati';
            }
        }

        return array_values(array_unique($reasons));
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
        return self::activeSlaDueAtForCollateral($order, $collateral)?->lt($now) ?? false;
    }

    private static function activeSlaDueAtForCollateral(Order $order, OrderCollateral $collateral): ?CarbonInterface
    {
        $dueDates = [];

        foreach ($collateral->jobs as $job) {
            $steps = $order->stepFees->where('order_collateral_job_id', $job->id)
                ->sortBy(fn ($fee) => [$fee->sort_order, $fee->id])->pluck('step_name')->filter()->unique()->values();
            if ($steps->isEmpty()) continue;
            if (! $job->sla_due_at) {
                continue;
            }

            $completed = $job->progress
                ->whereNotNull('completed_at')
                ->pluck('status')
                ->filter(fn (string $status) => $steps->contains($status))
                ->unique()
                ->count();

            if ($completed < $steps->count()) {
                $dueDates[] = $job->sla_due_at;
            }
        }

        return collect($dueDates)
            ->sortBy(fn (CarbonInterface $dueAt) => $dueAt->getTimestamp())
            ->first();
    }
}
