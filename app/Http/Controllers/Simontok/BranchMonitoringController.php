<?php

namespace App\Http\Controllers\Simontok;

use App\Enums\TrackAStatus;
use App\Http\Controllers\Controller;
use App\Models\Branch;
use App\Models\Order;
use App\Support\OrderStages;
use App\Support\OrderRisk;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class BranchMonitoringController extends Controller
{
    public function __invoke(Request $request): Response
    {
        abort_unless($request->user()->hasGlobalReadScope(), 403);
        $filters = $request->validate([
            'search' => ['nullable', 'string', 'max:100'],
            'focus' => ['nullable', 'in:risk,overdue'],
        ]);
        $closed = OrderStages::closedStatuses();
        OrderRisk::refreshMatching(Order::query()->submitted());
        $rows = Branch::query()->where('is_active', true)->orderBy('name')->get()->map(function (Branch $branch) use ($closed) {
            $orders = Order::query()->submitted()->where('branch_id', $branch->id)->where('status', '!=', TrackAStatus::PerluPengalihanNotaris->value);

            $totalOrders = (clone $orders)->count();
            $completedOrders = (clone $orders)->where('status', TrackAStatus::Selesai->value)->count();

            return [
                'id' => $branch->id,
                'code' => $branch->code,
                'name' => $branch->name,
                'total_orders' => $totalOrders,
                'active_orders' => (clone $orders)->whereNotIn('status', $closed)->count(),
                'risk_orders' => (clone $orders)->where('risk_flag', true)->whereNotIn('status', $closed)->count(),
                'overdue_sla' => (clone $orders)->whereHas('collaterals.jobs', fn ($jobs) => OrderRisk::constrainOverdueJobs($jobs))->whereNotIn('status', $closed)->count(),
                'completed_orders' => $completedOrders,
                'completion_percentage' => $totalOrders > 0 ? round(($completedOrders / $totalOrders) * 100, 1) : 0,
            ];
        })->filter(function (array $branch) use ($filters): bool {
            $search = strtolower((string) ($filters['search'] ?? ''));
            $matchesSearch = $search === '' || str_contains(strtolower($branch['code'].' '.$branch['name']), $search);
            $matchesFocus = ($filters['focus'] ?? '') === 'risk' ? $branch['risk_orders'] > 0 : (($filters['focus'] ?? '') === 'overdue' ? $branch['overdue_sla'] > 0 : true);

            return $matchesSearch && $matchesFocus;
        })->values();

        return Inertia::render('simontok/branch-monitoring/index', [
            'summary' => [
                'branches' => $rows->count(),
                'active_orders' => $rows->sum('active_orders'),
                'risk_orders' => $rows->sum('risk_orders'),
                'overdue_sla' => $rows->sum('overdue_sla'),
            ],
            'branches' => $rows->values()->all(),
            'filters' => [
                'search' => $filters['search'] ?? '',
                'focus' => $filters['focus'] ?? '',
            ],
        ]);
    }
}
