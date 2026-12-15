<?php

namespace App\Http\Controllers\Simontok;

use App\Enums\TrackAStatus;
use App\Enums\TrackBDocStatus;
use App\Enums\TrackCCovernoteStatus;
use App\Http\Controllers\Controller;
use App\Models\Branch;
use App\Models\Notary;
use App\Models\Order;
use App\Models\OrderCollateral;
use App\Models\User;
use App\Support\OrderStages;
use App\Support\OrderRisk;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ReportController extends Controller
{
    public function export(Request $request): StreamedResponse
    {
        $user = $request->user();
        $branchScopeId = $user->branchScopeId();
        if ($branchScopeId !== null) {
            $request->merge(['branch_id' => $branchScopeId]);
        }

        $filters = $request->validate([
            'type' => ['required', 'in:overall,branches,notaries,debtors,orders,stalled'],
            'branch_id' => ['nullable', 'integer', 'exists:branches,id'],
            'notary_id' => ['nullable', 'integer', 'exists:notaries,id'],
            'date_from' => ['nullable', 'date'],
            'date_to' => ['nullable', 'date', 'after_or_equal:date_from'],
        ]);
        $orders = $this->filteredOrders($filters, $user);
        OrderRisk::refreshMatching(clone $orders);
        $notaryBranches = $filters['type'] === 'notaries'
            ? Notary::with('branches:id,code,name')->get()->keyBy('id')
            : collect();
        $filename = sprintf('laporan-%s-%s.csv', $filters['type'], now()->format('Ymd-His'));

        return response()->streamDownload(function () use ($orders, $filters, $user, $notaryBranches): void {
            $output = fopen('php://output', 'w');
            fwrite($output, "\xEF\xBB\xBF");
            if ($filters['type'] === 'orders' || $filters['type'] === 'stalled') {
                $closedStatuses = [TrackAStatus::Selesai->value, TrackAStatus::Dibatalkan->value, TrackAStatus::DitolakNotaris->value];
                $orderRows = (clone $orders)->whereNotIn('status', $closedStatuses);
                if ($filters['type'] === 'stalled') {
                    $orderRows->where('updated_at', '<', now()->subDays(7));
                }
                fputcsv($output, $filters['type'] === 'orders'
                    ? ['Nomor order', 'Debitur', 'Nomor rekening', 'Cabang', 'Notaris', 'Status', 'Risiko', 'Tanggal masuk']
                    : ['Nomor order', 'Debitur', 'Nomor rekening', 'Cabang', 'Notaris', 'Status', 'Terakhir diperbarui'], ';');
                $orderRows->with(['branch:id,name', 'notary:id,name'])->orderByDesc('updated_at')->chunk(500, function ($rows) use ($output, $filters): void {
                    foreach ($rows as $order) {
                        fputcsv($output, $filters['type'] === 'orders'
                            ? [$order->order_no, $order->customer_name, $order->no_rekening, $order->branch?->name, $order->notary?->name, $order->status->label(), $order->risk_flag ? 'Ya' : 'Tidak', $order->created_at?->format('d/m/Y H:i')]
                            : [$order->order_no, $order->customer_name, $order->no_rekening, $order->branch?->name, $order->notary?->name, $order->status->label(), $order->updated_at?->format('d/m/Y H:i')], ';');
                    }
                });
            } elseif ($filters['type'] === 'debtors') {
                fputcsv($output, ['Nama debitur', 'Nomor rekening', 'Status kredit', 'Tanggal realisasi', 'Tanggal jatuh tempo', 'Kolek', 'Cabang', 'Notaris', 'Nomor order'], ';');
                $orders->with(['branch:id,name', 'notary:id,name'])->orderBy('orders.created_at')->chunk(500, function ($rows) use ($output): void {
                    foreach ($rows as $order) {
                        fputcsv($output, [
                            $order->customer_name,
                            $order->no_rekening,
                            $order->status_kredit ?: '-',
                            $order->tgl_realisasi?->format('d/m/Y') ?: '-',
                            $order->tgl_jatuh_tempo?->format('d/m/Y') ?: '-',
                            $this->kolekValue($order) ?? '-',
                            $order->branch?->name ?: '-',
                            $order->notary?->name ?: '-',
                            $order->order_no,
                        ], ';');
                    }
                });
            } elseif ($filters['type'] === 'overall') {
                $closedStatuses = [TrackAStatus::Selesai->value, TrackAStatus::Dibatalkan->value, TrackAStatus::DitolakNotaris->value];
                $total = (clone $orders)->count();
                $completed = (clone $orders)->where('status', TrackAStatus::Selesai->value)->count();
                $active = (clone $orders)->whereNotIn('status', $closedStatuses)->count();
                $risk = (clone $orders)->where('risk_flag', true)->count();
                $finalUploaded = OrderCollateral::whereIn('doc_status', [TrackBDocStatus::FinalDiunggah->value, TrackBDocStatus::FinalDivalidasi->value])->whereHas('order', fn ($query) => $this->applyOrderFilters($query, $filters, $user))->count();
                $finalValidated = OrderCollateral::where('doc_status', TrackBDocStatus::FinalDivalidasi->value)->whereHas('order', fn ($query) => $this->applyOrderFilters($query, $filters, $user))->count();
                $covernoteAttention = OrderCollateral::whereIn('covernote_status', [TrackCCovernoteStatus::Kedaluwarsa->value, TrackCCovernoteStatus::MendekatiJatuhTempo->value])->whereHas('order', fn ($query) => $this->applyOrderFilters($query, $filters, $user))->count();
                $overdue = (clone $orders)->whereHas('collaterals.jobs', fn ($jobs) => OrderRisk::constrainOverdueJobs($jobs))->whereNotIn('status', $closedStatuses)->count();
                fputcsv($output, ['Indikator', 'Nilai'], ';');
                foreach ([['Total order', $total], ['Order aktif', $active], ['Order selesai', $completed], ['Order berisiko', $risk], ['Rasio penyelesaian', ($total > 0 ? round(($completed / $total) * 100) : 0).'%'], ['Dokumen final diunggah', $finalUploaded], ['Dokumen final tervalidasi', $finalValidated], ['Covernote perhatian', $covernoteAttention], ['SLA terlambat', $overdue]] as $row) fputcsv($output, $row, ';');
            } elseif ($filters['type'] === 'branches' || $filters['type'] === 'notaries') {
                $closedStatuses = [TrackAStatus::Selesai->value, TrackAStatus::Dibatalkan->value, TrackAStatus::DitolakNotaris->value];
                $table = $filters['type'] === 'branches' ? 'branches' : 'notaries';
                $nameColumn = $table.'.name as name';
                $joinColumn = $filters['type'] === 'branches' ? 'branch_id' : 'notary_id';
                fputcsv($output, $filters['type'] === 'notaries' ? ['ID Notaris', 'Nama', 'Cabang rekanan', 'Total order', 'Order selesai', 'Order aktif', 'Order berisiko', 'Rasio selesai'] : ['Nama', 'Total order', 'Order selesai', 'Order aktif', 'Order berisiko', 'Rasio selesai'], ';');
                $selects = $filters['type'] === 'notaries' ? [$table.'.id as entity_id', $table.'.legacy_id', $nameColumn] : [$nameColumn];
                $groupBy = [$table.'.id', $table.'.name'];
                if ($filters['type'] === 'notaries') $groupBy[] = $table.'.legacy_id';
                (clone $orders)->select($selects)->selectRaw('COUNT(orders.id) as total_orders')->selectRaw('SUM(CASE WHEN orders.status = ? THEN 1 ELSE 0 END) as completed_orders', [TrackAStatus::Selesai->value])->selectRaw('SUM(CASE WHEN orders.status NOT IN (?, ?, ?) THEN 1 ELSE 0 END) as active_orders', $closedStatuses)->selectRaw('SUM(CASE WHEN orders.risk_flag = 1 THEN 1 ELSE 0 END) as risk_orders')->join($table, $table.'.id', '=', 'orders.'.$joinColumn)->groupBy(...$groupBy)->orderBy($table.'.name')->get()->each(function ($row) use ($output, $filters, $notaryBranches): void { $ratio = $row->total_orders > 0 ? round(($row->completed_orders / $row->total_orders) * 100) : 0; $values = [$row->name, $row->total_orders, $row->completed_orders, $row->active_orders, $row->risk_orders, $ratio.'%']; if ($filters['type'] === 'notaries') { $branches = $notaryBranches->get($row->entity_id)?->branches->map(fn ($branch) => $branch->code.' - '.$branch->name)->implode(', ') ?: '-'; array_splice($values, 0, 0, [$row->legacy_id ?: $row->entity_id, $branches]); } fputcsv($output, $values, ';'); });
            } elseif ($filters['type'] === 'summary') {
                fputcsv($output, ['Nomor order', 'Debitur', 'Nomor rekening', 'Cabang', 'Notaris', 'Status', 'Risiko', 'Tanggal masuk'], ';');
                $orders->with(['branch:id,name', 'notary:id,name'])->orderBy('orders.created_at')->chunk(500, function ($rows) use ($output): void {
                    foreach ($rows as $order) {
                        fputcsv($output, [$order->order_no, $order->customer_name, $order->no_rekening, $order->branch?->name, $order->notary?->name, $order->status->label(), $order->risk_flag ? 'Ya' : 'Tidak', $order->created_at?->format('d/m/Y H:i')], ';');
                    }
                });
            } else {
                $closedStatuses = [TrackAStatus::Selesai->value, TrackAStatus::Dibatalkan->value, TrackAStatus::DitolakNotaris->value];
                fputcsv($output, ['Tipe', 'Nama', 'Total order', 'Order selesai', 'Order aktif', 'Order berisiko', 'Rasio selesai'], ';');
                (clone $orders)->select('branches.name as name')->selectRaw('COUNT(orders.id) as total_orders')->selectRaw('SUM(CASE WHEN orders.status = ? THEN 1 ELSE 0 END) as completed_orders', [TrackAStatus::Selesai->value])->selectRaw('SUM(CASE WHEN orders.status NOT IN (?, ?, ?) THEN 1 ELSE 0 END) as active_orders', $closedStatuses)->selectRaw('SUM(CASE WHEN orders.risk_flag = 1 THEN 1 ELSE 0 END) as risk_orders')->join('branches', 'branches.id', '=', 'orders.branch_id')->groupBy('branches.id', 'branches.name')->orderBy('branches.name')->get()->each(function ($row) use ($output): void {
                    $ratio = $row->total_orders > 0 ? round(($row->completed_orders / $row->total_orders) * 100) : 0;
                    fputcsv($output, ['Cabang', $row->name, $row->total_orders, $row->completed_orders, $row->active_orders, $row->risk_orders, $ratio.'%'], ';');
                });
                (clone $orders)->select('notaries.name as name')->selectRaw('COUNT(orders.id) as total_orders')->selectRaw('SUM(CASE WHEN orders.status = ? THEN 1 ELSE 0 END) as completed_orders', [TrackAStatus::Selesai->value])->selectRaw('SUM(CASE WHEN orders.status NOT IN (?, ?, ?) THEN 1 ELSE 0 END) as active_orders', $closedStatuses)->selectRaw('SUM(CASE WHEN orders.risk_flag = 1 THEN 1 ELSE 0 END) as risk_orders')->join('notaries', 'notaries.id', '=', 'orders.notary_id')->groupBy('notaries.id', 'notaries.name')->orderBy('notaries.name')->get()->each(function ($row) use ($output): void {
                    $ratio = $row->total_orders > 0 ? round(($row->completed_orders / $row->total_orders) * 100) : 0;
                    fputcsv($output, ['Notaris', $row->name, $row->total_orders, $row->completed_orders, $row->active_orders, $row->risk_orders, $ratio.'%'], ';');
                });
            }
            fclose($output);
        }, $filename, ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    public function index(Request $request): Response
    {
        $user = $request->user();
        $branchScopeId = $user->branchScopeId();
        if ($branchScopeId !== null) {
            $request->merge(['branch_id' => $branchScopeId]);
        }

        $filters = $request->validate([
            'branch_id' => ['nullable', 'integer', 'exists:branches,id'],
            'notary_id' => ['nullable', 'integer', 'exists:notaries,id'],
            'date_from' => ['nullable', 'date'],
            'date_to' => ['nullable', 'date', 'after_or_equal:date_from'],
            'branch_sort' => ['nullable', 'in:code,total_orders,active_orders,completed_orders,completion_rate,risk_orders'],
            'branch_direction' => ['nullable', 'in:asc,desc'],
        ]);
        $isGlobalScope = $branchScopeId === null
            && $request->query('scope') === 'global'
            && !($filters['branch_id'] ?? null);
        $branchSort = $filters['branch_sort'] ?? 'total_orders';
        $branchDirection = $filters['branch_direction'] ?? 'desc';

        $orders = Order::query()->submitted()->visibleTo($request->user())
            ->where('status', '!=', TrackAStatus::PerluPengalihanNotaris->value)
            ->when($filters['branch_id'] ?? null, fn ($query, int $branchId) => $query->where('branch_id', $branchId))
            ->when($filters['notary_id'] ?? null, fn ($query, int $notaryId) => $query->where('notary_id', $notaryId))
            ->when($filters['date_from'] ?? null, fn ($query, string $date) => $query->whereDate('orders.created_at', '>=', $date))
            ->when($filters['date_to'] ?? null, fn ($query, string $date) => $query->whereDate('orders.created_at', '<=', $date));

        OrderRisk::refreshMatching(clone $orders);

        $closedStatuses = [TrackAStatus::Selesai->value, TrackAStatus::Dibatalkan->value, TrackAStatus::DitolakNotaris->value];
        $totalOrders = (clone $orders)->count();
        $completedOrders = (clone $orders)->where('status', TrackAStatus::Selesai->value)->count();
        $activeOrders = (clone $orders)->whereNotIn('status', $closedStatuses)->count();
        $riskOrders = (clone $orders)->where('risk_flag', true)->count();
        $finalValidated = OrderCollateral::where('doc_status', TrackBDocStatus::FinalDivalidasi->value)
            ->whereHas('order', fn ($query) => $this->applyOrderFilters($query, $filters, $user))
            ->count();
        $finalDocuments = OrderCollateral::whereIn('doc_status', [TrackBDocStatus::FinalDiunggah->value, TrackBDocStatus::FinalDivalidasi->value])
            ->whereHas('order', fn ($query) => $this->applyOrderFilters($query, $filters, $user))
            ->count();
        $notaryBranchNames = Notary::with('branches:id,code,name')->get()->keyBy('id');
        $branchMetrics = (clone $orders)
            ->select('branches.id as branch_id', 'branches.code', 'branches.name')
            ->selectRaw('COUNT(orders.id) as total_orders')
            ->selectRaw('SUM(CASE WHEN orders.status NOT IN (?, ?, ?) THEN 1 ELSE 0 END) as active_orders', $closedStatuses)
            ->selectRaw('SUM(CASE WHEN orders.status = ? THEN 1 ELSE 0 END) as completed_orders', [TrackAStatus::Selesai->value])
            ->selectRaw('SUM(CASE WHEN orders.risk_flag = 1 THEN 1 ELSE 0 END) as risk_orders')
            ->join('branches', 'branches.id', '=', 'orders.branch_id')
            ->groupBy('branches.id', 'branches.code', 'branches.name')
            ->orderBy('branches.code')
            ->get()
            ->keyBy('branch_id');
        $branchDirectory = Branch::query()
            ->where('code', '!=', '000')
            ->when($branchScopeId, fn ($query, int $branchId) => $query->whereKey($branchId))
            ->when($filters['branch_id'] ?? null, fn ($query, int $branchId) => $query->whereKey($branchId))
            ->orderBy('code')
            ->get(['id', 'code', 'name'])
            ->map(function (Branch $branch) use ($branchMetrics): array {
                $metrics = $branchMetrics->get($branch->id);

                return [
                    'branch_id' => $branch->id,
                    'code' => $branch->code,
                    'name' => $branch->name,
                    'total_orders' => (int) ($metrics?->total_orders ?? 0),
                    'active_orders' => (int) ($metrics?->active_orders ?? 0),
                    'completed_orders' => (int) ($metrics?->completed_orders ?? 0),
                    'risk_orders' => (int) ($metrics?->risk_orders ?? 0),
                ];
            })
            ->values();
        $trendEnd = isset($filters['date_to'])
            ? CarbonImmutable::parse($filters['date_to'])->startOfMonth()
            : CarbonImmutable::now()->startOfMonth();
        $currentMonth = CarbonImmutable::now()->startOfMonth();
        if ($trendEnd->greaterThan($currentMonth)) {
            $trendEnd = $currentMonth;
        }
        $lastFiveMonthStart = $trendEnd->subMonths(4);
        $requestedStart = isset($filters['date_from'])
            ? CarbonImmutable::parse($filters['date_from'])->startOfMonth()
            : $lastFiveMonthStart;
        $trendStart = isset($filters['date_from'])
            ? $requestedStart
            : ($requestedStart->greaterThan($lastFiveMonthStart) ? $requestedStart : $lastFiveMonthStart);
        $trendMonths = collect();
        for ($month = $trendStart; $month->lessThanOrEqualTo($trendEnd); $month = $month->addMonth()) {
            $trendMonths->push($month->format('Y-m'));
        }
        $monthExpression = DB::connection()->getDriverName() === 'sqlite'
            ? "strftime('%Y-%m', orders.created_at)"
            : "DATE_FORMAT(orders.created_at, '%Y-%m')";
        $branchMonthlyTrend = $isGlobalScope ? Order::query()
            ->submitted()
            ->visibleTo($user)
            ->where('orders.status', '!=', TrackAStatus::PerluPengalihanNotaris->value)
            ->where('orders.created_at', '>=', $trendStart->toDateTimeString())
            ->when($filters['date_from'] ?? null, fn ($query, string $date) => $query->whereDate('orders.created_at', '>=', $date))
            ->when($filters['date_to'] ?? null, fn ($query, string $date) => $query->whereDate('orders.created_at', '<=', $date))
            ->when($branchScopeId, fn ($query, int $branchId) => $query->where('orders.branch_id', $branchId))
            ->when($filters['notary_id'] ?? null, fn ($query, int $notaryId) => $query->where('orders.notary_id', $notaryId))
            ->select('orders.branch_id')
            ->selectRaw("{$monthExpression} as month")
            ->selectRaw('COUNT(orders.id) as total_orders')
            ->selectRaw('SUM(CASE WHEN orders.status NOT IN (?, ?, ?) THEN 1 ELSE 0 END) as active_orders', $closedStatuses)
            ->selectRaw('SUM(CASE WHEN orders.status = ? THEN 1 ELSE 0 END) as completed_orders', [TrackAStatus::Selesai->value])
            ->selectRaw('SUM(CASE WHEN orders.risk_flag = 1 THEN 1 ELSE 0 END) as risk_orders')
            ->groupBy('orders.branch_id', 'month')
            ->get()
            ->groupBy('branch_id')
            ->map(function ($rows, string $branchId) use ($trendMonths): array {
                $byMonth = $rows->keyBy('month');
                $points = $trendMonths->map(function (string $month) use ($byMonth): array {
                    $row = $byMonth->get($month);
                    $total = (int) ($row?->total_orders ?? 0);
                    $completed = (int) ($row?->completed_orders ?? 0);

                    return [
                        'total_orders' => $total,
                        'active_orders' => (int) ($row?->active_orders ?? 0),
                        'completed_orders' => $completed,
                        'completion_rate' => $total > 0 ? (int) round(($completed / $total) * 100) : 0,
                        'risk_orders' => (int) ($row?->risk_orders ?? 0),
                    ];
                });

                return [
                    'branch_id' => (int) $branchId,
                    'total_orders' => $points->pluck('total_orders')->all(),
                    'active_orders' => $points->pluck('active_orders')->all(),
                    'completed_orders' => $points->pluck('completed_orders')->all(),
                    'completion_rate' => $points->pluck('completion_rate')->all(),
                    'risk_orders' => $points->pluck('risk_orders')->all(),
                ];
            })
            ->values() : collect();

        $notaryCompletedRows = (clone $orders)
            ->where('orders.status', TrackAStatus::Selesai->value)
            ->whereNotNull('orders.covernote_approved_at')
            ->join('notaries', 'notaries.id', '=', 'orders.notary_id')
            ->joinSub(
                DB::table('order_status_histories')
                    ->select('order_id')
                    ->selectRaw('MIN(created_at) as completed_at')
                    ->where('track', 'A')
                    ->where('to_status', TrackAStatus::Selesai->value)
                    ->groupBy('order_id'),
                'completion_history',
                'completion_history.order_id',
                '=',
                'orders.id',
            )
            ->where('completion_history.completed_at', '>=', $trendStart->startOfMonth()->toDateTimeString())
            ->where('completion_history.completed_at', '<', $trendEnd->addMonth()->startOfMonth()->toDateTimeString())
            ->when($filters['date_from'] ?? null, fn ($query, string $date) => $query->where('completion_history.completed_at', '>=', CarbonImmutable::parse($date)->startOfDay()->toDateTimeString()))
            ->when($filters['date_to'] ?? null, fn ($query, string $date) => $query->where('completion_history.completed_at', '<=', CarbonImmutable::parse($date)->endOfDay()->toDateTimeString()))
            ->get([
                'notaries.id as notary_id',
                'notaries.name as notary_name',
                'orders.covernote_approved_at',
                'orders.sla_due_at',
                'completion_history.completed_at',
            ]);
        $notaryTotals = (clone $orders)
            ->join('notaries', 'notaries.id', '=', 'orders.notary_id')
            ->select('notaries.id as notary_id', 'notaries.name as notary_name')
            ->selectRaw('SUM(CASE WHEN orders.status = ? THEN 1 ELSE 0 END) as completed_orders', [TrackAStatus::Selesai->value])
            ->selectRaw('SUM(CASE WHEN orders.status NOT IN (?, ?, ?) THEN 1 ELSE 0 END) as active_orders', $closedStatuses)
            ->selectRaw('SUM(CASE WHEN orders.status NOT IN (?, ?, ?) AND orders.sla_due_at IS NOT NULL AND orders.sla_due_at < ? THEN 1 ELSE 0 END) as overdue_active_orders', [...$closedStatuses, now()])
            ->groupBy('notaries.id', 'notaries.name')
            ->orderByDesc('completed_orders')
            ->get();
        $performanceNotaries = ($filters['notary_id'] ?? null)
            ? $notaryTotals->where('notary_id', (int) $filters['notary_id'])->values()
            : $notaryTotals->take(6)->values();
        $notaryChartMonths = $trendMonths->map(function (string $month): array {
            $date = CarbonImmutable::createFromFormat('Y-m', $month);

            return ['month' => $month, 'label' => $date->locale('id')->translatedFormat('M y')];
        });
        $notaryPerformance = $performanceNotaries->map(function ($notary) use ($notaryCompletedRows, $notaryChartMonths): array {
            $periodRows = $notaryCompletedRows->where('notary_id', (int) $notary->notary_id);
            $monthly = $notaryCompletedRows->where('notary_id', (int) $notary->notary_id)->groupBy(function ($row): string {
                return CarbonImmutable::parse($row->completed_at)->format('Y-m');
            });
            $medianDays = [];
            $completedCounts = [];
            foreach ($notaryChartMonths as $month) {
                $durations = ($monthly->get($month['month']) ?? collect())
                    ->map(fn ($row): float => max(0, CarbonImmutable::parse($row->covernote_approved_at)->diffInSeconds(CarbonImmutable::parse($row->completed_at)) / 86400))
                    ->sort()
                    ->values();
                $count = $durations->count();
                $medianDays[] = $count === 0 ? null : ($count % 2
                    ? round($durations->get(intdiv($count, 2)), 1)
                    : round(($durations->get($count / 2 - 1) + $durations->get($count / 2)) / 2, 1));
                $completedCounts[] = $count;
            }
            $lateCompletedOrders = $periodRows->filter(fn ($row): bool => $row->sla_due_at !== null
                && CarbonImmutable::parse($row->completed_at)->gt(CarbonImmutable::parse($row->sla_due_at)))->count();
            $periodCompletedOrders = $periodRows->count();

            return [
                'notary_id' => (int) $notary->notary_id,
                'name' => $notary->notary_name,
                'active_orders' => (int) $notary->active_orders,
                'overdue_active_orders' => (int) $notary->overdue_active_orders,
                'completed_orders' => (int) $notary->completed_orders,
                'period_completed_orders' => $periodCompletedOrders,
                'late_completed_orders' => $lateCompletedOrders,
                'late_completion_rate' => $periodCompletedOrders > 0 ? (int) round(($lateCompletedOrders / $periodCompletedOrders) * 100) : 0,
                'median_days' => $medianDays,
                'completed_counts' => $completedCounts,
                'period_median_days' => $notaryCompletedRows->where('notary_id', (int) $notary->notary_id)
                    ->map(fn ($row): float => max(0, CarbonImmutable::parse($row->covernote_approved_at)->diffInSeconds(CarbonImmutable::parse($row->completed_at)) / 86400))
                    ->sort()
                    ->median(),
            ];
        })->values();
        $notaryChartData = $notaryChartMonths->map(function (array $month, int $index) use ($notaryPerformance): array {
            $point = ['month' => $month['month'], 'label' => $month['label']];
            foreach ($notaryPerformance as $notary) {
                $key = 'notary_'.$notary['notary_id'];
                $point[$key] = $notary['median_days'][$index] ?? null;
                $point[$key.'_count'] = $notary['completed_counts'][$index] ?? 0;
            }

            return $point;
        })->values();

        return Inertia::render('simontok/reports/index', [
            'globalScope' => $isGlobalScope,
            'directoryMode' => $request->missing('scope') && !($filters['branch_id'] ?? null),
            'initialTab' => match ($request->string('view')->value()) {
                'orders' => 'orders',
                'debtors' => 'debtors',
                'branches' => 'branches',
                'notaries' => 'notaries',
                default => 'summary',
            },
            'branchLocked' => $branchScopeId !== null,
            'filters' => [
                'branch_id' => (string) ($filters['branch_id'] ?? ''),
                'notary_id' => (string) ($filters['notary_id'] ?? ''),
                'date_from' => $filters['date_from'] ?? '',
                'date_to' => $filters['date_to'] ?? '',
            ],
            'branches' => Branch::where('code', '!=', '000')->when($branchScopeId, fn ($query, int $branchId) => $query->whereKey($branchId))->orderBy('code')->get(['id', 'code', 'name']),
            'branchDirectory' => $branchDirectory,
            'branchTrendMonths' => $trendMonths->all(),
            'branchMonthlyTrend' => $branchMonthlyTrend,
            'branchTableSort' => ['key' => $branchSort, 'direction' => $branchDirection],
            'notaries' => Notary::when($branchScopeId, fn ($query, int $branchId) => $query->whereHas('branches', fn ($query) => $query->whereKey($branchId)->where('branch_notary.is_active', true)))->orderBy('name')->get(['id', 'name']),
            'summary' => [
                'total_orders' => $totalOrders,
                'active_orders' => $activeOrders,
                'completed_orders' => $completedOrders,
                'risk_orders' => $riskOrders,
            ],
            'reportKpis' => [
                'completion_rate' => $totalOrders > 0 ? (int) round(($completedOrders / $totalOrders) * 100) : 0,
                'validation_rate' => $finalDocuments > 0 ? (int) round(($finalValidated / $finalDocuments) * 100) : 0,
                'covernote_attention' => OrderCollateral::whereIn('covernote_status', [TrackCCovernoteStatus::Kedaluwarsa->value, TrackCCovernoteStatus::MendekatiJatuhTempo->value])
                    ->whereHas('order', fn ($query) => $this->applyOrderFilters($query, $filters, $user))
                    ->count(),
                'overdue_sla' => (clone $orders)
                    ->whereHas('collaterals.jobs', fn ($jobs) => OrderRisk::constrainOverdueJobs($jobs))
                    ->whereNotIn('status', $closedStatuses)
                    ->count(),
            ],
            'byBranch' => (clone $orders)
                ->select('branches.id as branch_id', 'branches.code', 'branches.name')
                ->selectRaw('COUNT(orders.id) as total_orders')
                ->selectRaw('SUM(CASE WHEN orders.status NOT IN (?, ?, ?) THEN 1 ELSE 0 END) as active_orders', $closedStatuses)
                ->selectRaw('SUM(CASE WHEN orders.status = ? THEN 1 ELSE 0 END) as completed_orders', [TrackAStatus::Selesai->value])
                ->selectRaw('CASE WHEN COUNT(orders.id) > 0 THEN ROUND(SUM(CASE WHEN orders.status = ? THEN 1 ELSE 0 END) * 100.0 / COUNT(orders.id)) ELSE 0 END as completion_rate', [TrackAStatus::Selesai->value])
                ->selectRaw('SUM(CASE WHEN orders.risk_flag = 1 THEN 1 ELSE 0 END) as risk_orders')
                ->join('branches', 'branches.id', '=', 'orders.branch_id')
                ->groupBy('branches.id', 'branches.code', 'branches.name')
                ->orderBy([
                    'code' => 'branches.code',
                    'total_orders' => 'total_orders',
                    'active_orders' => 'active_orders',
                    'completed_orders' => 'completed_orders',
                    'completion_rate' => 'completion_rate',
                    'risk_orders' => 'risk_orders',
                ][$branchSort], $branchDirection)
                ->orderBy('branches.code')
                ->paginate(10)->withQueryString()->through(function ($row) {
                    $row->total_orders = (int) $row->total_orders;
                    $row->active_orders = (int) $row->active_orders;
                    $row->completed_orders = (int) $row->completed_orders;
                    $row->risk_orders = (int) $row->risk_orders;
                    $row->completion_rate = (int) $row->completion_rate;

                    return $row;
                }),
            'byNotary' => (clone $orders)
                ->select('notaries.id as notary_id', 'notaries.legacy_id', 'notaries.name')
                ->selectRaw('COUNT(orders.id) as total_orders')
                ->selectRaw('SUM(CASE WHEN orders.status = ? THEN 1 ELSE 0 END) as completed_orders', [TrackAStatus::Selesai->value])
                ->selectRaw('SUM(CASE WHEN orders.status NOT IN (?, ?, ?) THEN 1 ELSE 0 END) as active_orders', $closedStatuses)
                ->selectRaw('SUM(CASE WHEN orders.risk_flag = 1 THEN 1 ELSE 0 END) as risk_orders')
                ->join('notaries', 'notaries.id', '=', 'orders.notary_id')
                ->groupBy('notaries.id', 'notaries.legacy_id', 'notaries.name')
                ->orderByDesc('total_orders')
                ->paginate(10)->withQueryString()->through(function ($row) use ($notaryBranchNames) {
                    $row->total_orders = (int) $row->total_orders;
                    $row->active_orders = (int) $row->active_orders;
                    $row->completed_orders = (int) $row->completed_orders;
                    $row->risk_orders = (int) $row->risk_orders;
                    $row->branches = $notaryBranchNames->get($row->notary_id)?->branches->map(fn ($branch) => $branch->code.' - '.$branch->name)->implode(', ') ?: '-';

                    return $row;
                }),
            'notaryPerformance' => $notaryPerformance,
            'notaryChartData' => $notaryChartData,
            'covernoteReport' => OrderCollateral::query()
                ->select('covernote_status', DB::raw('COUNT(*) as total'))
                ->whereHas('order', fn ($query) => $this->applyOrderFilters($query, $filters, $user))
                ->groupBy('covernote_status')
                ->get()
                ->map(function ($item) {
                    $rawStatus = $item->covernote_status;
                    $status = $rawStatus instanceof TrackCCovernoteStatus
                        ? $rawStatus->value
                        : TrackCCovernoteStatus::tryFrom((string) $rawStatus)?->value;

                    return [
                        'status' => $status ?? 'belum_ada',
                        'total' => (int) $item->total,
                    ];
                }),
            'outstandingOrders' => (clone $orders)
                ->with(['branch:id,code,name', 'notary:id,name'])
                ->whereNotIn('status', $closedStatuses)
                ->latest()
                ->paginate(10, ['id', 'order_no', 'branch_id', 'notary_id', 'customer_name', 'no_rekening', 'status', 'risk_flag', 'created_at', 'status_kredit', 'tgl_realisasi', 'tgl_jatuh_tempo', 'kolek', 'core_snapshot'])
                ->withQueryString()
                ->through(fn (Order $order) => [
                    'id' => $order->id,
                    'order_no' => $order->order_no,
                    'customer_name' => $order->customer_name,
                    'no_rekening' => $order->no_rekening,
                    'branch' => $order->branch?->name,
                    'notary' => $order->notary?->name,
                    'status' => $order->status->label(),
                    'risk_flag' => $order->risk_flag,
                    'created_at' => $order->created_at?->format('d M Y'),
                    'status_kredit' => $order->status_kredit,
                    'tgl_realisasi' => $order->tgl_realisasi?->format('d M Y'),
                    'tgl_jatuh_tempo' => $order->tgl_jatuh_tempo?->format('d M Y'),
                    'kolek' => $this->kolekValue($order),
                ]),
            'reportDebtors' => (clone $orders)
                ->with(['branch:id,name', 'notary:id,name'])
                ->latest()
                ->limit(25)
                ->get(['id', 'order_no', 'branch_id', 'notary_id', 'customer_name', 'no_rekening', 'status_kredit', 'tgl_realisasi', 'tgl_jatuh_tempo', 'kolek', 'core_snapshot'])
                ->map(fn (Order $order) => [
                    'id' => $order->id,
                    'order_no' => $order->order_no,
                    'customer_name' => $order->customer_name,
                    'no_rekening' => $order->no_rekening,
                    'branch' => $order->branch?->name,
                    'notary' => $order->notary?->name,
                    'status_kredit' => $order->status_kredit,
                    'tgl_realisasi' => $order->tgl_realisasi?->format('d M Y'),
                    'tgl_jatuh_tempo' => $order->tgl_jatuh_tempo?->format('d M Y'),
                    'kolek' => $this->kolekValue($order),
                ])->values()->all(),
            'documentValidation' => [
                'final_validated' => OrderCollateral::where('doc_status', TrackBDocStatus::FinalDivalidasi->value)->whereHas('order', fn ($query) => $this->applyOrderFilters($query, $filters, $user))->count(),
                'final_uploaded' => OrderCollateral::where('doc_status', TrackBDocStatus::FinalDiunggah->value)->whereHas('order', fn ($query) => $this->applyOrderFilters($query, $filters, $user))->count(),
            ],
            'stageSummary' => collect(OrderStages::activeGroups())->map(function (array $stage, string $key) use ($orders) {
                return [
                    'key' => $key,
                    'label' => $stage['label'],
                    'total' => (clone $orders)->whereIn('status', $stage['statuses'])->count(),
                ];
            })->values()->all(),
            'monthlyTrend' => $this->monthlyTrend($orders),
            'stalledOrders' => (clone $orders)
                ->with(['branch:id,code,name', 'notary:id,name'])
                ->whereNotIn('status', $closedStatuses)
                ->where('updated_at', '<', now()->subDays(7))
                ->latest('updated_at')
                ->limit(10)
                ->get(['id', 'order_no', 'branch_id', 'notary_id', 'customer_name', 'status', 'risk_flag', 'updated_at'])
                ->map(fn (Order $order) => [
                    'id' => $order->id,
                    'order_no' => $order->order_no,
                    'customer_name' => $order->customer_name,
                    'branch' => $order->branch?->name,
                    'notary' => $order->notary?->name,
                    'status' => $order->status->label(),
                    'risk_flag' => (bool) $order->risk_flag,
                    'updated_at' => $order->updated_at?->format('d M Y'),
                ])->values()->all(),
        ]);
    }

    private function monthlyTrend($orders): array
    {
        $monthExpression = DB::connection()->getDriverName() === 'sqlite'
            ? "strftime('%Y-%m', created_at)"
            : "DATE_FORMAT(created_at, '%Y-%m')";

        return (clone $orders)
            ->selectRaw("{$monthExpression} as month")
            ->selectRaw('COUNT(*) as total_orders')
            ->selectRaw('SUM(CASE WHEN status = ? THEN 1 ELSE 0 END) as completed_orders', [TrackAStatus::Selesai->value])
            ->groupBy('month')
            ->orderBy('month')
            ->get()
            ->map(fn ($row) => [
                'month' => $row->month,
                'total_orders' => (int) $row->total_orders,
                'completed_orders' => (int) $row->completed_orders,
            ])->all();
    }

    private function kolekValue(Order $order): mixed
    {
        return data_get($order->core_snapshot, 'kolek', $order->kolek);
    }

    private function applyOrderFilters($query, array $filters, User $user): void
    {
        $query
            ->submitted()
            ->visibleTo($user)
            ->where('status', '!=', TrackAStatus::PerluPengalihanNotaris->value)
            ->when($filters['branch_id'] ?? null, fn ($query, int $branchId) => $query->where('branch_id', $branchId))
            ->when($filters['notary_id'] ?? null, fn ($query, int $notaryId) => $query->where('notary_id', $notaryId))
            ->when($filters['date_from'] ?? null, fn ($query, string $date) => $query->whereDate('orders.created_at', '>=', $date))
            ->when($filters['date_to'] ?? null, fn ($query, string $date) => $query->whereDate('orders.created_at', '<=', $date));
    }

    private function filteredOrders(array $filters, User $user)
    {
        return Order::query()->submitted()->visibleTo($user)
            ->where('status', '!=', TrackAStatus::PerluPengalihanNotaris->value)
            ->when($filters['branch_id'] ?? null, fn ($query, int $branchId) => $query->where('branch_id', $branchId))
            ->when($filters['notary_id'] ?? null, fn ($query, int $notaryId) => $query->where('notary_id', $notaryId))
            ->when($filters['date_from'] ?? null, fn ($query, string $date) => $query->whereDate('orders.created_at', '>=', $date))
            ->when($filters['date_to'] ?? null, fn ($query, string $date) => $query->whereDate('orders.created_at', '<=', $date));
    }
}
