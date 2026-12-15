<?php

namespace App\Http\Controllers\Simontok;

use App\Enums\OrderDocumentType;
use App\Enums\TrackAStatus;
use App\Enums\TrackBDocStatus;
use App\Enums\TrackCCovernoteStatus;
use App\Enums\TrackDPaymentStatus;
use App\Http\Controllers\Controller;
use App\Models\Branch;
use App\Models\CollateralType;
use App\Models\DocumentChecklist;
use App\Models\JobType;
use App\Models\Notary;
use App\Models\Order;
use App\Models\OrderChecklist;
use App\Models\OrderCollateral;
use App\Models\OrderDocument;
use App\Models\SlaPolicy;
use App\Models\TemporaryOrderDocument;
use App\Services\Core\CoreOrderSnapshot;
use App\Support\Audit;
use App\Support\DocumentArchiveService;
use App\Support\InAppNotification;
use App\Support\OrderStages;
use App\Support\OrderRisk;
use App\Support\TemporaryOrderDocuments;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class OrderController extends Controller
{
    private const PAYMENT_SCHEMES = ['Bayar awal', 'Bayar sebagian', 'Bayar setelah selesai'];

    public function __construct(private readonly CoreOrderSnapshot $coreSnapshot) {}

    public function index(Request $request): Response
    {
        $filters = $request->validate([
            'search' => ['nullable', 'string', 'max:100'],
            'status' => ['nullable', 'string', Rule::in(array_map(fn (TrackAStatus $status) => $status->value, OrderStages::visibleStatuses()))],
            'risk' => ['nullable', Rule::in(['1', '0'])],
            'sla' => ['nullable', Rule::in(['due_soon', 'overdue'])],
            'payment' => ['nullable', Rule::in(['none', 'requested', 'paid'])],
            'active' => ['nullable', Rule::in(['1'])],
            'closed' => ['nullable', Rule::in(['1'])],
            'stage' => ['nullable', 'string', Rule::in(OrderStages::keys())],
            'age' => ['nullable', Rule::in(['0-7', '8-14', '15-30', 'gt-30'])],
            'covernote' => ['nullable', Rule::in(['expired', 'due7', 'due14', 'due30'])],
            'doc' => ['nullable', 'string', Rule::in(array_map(fn (TrackBDocStatus $status) => $status->value, TrackBDocStatus::cases()))],
            'sort' => ['nullable', Rule::in(['order_no', 'customer_name', 'branch', 'notary', 'status', 'sla', 'covernote_end', 'documents_count', 'payment_status', 'created_at'])],
            'direction' => ['nullable', Rule::in(['asc', 'desc'])],
        ]);
        $closedStatuses = OrderStages::closedStatuses();
        $branchScopeId = $request->user()->branchScopeId();

        $visibleOrders = Order::query()->submitted()->visibleTo($request->user())->where('status', '!=', TrackAStatus::PerluPengalihanNotaris->value);
        OrderRisk::refreshMatching(clone $visibleOrders);

        $sort = $filters['sort'] ?? 'created_at';
        $direction = $filters['direction'] ?? 'desc';
        $applyRiskCondition = static function ($query): void {
            $query->whereNotIn('status', OrderStages::closedStatuses())
                ->where(function ($risk): void {
                    $risk->where('risk_flag', true)
                        ->orWhereDate('covernote_end', '<', today())
                        ->orWhereHas('collaterals.jobs', fn ($jobs) => OrderRisk::constrainOverdueJobs($jobs));
                });
        };

        return Inertia::render('simontok/orders/index', [
            'orders' => Order::query()
                ->submitted()
                ->visibleTo($request->user())
                ->where('status', '!=', TrackAStatus::PerluPengalihanNotaris->value)
                ->with([
                    'branch:id,code,name',
                    'notary:id,name',
                    'paymentRequest:id,order_id,status',
                    'collaterals.jobs.progress',
                    'stepFees',
                ])
                ->withCount(['collaterals', 'documents'])
                ->when($filters['search'] ?? null, function ($query, string $search) {
                    $query->where(function ($query) use ($search) {
                        $query->where('order_no', 'like', "%{$search}%")
                            ->orWhere('customer_name', 'like', "%{$search}%")
                            ->orWhere('no_rekening', 'like', "%{$search}%");
                    });
                })
                ->when($filters['status'] ?? null, fn ($query, string $status) => $query->whereIn('status', OrderStages::equivalentStatuses($status)))
                ->when(($filters['risk'] ?? null) === '1', $applyRiskCondition)
                ->when(($filters['risk'] ?? null) === '0', fn ($query) => $query->whereNotIn('status', $closedStatuses)->where('risk_flag', false)->where(fn ($query) => $query->whereNull('covernote_end')->orWhereDate('covernote_end', '>=', today()))->whereDoesntHave('collaterals.jobs', fn ($jobs) => OrderRisk::constrainOverdueJobs($jobs)))
                ->when(($filters['sla'] ?? null) === 'due_soon', fn ($query) => $query->whereHas('collaterals', fn ($query) => $query->whereBetween('sla_due_at', [now(), now()->addDays(7)])))
                ->when(($filters['sla'] ?? null) === 'overdue', fn ($query) => $query->whereHas('collaterals.jobs', fn ($jobs) => OrderRisk::constrainOverdueJobs($jobs)))
                ->when(($filters['payment'] ?? null) === 'none', fn ($query) => $query->doesntHave('paymentRequest'))
                ->when(($filters['payment'] ?? null) === 'requested', fn ($query) => $query->whereHas('paymentRequest', fn ($query) => $query->whereIn('status', ['diajukan', 'diverifikasi_admin', 'disetujui'])))
                ->when(($filters['payment'] ?? null) === 'paid', fn ($query) => $query->whereHas('paymentRequest', fn ($query) => $query->where('status', 'dibayar')))
                ->when($filters['active'] ?? null, fn ($query) => $query->whereNotIn('status', $closedStatuses))
                ->when($filters['closed'] ?? null, fn ($query) => $query->whereIn('status', $closedStatuses))
                ->when($filters['stage'] ?? null, fn ($query, string $stage) => $query->whereIn('status', OrderStages::statuses($stage)))
                // Rentang umur mengikuti matriks aging dashboard: umur = hari penuh sejak order dibuat.
                ->when(($filters['age'] ?? null) === '0-7', fn ($query) => $query->where('created_at', '>', now()->subDays(8)))
                ->when(($filters['age'] ?? null) === '8-14', fn ($query) => $query->where('created_at', '<=', now()->subDays(8))->where('created_at', '>', now()->subDays(15)))
                ->when(($filters['age'] ?? null) === '15-30', fn ($query) => $query->where('created_at', '<=', now()->subDays(15))->where('created_at', '>', now()->subDays(31)))
                ->when(($filters['age'] ?? null) === 'gt-30', fn ($query) => $query->where('created_at', '<=', now()->subDays(31)))
                // Filter covernote dibatasi order aktif agar jumlah daftar sama dengan angka panel dashboard.
                ->when(($filters['covernote'] ?? null) === 'expired', fn ($query) => $query->whereHas('collaterals', fn ($query) => $query->where('covernote_status', TrackCCovernoteStatus::Kedaluwarsa->value))->whereNotIn('status', $closedStatuses))
                ->when(($filters['covernote'] ?? null) === 'due7', fn ($query) => $query->whereHas('collaterals', fn ($query) => $query->whereBetween('covernote_end', [now(), now()->addDays(7)]))->whereNotIn('status', $closedStatuses))
                ->when(($filters['covernote'] ?? null) === 'due14', fn ($query) => $query->whereHas('collaterals', fn ($query) => $query->whereBetween('covernote_end', [now()->addDays(8), now()->addDays(14)]))->whereNotIn('status', $closedStatuses))
                ->when(($filters['covernote'] ?? null) === 'due30', fn ($query) => $query->whereHas('collaterals', fn ($query) => $query->whereBetween('covernote_end', [now()->addDays(15), now()->addDays(30)]))->whereNotIn('status', $closedStatuses))
                ->when($filters['doc'] ?? null, fn ($query, string $docStatus) => $query->whereHas('collaterals', fn ($query) => $query->where('doc_status', $docStatus)))
                ->when($sort === 'order_no', fn ($query) => $query->orderBy('order_no', $direction))
                ->when($sort === 'customer_name', fn ($query) => $query->orderBy('customer_name', $direction))
                ->when($sort === 'branch', fn ($query) => $query->leftJoin('branches as sort_branch', 'orders.branch_id', '=', 'sort_branch.id')->select('orders.*')->orderBy('sort_branch.name', $direction))
                ->when($sort === 'notary', fn ($query) => $query->leftJoin('notaries as sort_notary', 'orders.notary_id', '=', 'sort_notary.id')->select('orders.*')->orderBy('sort_notary.name', $direction))
                ->when($sort === 'status', fn ($query) => $query->orderByRaw('CASE orders.status '.collect(TrackAStatus::cases())->map(fn (TrackAStatus $status, int $index) => 'WHEN '.DB::getPdo()->quote($status->value).' THEN '.$index)->implode(' ').' ELSE 999 END '.$direction))
                ->when($sort === 'sla', fn ($query) => $query->orderByRaw('(SELECT MIN(COALESCE(ocj.sla_due_at, oc.sla_due_at)) FROM order_collateral_jobs ocj JOIN order_collaterals oc ON oc.id = ocj.order_collateral_id WHERE oc.order_id = orders.id AND ocj.sla_due_at IS NOT NULL) '.$direction))
                ->when($sort === 'covernote_end', fn ($query) => $query->orderBy('orders.covernote_end', $direction))
                ->when($sort === 'documents_count', fn ($query) => $query->orderBy('documents_count', $direction))
                ->when($sort === 'payment_status', fn ($query) => $query->leftJoin('payment_requests as sort_payment', 'orders.id', '=', 'sort_payment.order_id')->select('orders.*')->orderByRaw("CASE sort_payment.status WHEN 'diajukan' THEN 1 WHEN 'diverifikasi_admin' THEN 2 WHEN 'disetujui' THEN 3 WHEN 'dibayar' THEN 4 ELSE 0 END {$direction}"))
                ->when($sort === 'created_at', fn ($query) => $query->orderBy('orders.created_at', $direction))
                ->orderBy('orders.id', 'desc')
                ->paginate(15)
                ->withQueryString()
                ->through(function (Order $order) use ($closedStatuses): array {
                    $activeSlaDueAt = OrderRisk::activeSlaDueAt($order);

                    return [
                        'id' => $order->id,
                        'order_no' => $order->order_no,
                        'customer_name' => $order->customer_name,
                        'no_rekening' => $order->no_rekening,
                        'status' => $order->status->label(),
                        'branch' => $order->branch?->name,
                        'notary' => $order->notary?->name,
                        'created_at' => $order->created_at?->format('d M Y'),
                        'sent_to_notary_at' => $order->sent_to_notary_at?->format('d M Y H:i'),
                        'risk_flag' => $order->risk_flag,
                        'is_closed' => in_array($order->status->value, $closedStatuses, true),
                        'sla_due_at' => $activeSlaDueAt?->format('d M Y'),
                        'sla_state' => match (true) {
                            ! $activeSlaDueAt => 'none',
                            $activeSlaDueAt->lt(now()) => 'overdue',
                            $activeSlaDueAt->lte(now()->addDays(7)) => 'due_soon',
                            default => 'on_track',
                        },
                        'covernote_due_at' => $order->covernote_end?->format('d M Y'),
                        'covernote_state' => match (true) {
                            ! $order->covernote_end => 'none',
                            $order->covernote_end->lt(today()) => 'overdue',
                            $order->covernote_end->lte(today()->addDays(7)) => 'due_soon',
                            default => 'on_track',
                        },
                        'payment_status' => $order->paymentRequest?->status?->label() ?? 'Belum ada tagihan',
                        'collaterals_count' => $order->collaterals_count,
                        'documents_count' => $order->documents_count,
                    ];
                }),
            'filters' => [
                'search' => $filters['search'] ?? '',
                'status' => $filters['status'] ?? '',
                'risk' => $filters['risk'] ?? '',
                'sla' => $filters['sla'] ?? '',
                'payment' => $filters['payment'] ?? '',
                'active' => $filters['active'] ?? '',
                'closed' => $filters['closed'] ?? '',
                'stage' => $filters['stage'] ?? '',
                'age' => $filters['age'] ?? '',
                'covernote' => $filters['covernote'] ?? '',
                'doc' => $filters['doc'] ?? '',
                'sort' => $sort,
                'direction' => $direction,
            ],
            'statuses' => collect(OrderStages::visibleStatuses())->map(fn (TrackAStatus $status) => [
                'value' => $status->value,
                'label' => $status->label(),
            ]),
            'stages' => collect(OrderStages::groups())
                ->map(fn (array $group, string $key) => ['value' => $key, 'label' => $group['label']])
                ->values()
                ->all(),
            'orderSummary' => [
                'total' => (clone $visibleOrders)->count(),
                'safe' => (clone $visibleOrders)->whereNotIn('status', $closedStatuses)->where('risk_flag', false)->where(fn ($query) => $query->whereNull('covernote_end')->orWhereDate('covernote_end', '>=', today()))->whereDoesntHave('collaterals.jobs', fn ($jobs) => OrderRisk::constrainOverdueJobs($jobs))->count(),
                'risk' => (clone $visibleOrders)->where($applyRiskCondition)->count(),
                'closed' => (clone $visibleOrders)->whereIn('status', $closedStatuses)->count(),
                'billing_queue' => (clone $visibleOrders)->whereHas('paymentRequest', fn ($query) => $query->whereIn('status', ['diajukan', 'diverifikasi_admin', 'disetujui']))->count(),
            ],
            'createOptions' => [
                'branches' => Branch::where('is_active', true)->when($branchScopeId, fn ($query) => $query->whereKey($branchScopeId))->orderBy('name')->get(['id', 'code', 'name']),
                'notaries' => Notary::availableForOrders()->when(! config('uat.emergency_only'), fn ($query) => $query->whereHas('users', fn ($query) => $query->where('is_active', true)))->when($branchScopeId, fn ($query) => $query->whereHas('branches', fn ($query) => $query->whereKey($branchScopeId)->where('branch_notary.is_active', true)))->orderBy('name')->get(['id', 'name']),
                'jobTypes' => JobType::where('is_active', true)->orderBy('name')->get(['id', 'code', 'name']),
            ],
        ]);
    }

    public function storeCollateralType(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
        ]);

        $this->rememberCollateralType($data['name']);

        return back()->with('success', 'Jenis agunan ditambahkan ke pilihan.');
    }

    public function create(Request $request): RedirectResponse
    {
        $branchId = $this->userBranchScope($request);
        $branch = Branch::where('is_active', true)
            ->when($branchId, fn ($query) => $query->whereKey($branchId))
            ->whereHas('notaries', fn ($query) => $query->availableForOrders()
                ->where('branch_notary.is_active', true)
                ->when(! config('uat.emergency_only'), fn ($query) => $query->whereHas('users', fn ($users) => $users->where('is_active', true))))
            ->orderBy('name')
            ->first();

        abort_unless($branch, 422, 'Belum ada cabang dengan notaris rekanan siap menerima order. Lengkapi PKS, akun portal aktif, dan hubungan cabang pada master notaris.');

        $notary = Notary::availableForOrders()
            ->when(! config('uat.emergency_only'), fn ($query) => $query->whereHas('users', fn ($query) => $query->where('is_active', true)))
            ->whereHas('branches', fn ($query) => $query->whereKey($branch->id)->where('branch_notary.is_active', true))
            ->orderBy('name')
            ->first();

        abort_unless($branch && $notary, 422, 'Cabang atau notaris rekanan belum tersedia untuk membuat order.');

        $order = DB::transaction(function () use ($request, $branch, $notary) {
            $order = Order::create([
                'order_no' => $this->makeOrderNo(),
                'branch_id' => $branch->id,
                'notary_id' => $notary->id,
                'customer_name' => '',
                'no_rekening' => '',
                'status' => TrackAStatus::Draft,
                'created_by' => $request->user()->id,
            ]);

            $order->statusHistories()->create([
                'track' => 'A',
                'to_status' => TrackAStatus::Draft->value,
                'actor_type' => 'user',
                'actor_id' => $request->user()->id,
                'reason' => 'Draft order baru dibuka untuk dilengkapi.',
            ]);

            Audit::record($request, 'orders', $order, 'create_draft', 'Draft order baru dibuka.', []);

            return $order;
        });

        return to_route('orders.show', $order);
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $this->validatedDraftData($request);
        $this->authorizeBranchAssignment($request, (int) $data['branch_id']);

        $order = DB::transaction(function () use ($data, $request) {
            $order = Order::create([
                ...collect($data)->except('collaterals')->all(),
                'order_no' => $this->makeOrderNo(),
                'status' => TrackAStatus::Draft,
                'created_by' => $request->user()->id,
            ]);

            foreach ($data['collaterals'] as $collateralData) {
                $this->rememberCollateralType($collateralData['nama_agunan'] ?? null);
                $jobs = $collateralData['jobs'] ?? [];
                if ($jobs === []) {
                    continue;
                }
                $primaryJob = $jobs[0];
                $sla = $this->resolveSla($primaryJob, (int) $data['branch_id'], $data['tgl_masuk_notaris'] ?? null);
                $collateral = $order->collaterals()->create([
                    ...collect($collateralData)->except(['id', 'jobs', 'job_type_id', 'deskripsi_pekerjaan', 'sla_days', 'sla_override_reason'])->all(),
                    'job_type_id' => $primaryJob['job_type_id'],
                    'doc_status' => TrackBDocStatus::MenungguVerifikasi,
                    'covernote_status' => null,
                    ...$sla,
                ]);

                $this->syncCollateralJobs($collateral, $jobs, (int) $data['branch_id'], $data['tgl_masuk_notaris'] ?? null);
                $this->seedOrderChecklists($order, $collateral, collect($jobs)->pluck('job_type_id')->map(fn ($id) => (int) $id)->all());
            }

            $order->statusHistories()->create([
                'track' => 'A',
                'to_status' => TrackAStatus::Draft->value,
                'actor_type' => 'user',
                'actor_id' => $request->user()->id,
                'reason' => 'Draft order dibuat oleh admin legal.',
            ]);

            Audit::record($request, 'orders', $order, 'create', 'Order dibuat.', [
                'after' => $order->only(['order_no', 'branch_id', 'notary_id', 'customer_name', 'no_rekening', 'status']),
            ]);

            return $order;
        });

        return to_route('orders.show', $order)->with('success', 'Order dibuat.');
    }

    public function show(Request $request, Order $order): Response
    {
        $this->authorizeVisibleOrder($request, $order);
        $order->load([
            'branch:id,code,name',
            'notary:id,name,email,phone,bank_name,bank_account_number,bank_account_name',
            'maker:id,name',
            'collaterals.jobType:id,code,name',
            'collaterals.jobType.steps:id,job_type_id,name,sort_order,is_active',
            'collaterals.jobs.jobType:id,code,name',
            'stepFees' => fn ($query) => $query->orderBy('order_collateral_id')->orderBy('sort_order')->orderBy('id'),
            'collaterals.checklists.documentChecklist:id,name,is_active,is_required',
            'collaterals.checklists.job:id,job_type_id',
            'collaterals.checklists.job.jobType:id,name',
            'collaterals.checklists.orderDocument:id,display_name,original_name,file_size,version,order_collateral_id,uploaded_by,created_at,mime_type',
            'collaterals.checklists.orderDocument.uploader:id,name',
            'collaterals.documents.uploader:id,name',
            'covernoteExtensions.extender:id,name',
            'collaterals.progress.user:id,name',
            'progress.collateral.jobType:id,name',
            'progress.validator:id,name',
            'progress.user:id,name',
            'progressIssues.collateral.jobType:id,name',
            'progressIssues.job.jobType:id,name',
            'progressIssues.creator:id,name',
            'progressIssues.resolver:id,name',
            'documentRequests.requester:id,name',
            'documentRequests.document:id,original_name,file_size,stored_path',
            'documents:id,order_id,document_checklist_id,document_type,display_name,original_name,file_size,version,order_collateral_id,order_collateral_job_id,uploaded_by,validated_by,validated_at,created_at,mime_type',
            'documents.uploader:id,name',
            'documents.collateral.jobType:id,name',
            'paymentRequest.verifier:id,name',
            'paymentRequest.approver:id,name',
            'paymentRequest.rejecter:id,name',
            'paymentRequest.payments.uploader:id,name',
            'statusHistories.actor.jobPosition.role',
            'statusHistories.actor.notary:id,name',
            'statusHistories' => fn ($query) => $query->latest('created_at'),
        ]);
        OrderRisk::refresh($order);

        $paymentBlockers = $this->paymentBlockers($order);
        $paymentStatus = $order->paymentRequest?->getRawOriginal('status');
        $paymentAccount = $request->user()->hasPermission('payments.pay') ? [
            'bank_name' => $order->notary?->bank_name,
            'bank_account_number' => $order->notary?->bank_account_number,
            'bank_account_name' => $order->notary?->bank_account_name,
        ] : null;
        $order->notary?->makeHidden(['bank_name', 'bank_account_number', 'bank_account_name']);
        $temporaryDocuments = $request->user()->hasPermission('orders.manage') && $this->canEditDraft($order)
            ? TemporaryOrderDocuments::pending($order)->orderByDesc('updated_at')->get()
            : collect();

        return Inertia::render('simontok/orders/show', [
            'order' => $order,
            'temporaryDocuments' => $temporaryDocuments->map->forClient()->values(),
            'temporaryDraftContext' => $temporaryDocuments->first()?->draft_context,
            'coreProvider' => config('core.provider'),
            'documentChecklists' => $this->canEditDraft($order)
                ? $this->documentMastersForOrder($order)
                : [],
            'requiredDocumentIds' => $this->canEditDraft($order)
                ? $this->requiredDocumentIdsForOrder($order)
                : [],
            'canEdit' => $request->user()->hasPermission('orders.manage') && $this->canEditDraft($order),
            'canSubmitApproval' => $request->user()->hasPermission('orders.manage') && $this->canEditDraft($order),
            'canApproveOrder' => $request->user()->hasPermission('orders.approve') && $order->status === TrackAStatus::MenungguApproval,
            'canReassignNotary' => $request->user()->hasPermission('orders.manage') && $order->status === TrackAStatus::PerluPengalihanNotaris,
            'branches' => Branch::where('is_active', true)->when($this->userBranchScope($request), fn ($query, int $branchId) => $query->whereKey($branchId))->orderBy('name')->get(['id', 'code', 'name']),
            'branchLocked' => $this->userBranchScope($request) !== null,
            'notaries' => Notary::availableForOrders()->with(['branches' => fn ($query) => $query->where('branches.is_active', true)->where('branch_notary.is_active', true)])->when(! config('uat.emergency_only'), fn ($query) => $query->whereHas('users', fn ($query) => $query->where('is_active', true)))->when($this->userBranchScope($request), fn ($query, int $branchId) => $query->whereHas('branches', fn ($query) => $query->whereKey($branchId)->where('branch_notary.is_active', true)))->orderBy('name')->get(['id', 'name'])->map(fn (Notary $notary) => ['id' => $notary->id, 'name' => $notary->name, 'branch_ids' => $notary->branches->pluck('id')]),
            'jobTypes' => JobType::where('is_active', true)->orderBy('name')->get(['id', 'code', 'name']),
            'collateralTypes' => $this->collateralTypeOptions(),
            'paymentSchemes' => $this->paymentSchemeOptions(),
            'slaPolicies' => $this->slaPolicies((int) $order->branch_id),
            'paymentBlockers' => $paymentBlockers,
            'paymentAccount' => $paymentAccount,
            'canSettlePayment' => $request->user()->hasPermission('payments.pay')
                && in_array($paymentStatus, [
                    TrackDPaymentStatus::Diajukan->value,
                    TrackDPaymentStatus::DiverifikasiAdmin->value,
                    TrackDPaymentStatus::Disetujui->value,
                ], true)
                && $paymentBlockers === []
                && in_array($order->status, [TrackAStatus::DokumenFinalDiunggah, TrackAStatus::DokumenFisikDiterima], true),
            'canValidateDocuments' => $request->user()->hasPermission('documents.validate'),
            'canValidateProgress' => $request->user()->hasPermission('documents.validate') && ! $request->user()->notary_id,
            'canManageOrder' => $request->user()->hasPermission('orders.manage'),
            'canCancelOrder' => $request->user()->hasPermission('orders.cancel') && ! in_array($order->status, [TrackAStatus::Selesai, TrackAStatus::Dibatalkan], true),
            'stepFees' => $order->stepFees->map(fn ($fee) => [
                'id' => $fee->id,
                'order_collateral_id' => $fee->order_collateral_id,
                'order_collateral_job_id' => $fee->order_collateral_job_id,
                'job_type_step_id' => $fee->job_type_step_id,
                'step_name' => $fee->step_name,
                'amount' => (float) $fee->amount,
            ])->values()->all(),
            'serviceFee' => [
                'main' => (float) ($order->nominal ?? 0),
                'steps' => (float) $order->stepFees->sum('amount'),
                'total' => (float) ($order->nominal ?? 0) + (float) $order->stepFees->sum('amount'),
            ],
            'canManageCovernote' => $request->user()->hasPermission('covernotes.manage'),
            'canExtendCovernote' => $request->user()->hasPermission('covernotes.manage') && $order->canUpdateCovernoteVersion(),
            'canApproveCovernote' => $request->user()->hasPermission('covernotes.approve')
                && ($order->status === TrackAStatus::MenungguApprovalCovernote
                    || ($order->status === TrackAStatus::MenungguApprovalCovernoteKepalaCabang
                        && in_array($request->user()->roleCode(), ['kabid_ops_cabang', 'kadiv_ops_pusat'], true))),
            'canEscalateCovernote' => in_array($request->user()->roleCode(), ['admin_legal_pusat', 'admin_legal_cabang'], true) && $order->status === TrackAStatus::MenungguApprovalCovernote,
            'documentTypes' => [
                ['value' => 'dokumen_awal', 'label' => 'Dokumen awal'],
                ['value' => 'draft', 'label' => 'Draft'],
                ['value' => 'resi_bpn', 'label' => 'Resi BPN'],
                ['value' => 'final', 'label' => 'Dokumen final'],
                ['value' => 'lainnya', 'label' => 'Lainnya'],
            ],
        ]);
    }

    public function edit(Request $request, Order $order): Response
    {
        $this->authorizeVisibleOrder($request, $order);
        abort_unless($this->canEditDraft($order), 403);
        $order->load('collaterals.jobs');

        return Inertia::render('simontok/orders/edit', [
            'order' => $order,
            'branches' => Branch::where('is_active', true)->when($this->userBranchScope($request), fn ($query, int $branchId) => $query->whereKey($branchId))->orderBy('name')->get(['id', 'code', 'name']),
            'notaries' => Notary::availableForOrders()->when($this->userBranchScope($request), fn ($query, int $branchId) => $query->whereHas('branches', fn ($query) => $query->whereKey($branchId)->where('branch_notary.is_active', true)))->orderBy('name')->get(['id', 'name']),
            'jobTypes' => JobType::where('is_active', true)->orderBy('name')->get(['id', 'code', 'name']),
            'collateralTypes' => $this->collateralTypeOptions(),
            'paymentSchemes' => $this->paymentSchemeOptions(),
            'slaPolicies' => $this->slaPolicies((int) $order->branch_id),
        ]);
    }

    public function update(Request $request, Order $order): RedirectResponse
    {
        $this->authorizeVisibleOrder($request, $order);
        abort_unless($this->canEditDraft($order), 403);

        $data = $this->validatedDraftData($request, $order);
        $this->authorizeBranchAssignment($request, (int) $data['branch_id']);

        DB::transaction(fn () => $this->saveDraftData($request, $order, $data));

        return to_route('orders.show', $order)->with('success', 'Order diperbarui.');
    }

    private function saveDraftData(Request $request, Order $order, array $data): array
    {
        $before = $order->load('collaterals')->toArray();

        $order->update(collect($data)->except('collaterals')->all());

        $submittedCollateralIds = collect($data['collaterals'])
            ->pluck('id')
            ->filter()
            ->map(fn ($id) => (int) $id);
        $order->collaterals()
            ->whereNotIn('id', $submittedCollateralIds)
            ->whereDoesntHave('documents')
            ->whereDoesntHave('progress')
            ->delete();

        $savedCollaterals = [];
        foreach ($data['collaterals'] as $index => $collateralData) {
            unset($collateralData['draft_key']);
            $this->rememberCollateralType($collateralData['nama_agunan'] ?? null);
            $jobs = $collateralData['jobs'] ?? [];
            if ($jobs === []) {
                continue;
            }
            $primaryJob = $jobs[0];
            $collateral = ! empty($collateralData['id'])
                ? $order->collaterals()->findOrFail($collateralData['id'])
                : $order->collaterals()->create([
                    ...collect($collateralData)->except(['id', 'jobs', 'job_type_id', 'deskripsi_pekerjaan', 'sla_days', 'sla_override_reason'])->all(),
                    'job_type_id' => $primaryJob['job_type_id'],
                    'doc_status' => TrackBDocStatus::MenungguVerifikasi,
                    'covernote_status' => null,
                    ...$this->resolveSla($primaryJob, (int) $data['branch_id'], $data['tgl_masuk_notaris'] ?? null),
                ]);

            $collateral->update([
                ...collect($collateralData)->except(['id', 'jobs', 'job_type_id', 'deskripsi_pekerjaan', 'sla_days', 'sla_override_reason'])->all(),
                'job_type_id' => $primaryJob['job_type_id'],
                ...$this->resolveSla($primaryJob, (int) $data['branch_id'], $data['tgl_masuk_notaris'] ?? null),
            ]);
            $this->syncCollateralJobs($collateral, $jobs, (int) $data['branch_id'], $data['tgl_masuk_notaris'] ?? null);
            $this->seedOrderChecklists($order, $collateral, collect($jobs)->pluck('job_type_id')->map(fn ($id) => (int) $id)->all());
            $savedCollaterals[$index] = $collateral->fresh(['jobs', 'checklists.documentChecklist']);
        }

        Audit::record($request, 'orders', $order, 'update', 'Draft order diperbarui.', [
            'before' => $before,
            'after' => $order->fresh('collaterals')->toArray(),
        ]);

        return $savedCollaterals;
    }

    public function send(Request $request, Order $order): RedirectResponse
    {
        $this->authorizeVisibleOrder($request, $order);
        abort_unless($order->status === TrackAStatus::DisetujuiKepalaCabang && $order->sent_to_notary_at === null, 403);
        $this->ensureReadyToSend($order);

        DB::transaction(function () use ($request, $order) {
            $before = $order->only(['status', 'sent_to_notary_at']);

            $order->update([
                'status' => TrackAStatus::MenungguVerifikasiNotaris,
                'sent_to_notary_at' => now(),
            ]);

            $order->statusHistories()->create([
                'track' => 'A',
                'from_status' => TrackAStatus::DisetujuiKepalaCabang->value,
                'to_status' => TrackAStatus::MenungguVerifikasiNotaris->value,
                'actor_type' => 'user',
                'actor_id' => $request->user()->id,
                'reason' => 'Order dikirim ke notaris.',
            ]);

            Audit::record($request, 'orders', $order, 'send', 'Order dikirim ke notaris.', [
                'before' => $before,
                'after' => $order->only(['status', 'sent_to_notary_at']),
            ]);

            InAppNotification::forNotary(
                $order,
                'Order baru diterima',
                "Order {$order->order_no} untuk {$order->customer_name} menunggu verifikasi dokumen.",
            );
        });

        return back()->with('success', 'Order dikirim ke notaris.');
    }

    public function submitForApproval(Request $request, Order $order): RedirectResponse
    {
        $this->authorizeVisibleOrder($request, $order);
        abort_unless($this->canEditDraft($order), 403);
        $temporaryIds = $request->validate([
            'temporary_document_ids' => ['nullable', 'array', 'max:100'],
            'temporary_document_ids.*' => ['required', 'uuid', 'distinct'],
        ])['temporary_document_ids'] ?? [];
        $uploads = $request->validate([
            'draft_documents' => ['nullable', 'array'],
            'draft_documents.*.collateral_index' => ['required', 'integer', 'min:0'],
            'draft_documents.*.checklist_master_id' => ['nullable', 'integer', 'exists:document_checklists,id'],
            'draft_documents.*.job_type_id' => ['nullable', 'integer', 'exists:job_types,id'],
            'draft_documents.*.display_name' => ['nullable', 'string', 'max:255'],
            'draft_documents.*.file' => ['required', 'file', 'mimes:pdf', 'max:10240'],
        ])['draft_documents'] ?? [];
        $storedPaths = [];
        try {
            DB::transaction(function () use ($request, $order, $uploads, $temporaryIds, &$storedPaths) {
                $order = Order::whereKey($order->id)->lockForUpdate()->firstOrFail();
                abort_unless($this->canEditDraft($order), 422, 'Order sudah diajukan. Muat ulang halaman.');

                $data = $this->validatedDraftData($request, $order);
                $saved = $this->saveDraftData($request, $order, $data);
                $this->storeDraftDocuments($request, $order, $uploads, $saved, $storedPaths);
                app(TemporaryOrderDocuments::class)->promote($request, $order, $temporaryIds, $saved, $data['collaterals']);

                $readyOrder = $order->fresh();
                $this->ensureReadyToSend($readyOrder);
                $readyOrder->update(['required_document_snapshot' => $this->requiredDocumentSnapshot($readyOrder)]);
                $fromStatus = $order->status->value;
                $isResubmission = $order->status === TrackAStatus::PerluPerbaikanOrder;
                $order->update(['status' => TrackAStatus::MenungguApproval]);
                $order->statusHistories()->create([
                    'track' => 'A',
                    'from_status' => $fromStatus,
                    'to_status' => TrackAStatus::MenungguApproval->value,
                    'actor_type' => 'user',
                    'actor_id' => $request->user()->id,
                    'reason' => $isResubmission
                        ? 'Order diperbaiki dan diajukan ulang untuk approval cabang.'
                        : 'Order diajukan untuk approval cabang.',
                ]);
                Audit::record($request, 'orders', $order, 'submit_approval', 'Order diajukan untuk approval.', []);
                InAppNotification::forBranchApprovers($order, 'Order menunggu approval', "Order {$order->order_no} menunggu review approver cabang.");
            });
        } catch (\Throwable $exception) {
            Storage::disk('local')->delete($storedPaths);
            throw $exception;
        }

        return back()->with('success', 'Order diajukan untuk approval cabang.');
    }

    private function storeDraftDocuments(Request $request, Order $order, array $uploads, array $savedCollaterals, array &$storedPaths): void
    {
        foreach ($uploads as $upload) {
            $collateral = $savedCollaterals[(int) $upload['collateral_index']] ?? null;
            if (! $collateral instanceof OrderCollateral) {
                throw ValidationException::withMessages(['draft_documents' => 'Agunan dokumen tidak sesuai dengan order.']);
            }

            $checklist = null;
            if (! empty($upload['checklist_master_id'])) {
                $checklist = OrderChecklist::query()
                    ->where('order_id', $order->id)
                    ->where('order_collateral_id', $collateral->id)
                    ->where('document_checklist_id', $upload['checklist_master_id'])
                    ->when($upload['job_type_id'] ?? null, function ($query, $jobTypeId) use ($collateral) {
                        $job = $collateral->jobs()->where('job_type_id', $jobTypeId)->first();
                        $query->where('order_collateral_job_id', $job?->id);
                    })
                    ->when(! ($upload['job_type_id'] ?? null), fn ($query) => $query->whereNull('order_collateral_job_id'))
                    ->first();

                if (! $checklist) {
                    throw ValidationException::withMessages(['draft_documents' => 'Checklist dokumen tidak sesuai dengan pekerjaan agunan.']);
                }
            } elseif (blank($upload['display_name'] ?? null)) {
                throw ValidationException::withMessages(['draft_documents' => 'Nama dokumen pendukung wajib diisi.']);
            }

            $file = $upload['file'];
            $path = $file->store("documents/{$order->order_no}", 'local');
            $storedPaths[] = $path;
            $type = $checklist ? OrderDocumentType::DokumenAwal : OrderDocumentType::Lainnya;
            $version = OrderDocument::query()
                ->where('order_id', $order->id)
                ->where('order_collateral_id', $collateral->id)
                ->where('document_type', $type->value)
                ->max('version') + 1;
            $document = $order->documents()->create([
                'order_collateral_id' => $collateral->id,
                'document_type' => $type,
                'display_name' => $upload['display_name'] ?? $checklist?->documentChecklist?->name,
                'version' => $version,
                'original_name' => $file->getClientOriginalName(),
                'stored_name' => basename($path),
                'stored_path' => $path,
                'mime_type' => $file->getMimeType(),
                'file_size' => $file->getSize(),
                'uploaded_by' => $request->user()->id,
            ]);

            if ($checklist) {
                $checklist->update([
                    'order_document_id' => $document->id,
                    'is_checked' => true,
                    'checked_by' => $request->user()->id,
                    'checked_at' => now(),
                ]);
                $checklistName = mb_strtolower(trim((string) $checklist->documentChecklist?->name));
                if ($checklistName !== '') {
                    OrderChecklist::query()
                        ->where('order_id', $order->id)
                        ->where('order_collateral_id', $collateral->id)
                        ->with('documentChecklist')
                        ->get()
                        ->filter(fn (OrderChecklist $item): bool => mb_strtolower(trim((string) $item->documentChecklist?->name)) === $checklistName)
                        ->each(fn (OrderChecklist $item) => $item->update([
                            'order_document_id' => $document->id,
                            'is_checked' => true,
                            'checked_by' => $request->user()->id,
                            'checked_at' => now(),
                        ]));
                }
            }

            DocumentArchiveService::archiveOrderDocument($request, $document);
            Audit::record($request, 'documents', $order, 'upload', 'Dokumen awal disimpan bersama pengajuan order.', [
                'document_id' => $document->id,
                'document_type' => $type->value,
                'collateral_id' => $collateral->id,
            ]);
        }
    }

    public function approve(Request $request, Order $order): RedirectResponse
    {
        $this->authorizeVisibleOrder($request, $order);
        abort_unless($request->user()?->hasPermission('orders.approve'), 403);

        $approvedOrder = DB::transaction(function () use ($request, $order) {
            // Lock the row and re-check the stage inside the transaction so that
            // simultaneous approvals resolve to exactly one successful action.
            $lockedOrder = Order::query()
                ->whereKey($order->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            if ($lockedOrder->status !== TrackAStatus::MenungguApproval) {
                return null;
            }

            $this->ensureReadyToSend($lockedOrder);
            $before = $lockedOrder->only(['status', 'sent_to_notary_at']);
            $approvedAt = now();
            $roleName = $request->user()->role()?->name ?? 'Approver cabang';
            $reason = "Order disetujui oleh {$request->user()->name} ({$roleName}) dan dikirim ke notaris.";
            $customSlaCount = $lockedOrder->collaterals()->where('sla_source', 'override')->count();
            if ($customSlaCount > 0) {
                $reason .= " {$customSlaCount} SLA khusus ikut disetujui.";
            }

            $lockedOrder->update([
                'status' => TrackAStatus::MenungguVerifikasiNotaris,
                'sent_to_notary_at' => $approvedAt,
                'checked_by' => $request->user()->id,
                'checked_at' => $approvedAt,
            ]);
            $lockedOrder->statusHistories()->create([
                'track' => 'A',
                'from_status' => TrackAStatus::MenungguApproval->value,
                'to_status' => TrackAStatus::MenungguVerifikasiNotaris->value,
                'actor_type' => 'user',
                'actor_id' => $request->user()->id,
                'reason' => $reason,
            ]);
            Audit::record($request, 'orders', $lockedOrder, 'approve_and_send', $reason, [
                'before' => $before,
                'after' => $lockedOrder->only(['status', 'sent_to_notary_at', 'checked_by', 'checked_at']),
            ]);

            return $lockedOrder->fresh();
        });

        if ($approvedOrder === null) {
            return back()->with('error', 'Order sudah diproses oleh approver lain. Approval hanya dapat dilakukan satu kali.');
        }

        InAppNotification::forNotary($approvedOrder, 'Order baru diterima', "Order {$approvedOrder->order_no} untuk {$approvedOrder->customer_name} menunggu verifikasi dokumen.");

        return back()->with('success', 'Order disetujui dan dikirim ke notaris.');
    }

    public function returnForRevision(Request $request, Order $order): RedirectResponse
    {
        $this->authorizeVisibleOrder($request, $order);
        abort_unless($request->user()?->hasPermission('orders.approve'), 403);
        abort_unless($order->status === TrackAStatus::MenungguApproval, 403);

        $data = $request->validate(['reason' => ['required', 'string', 'max:2000']]);
        $order->update(['status' => TrackAStatus::PerluPerbaikanOrder]);
        $order->statusHistories()->create([
            'track' => 'A',
            'from_status' => TrackAStatus::MenungguApproval->value,
            'to_status' => TrackAStatus::PerluPerbaikanOrder->value,
            'actor_type' => 'user',
            'actor_id' => $request->user()->id,
            'reason' => $data['reason'],
        ]);
        Audit::record($request, 'orders', $order, 'return_revision', 'Order dikembalikan untuk perbaikan.', ['reason' => $data['reason']]);
        InAppNotification::forUser($order->maker, 'Order perlu perbaikan', "Order {$order->order_no} perlu diperbaiki sebelum approval.");
        InAppNotification::forInternalOrder($order, 'Order perlu direvisi', "Order {$order->order_no} dikembalikan Pimpinan Cabang untuk perbaikan: {$data['reason']}", "/orders/{$order->id}");

        return back()->with('success', 'Order dikembalikan untuk perbaikan.');
    }

    public function cancel(Request $request, Order $order): RedirectResponse
    {
        $this->authorizeVisibleOrder($request, $order);
        abort_unless($request->user()?->hasPermission('orders.cancel'), 403);
        abort_unless(! in_array($order->status, [TrackAStatus::Selesai, TrackAStatus::Dibatalkan], true), 422, 'Order yang sudah ditutup tidak dapat dibatalkan.');
        $data = $request->validate(['reason' => ['required', 'string', 'max:2000']]);
        $before = $order->status;
        $order->update(['status' => TrackAStatus::Dibatalkan]);
        $order->statusHistories()->create([
            'track' => 'A',
            'from_status' => $before->value,
            'to_status' => TrackAStatus::Dibatalkan->value,
            'actor_type' => 'user',
            'actor_id' => $request->user()->id,
            'reason' => $data['reason'],
        ]);
        Audit::record($request, 'orders', $order, 'cancel', 'Order dibatalkan.', ['reason' => $data['reason'], 'from_status' => $before->value]);
        InAppNotification::forNotary($order, 'Order dibatalkan', "Order {$order->order_no} dibatalkan oleh internal.");

        return back()->with('success', 'Order dibatalkan.');
    }

    public function reassignNotary(Request $request, Order $order): RedirectResponse
    {
        $this->authorizeVisibleOrder($request, $order);
        abort_unless($request->user()?->hasPermission('orders.manage'), 403);
        abort_unless($order->status === TrackAStatus::PerluPengalihanNotaris, 422, 'Pengalihan hanya tersedia setelah notaris menolak order.');
        $data = $request->validate([
            'notary_id' => ['required', 'integer', 'exists:notaries,id'],
            'reason' => ['required', 'string', 'max:2000'],
        ]);
        abort_unless(DB::table('branch_notary')->where('branch_id', $order->branch_id)->where('notary_id', $data['notary_id'])->where('is_active', true)->exists(), 422, 'Notaris belum terdaftar sebagai rekanan cabang ini.');
        $beforeNotary = $order->notary_id;
        $order->update(['notary_id' => $data['notary_id'], 'status' => TrackAStatus::MenungguApproval]);
        $order->statusHistories()->create(['track' => 'A', 'from_status' => TrackAStatus::PerluPengalihanNotaris->value, 'to_status' => TrackAStatus::MenungguApproval->value, 'actor_type' => 'user', 'actor_id' => $request->user()->id, 'reason' => $data['reason']]);
        Audit::record($request, 'orders', $order, 'reassign_notary', 'Notaris order dialihkan.', ['from_notary_id' => $beforeNotary, 'to_notary_id' => $data['notary_id'], 'reason' => $data['reason']]);
        InAppNotification::forBranchApprovers($order, 'Order menunggu approval ulang', "Order {$order->order_no} dialihkan ke notaris baru dan menunggu approval.");

        return back()->with('success', 'Notaris berhasil dialihkan. Order menunggu approval Kepala Cabang.');
    }

    public function discardDraft(Request $request, Order $order): RedirectResponse
    {
        $this->authorizeVisibleOrder($request, $order);
        abort_unless($request->user()?->hasPermission('orders.manage'), 403);

        $paths = DB::transaction(function () use ($request, $order): array {
            $lockedOrder = Order::whereKey($order->id)->lockForUpdate()->firstOrFail();
            abort_unless($lockedOrder->status === TrackAStatus::Draft && $lockedOrder->sent_to_notary_at === null, 422, 'Hanya draft yang belum diajukan yang dapat dibatalkan.');

            $paths = TemporaryOrderDocument::where('order_id', $lockedOrder->id)->pluck('stored_path')->all();
            Audit::record($request, 'orders', $lockedOrder, 'discard_draft', 'Draft order dibatalkan sebelum diajukan.', []);
            $lockedOrder->delete();

            return $paths;
        });

        Storage::disk('local')->delete($paths);

        return to_route('orders.index')->with('success', 'Draft order dibatalkan.');
    }

    public function updateChecklist(Request $request, Order $order): RedirectResponse
    {
        $data = $request->validate([
            'checklists' => ['array'],
            'checklists.*' => ['boolean'],
        ]);

        DB::transaction(function () use ($data, $request, $order) {
            $order->load('collaterals.checklists');

            foreach ($order->collaterals as $collateral) {
                foreach ($collateral->checklists as $checklist) {
                    $checked = (bool) ($data['checklists'][$checklist->id] ?? false) && $checklist->order_document_id !== null;
                    $checklist->update([
                        'is_checked' => $checked,
                        'checked_by' => $checked ? $request->user()->id : null,
                        'checked_at' => $checked ? now() : null,
                    ]);
                }
            }

            Audit::record($request, 'orders', $order, 'checklist_update', 'Checklist dokumen awal diperbarui.', [
                'checked_ids' => collect($data['checklists'] ?? [])->filter()->keys()->all(),
            ]);
        });

        return back()->with('success', 'Checklist diperbarui.');
    }

    private function validatedOrderData(Request $request): array
    {
        $data = $request->validate([
            'branch_id' => ['required', 'integer', 'exists:branches,id'],
            'notary_id' => ['required', 'integer', 'exists:notaries,id'],
            'customer_name' => ['required', 'string', 'max:255'],
            'no_rekening' => ['required', 'string', 'max:30'],
            'tgl_realisasi' => ['nullable', 'date'],
            'plafon' => ['nullable', 'numeric', 'min:0'],
            'nominal' => ['nullable', 'numeric', 'min:0'],
            'skema_pembayaran' => ['nullable', 'string', Rule::in(self::PAYMENT_SCHEMES)],
            'keterangan' => ['nullable', 'string'],
            'collaterals' => ['required', 'array', 'min:1'],
            'collaterals.*.job_type_id' => ['required', 'integer', 'exists:job_types,id'],
            'collaterals.*.agunan_id' => ['nullable', 'string', 'max:50'],
            'collaterals.*.nama_agunan' => ['required', 'string', 'max:255'],
            'collaterals.*.deskripsi_agunan' => ['nullable', 'string'],
        ]);

        $isBranchNotary = DB::table('branch_notary')
            ->where('branch_id', $data['branch_id'])
            ->where('notary_id', $data['notary_id'])
            ->where('is_active', true)
            ->exists();

        if (! $isBranchNotary) {
            throw ValidationException::withMessages([
                'notary_id' => 'Notaris ini belum terdaftar sebagai rekanan cabang yang dipilih.',
            ]);
        }

        if (! Notary::availableForOrders()->whereKey($data['notary_id'])->exists()) {
            throw ValidationException::withMessages([
                'notary_id' => 'Legalitas notaris belum lengkap atau sudah berakhir.',
            ]);
        }

        return $data;
    }

    private function validatedDraftData(Request $request, ?Order $order = null): array
    {
        $selection = $request->validate([
            'core_account_id' => ['nullable', 'string', 'max:100'],
            'no_rekening' => ['nullable', 'string', 'max:30'],
            'collaterals' => ['nullable', 'array'],
            'collaterals.*' => ['array'],
            'collaterals.*.id' => ['nullable', 'integer'],
            'collaterals.*.agunan_id' => ['nullable', 'string', 'max:50'],
        ]);
        $accountId = $request->exists('core_account_id') ? ($selection['core_account_id'] ?? null) : $order?->core_account_id;
        if ($order?->core_account_id && blank($accountId)) {
            throw ValidationException::withMessages(['core_account_id' => 'Rekening yang sudah dipilih tidak dapat dihapus. Pilih rekening pengganti jika draft belum berisi pekerjaan.']);
        }
        $core = filled($accountId)
            ? $this->coreSnapshot->prepare($accountId, $request->input('collaterals') ?? [], $request->user(), $order, $selection['no_rekening'] ?? $order?->no_rekening)
            : [];
        if ($core !== []) {
            $request->merge(collect($core)->only(['core_account_id', 'branch_id', 'customer_name', 'no_rekening', 'tgl_realisasi', 'tgl_jatuh_tempo', 'plafon', 'kolek', 'status_kredit', 'collaterals'])->all());
        }

        $data = $request->validate([
            'branch_id' => ['required', 'integer', 'exists:branches,id'],
            'notary_id' => ['required', 'integer', 'exists:notaries,id'],
            'core_account_id' => ['nullable', 'string', 'max:100'],
            'customer_name' => ['required', 'string', 'max:255'],
            'no_rekening' => ['required', 'string', 'max:30'],
            'tgl_realisasi' => ['nullable', 'date'],
            'tgl_jatuh_tempo' => ['nullable', 'date'],
            'plafon' => ['nullable', 'numeric', 'min:0'],
            'nominal' => ['nullable', 'numeric', 'min:0'],
            'skema_pembayaran' => ['nullable', 'string', Rule::in(self::PAYMENT_SCHEMES)],
            'keterangan' => ['nullable', 'string'],
            'collaterals' => ['nullable', 'array'],
            'collaterals.*.job_type_id' => ['nullable', 'integer', 'exists:job_types,id'],
            'collaterals.*.jobs' => ['nullable', 'array'],
            'collaterals.*.jobs.*.job_type_id' => ['nullable', 'integer', 'exists:job_types,id'],
            'collaterals.*.jobs.*.deskripsi_pekerjaan' => ['nullable', 'string', 'max:2000'],
            'collaterals.*.jobs.*.sla_days' => ['nullable', 'integer', 'min:1', 'max:365'],
            'collaterals.*.jobs.*.sla_override_reason' => ['nullable', 'string', 'max:2000'],
            'collaterals.*.id' => ['nullable', 'integer', 'exists:order_collaterals,id'],
            'collaterals.*.draft_key' => ['nullable', 'uuid'],
            'collaterals.*.agunan_id' => ['nullable', 'string', 'max:50'],
            'collaterals.*.nama_agunan' => ['nullable', 'string', 'max:255'],
            'collaterals.*.deskripsi_agunan' => ['nullable', 'string'],
            'collaterals.*.deskripsi_pekerjaan' => ['nullable', 'string', 'max:2000'],
            'collaterals.*.sla_days' => ['nullable', 'integer', 'min:1', 'max:365'],
            'collaterals.*.sla_override_reason' => ['nullable', 'string', 'max:2000'],
        ], [
            'collaterals.*.jobs.*.job_type_id.required' => 'Pilih jenis pekerjaan untuk agunan ini.',
            'collaterals.*.jobs.*.job_type_id.exists' => 'Jenis pekerjaan yang dipilih tidak tersedia.',
            'collaterals.*.nama_agunan.required' => 'Jenis agunan wajib diisi.',
            'collaterals.*.jobs.*.sla_days.integer' => 'SLA pekerjaan harus berupa angka hari.',
            'collaterals.*.jobs.*.sla_override_reason.required' => 'Alasan perubahan SLA wajib diisi.',
        ]);

        $data = [...$data, ...collect($core)->only(['core_customer_id', 'core_branch_code', 'core_snapshot', 'core_synced_at', 'tgl_realisasi', 'tgl_jatuh_tempo', 'plafon', 'kolek', 'status_kredit'])->all()];

        $this->authorizeBranchAssignment($request, (int) $data['branch_id']);

        if (! Notary::availableForOrders()->whereKey($data['notary_id'])
            ->when(! config('uat.emergency_only'), fn ($query) => $query->whereHas('users', fn ($query) => $query->where('is_active', true)))
            ->whereHas('branches', fn ($query) => $query->whereKey($data['branch_id'])->where('branch_notary.is_active', true))
            ->exists()) {
            throw ValidationException::withMessages([
                'notary_id' => 'Pilih notaris rekanan aktif untuk cabang rekening ini, dengan PKS dan akun portal yang tersedia.',
            ]);
        }

        foreach ($data['collaterals'] ?? [] as $index => $collateralData) {
            $jobs = array_values(array_filter($collateralData['jobs'] ?? [], fn ($job) => filled($job['job_type_id'] ?? null)));
            if ($order && filled($collateralData['id'] ?? null) && ! $order->collaterals()->whereKey($collateralData['id'])->exists()) {
                throw ValidationException::withMessages(["collaterals.{$index}.id" => 'Agunan bukan milik order ini.']);
            }
            if ($jobs === [] && ($collateralData['job_type_id'] ?? null)) {
                $jobs = [[
                    'job_type_id' => $collateralData['job_type_id'],
                    'deskripsi_pekerjaan' => $collateralData['deskripsi_pekerjaan'] ?? null,
                    'sla_days' => $collateralData['sla_days'] ?? null,
                    'sla_override_reason' => $collateralData['sla_override_reason'] ?? null,
                ]];
            }
            if ($jobs === []) {
                $data['collaterals'][$index]['jobs'] = [];

                continue;
            }
            foreach ($jobs as $jobIndex => $job) {
                $sla = $this->resolveSla($job, (int) $data['branch_id'], $data['tgl_masuk_notaris'] ?? null);
                if ($sla['sla_source'] === 'override' && blank($job['sla_override_reason'] ?? null)) {
                    throw ValidationException::withMessages([
                        "collaterals.{$index}.jobs.{$jobIndex}.sla_override_reason" => 'Alasan wajib diisi jika SLA diubah dari nilai standar.',
                    ]);
                }
            }
            $data['collaterals'][$index]['jobs'] = $jobs;
            $data['collaterals'][$index]['job_type_id'] = $jobs[0]['job_type_id'];
        }

        return [...$data, 'collaterals' => $data['collaterals'] ?? []];
    }

    private function ensureReadyToSend(Order $order): void
    {
        $order->loadMissing('collaterals.jobs', 'documents');
        $missing = [];

        if ($order->core_account_id) {
            $sourceIds = collect($order->core_snapshot['collaterals'] ?? [])->pluck('collateral_id')->sort()->values()->all();
            $savedIds = $order->collaterals->pluck('agunan_id')->sort()->values()->all();
            if ($sourceIds !== $savedIds) {
                $missing[] = 'jenis pekerjaan untuk seluruh agunan rekening';
            }
        }

        foreach (['branch_id' => 'cabang', 'notary_id' => 'notaris', 'customer_name' => 'nama nasabah', 'no_rekening' => 'nomor rekening'] as $field => $label) {
            if (blank($order->{$field})) {
                $missing[] = $label;
            }
        }

        if (blank($order->skema_pembayaran)) {
            $missing[] = 'skema pembayaran';
        }

        if ($order->collaterals->isEmpty() || $order->collaterals->contains(fn ($collateral) => blank($collateral->job_type_id) || blank($collateral->nama_agunan) || $collateral->jobs->isEmpty())) {
            $missing[] = 'data agunan lengkap';
        }

        if ($order->collaterals->contains(fn ($collateral) => $collateral->sla_source === 'override' && blank($collateral->sla_override_reason))) {
            $missing[] = 'alasan perubahan SLA';
        }

        $requiredDocumentIds = $this->requiredDocumentIdsForOrder($order);
        if ($requiredDocumentIds !== []) {
            $requiredNames = DocumentChecklist::whereIn('id', $requiredDocumentIds)->pluck('name')->map(fn ($name) => mb_strtolower(trim((string) $name)))->unique();
            $uploadedNames = OrderChecklist::query()->where('order_id', $order->id)->whereNotNull('order_document_id')
                ->with('documentChecklist:id,name')->get()->pluck('documentChecklist.name')
                ->filter()->map(fn ($name) => mb_strtolower(trim((string) $name)))->unique();
            $missingNames = $requiredNames->diff($uploadedNames);
            if ($missingNames->isNotEmpty()) {
                $missingLabels = DocumentChecklist::whereIn('id', $requiredDocumentIds)->get(['id', 'name'])
                    ->unique(fn ($document) => mb_strtolower(trim((string) $document->name)))
                    ->filter(fn ($document) => $missingNames->contains(mb_strtolower(trim((string) $document->name))))
                    ->pluck('name')->implode(', ');
                $missing[] = 'dokumen wajib: '.$missingLabels;
            }
        }

        if ($missing !== []) {
            throw ValidationException::withMessages([
                'order' => 'Lengkapi terlebih dahulu: '.implode(', ', $missing).'.',
            ]);
        }
    }

    private function isRequiredOrderChecklist(Order $order, $checklist): bool
    {
        $documentChecklist = $checklist->documentChecklist;
        $name = strtolower(trim((string) $documentChecklist?->name));
        $maritalStatus = strtolower(trim((string) (
            data_get($order->core_snapshot, 'customer.marital_status')
            ?? data_get($order->core_snapshot, 'customer_marital_status')
        )));
        $spouseRequired = $name === 'ktp pasangan'
            && in_array($maritalStatus, ['married', 'kawin', 'menikah'], true);

        return $documentChecklist?->is_active !== false
            && ($checklist->is_required || $spouseRequired);
    }

    private function seedOrderChecklists(Order $order, $collateral, array $jobTypeIds): void
    {
        $jobs = $collateral->jobs->whereIn('job_type_id', $jobTypeIds);
        $checklists = DocumentChecklist::query()
            ->with(['jobTypes' => fn ($query) => $query->whereIn('job_types.id', $jobTypeIds)])
            ->where('is_active', true)
            ->where(function ($query) use ($jobTypeIds): void {
                $query->whereNull('job_type_id')
                    ->orWhereHas('jobTypes', fn ($jobQuery) => $jobQuery->whereIn('job_types.id', $jobTypeIds))
                    ->orWhereIn('job_type_id', $jobTypeIds);
            })
            ->get();

        foreach ($checklists as $checklist) {
            if ($checklist->job_type_id === null && $checklist->jobTypes->isEmpty()) {
                $collateral->checklists()->firstOrCreate([
                    'document_checklist_id' => $checklist->id,
                    'order_collateral_job_id' => null,
                ], ['order_id' => $order->id, 'is_required' => false]);
                continue;
            }

            foreach ($jobs as $job) {
                $pivot = $checklist->jobTypes->firstWhere('id', $job->job_type_id)?->pivot;
                $legacyMatch = (int) $checklist->job_type_id === (int) $job->job_type_id;
                if ($pivot === null && ! $legacyMatch) {
                    continue;
                }

                $collateral->checklists()->firstOrCreate([
                    'document_checklist_id' => $checklist->id,
                    'order_collateral_job_id' => $job->id,
                ], ['order_id' => $order->id, 'is_required' => true]);
            }
        }
    }

    private function syncCollateralJobs(OrderCollateral $collateral, array $jobs, int $branchId, ?string $startDate): void
    {
        $jobTypeIds = collect($jobs)->pluck('job_type_id')->map(fn ($id) => (int) $id)->values();
        $collateral->checklists()->whereHas('documentChecklist', fn ($query) => $query->whereNotNull('job_type_id')->whereNotIn('job_type_id', $jobTypeIds))->delete();
        $collateral->jobs()->whereNotIn('job_type_id', $jobTypeIds)->delete();

        foreach ($jobs as $jobData) {
            $collateral->jobs()->updateOrCreate(
                ['job_type_id' => (int) $jobData['job_type_id']],
                [...$this->resolveSla($jobData, $branchId, $startDate), 'deskripsi_pekerjaan' => $jobData['deskripsi_pekerjaan'] ?? null, 'status' => TrackBDocStatus::MenungguVerifikasi],
            );
        }
    }

    private function canEditDraft(Order $order): bool
    {
        return in_array($order->status, [TrackAStatus::Draft, TrackAStatus::Diajukan, TrackAStatus::PerluPerbaikanOrder], true)
            && $order->sent_to_notary_at === null;
    }

    private function documentMastersForOrder(Order $order)
    {
        return DocumentChecklist::with('jobTypes:id,name')
            ->where('is_active', true)
            ->orderBy('name')
            ->get(['id', 'name', 'job_type_id', 'is_required', 'is_active'])
            ->map(function (DocumentChecklist $document): array {
                return [
                    ...$document->only(['id', 'name', 'job_type_id', 'is_required', 'is_active']),
                    'job_type_ids' => $document->jobTypes->pluck('id')->push($document->job_type_id)->filter()->unique()->values()->all(),
                    'required_job_type_ids' => $document->jobTypes->pluck('id')->values()->all(),
                    'job_type_names' => $document->jobTypes->pluck('name')->values()->all(),
                ];
            })->values()->all();
    }

    private function requiredDocumentIdsForOrder(Order $order): array
    {
        if (is_array($order->required_document_snapshot) && array_key_exists('documents', $order->required_document_snapshot)) {
            return collect($order->required_document_snapshot['documents'])->pluck('id')->map(fn ($id) => (int) $id)->values()->all();
        }

        $jobTypeIds = $order->collaterals->flatMap(fn ($collateral) => $collateral->jobs->pluck('job_type_id'))->filter()->map(fn ($id) => (int) $id)->unique()->values();
        if ($jobTypeIds->isEmpty()) {
            return [];
        }

        return DocumentChecklist::query()
            ->where('is_active', true)
            ->where(function ($query) use ($jobTypeIds): void {
                $query->whereHas('jobTypes', fn ($jobQuery) => $jobQuery
                    ->whereIn('job_types.id', $jobTypeIds))
                    ->orWhereIn('job_type_id', $jobTypeIds);
            })
            ->pluck('id')->map(fn ($id) => (int) $id)->values()->all();
    }

    private function requiredDocumentSnapshot(Order $order): array
    {
        $ids = $this->requiredDocumentIdsForOrder($order);

        return [
            'created_at' => now()->toIso8601String(),
            'documents' => DocumentChecklist::whereIn('id', $ids)->orderBy('name')->get(['id', 'name'])->map(fn ($document) => $document->only(['id', 'name']))->values()->all(),
        ];
    }

    private function authorizeVisibleOrder(Request $request, Order $order): void
    {
        abort_unless($order->isVisibleTo($request->user()), 404);
    }

    private function authorizeBranchAssignment(Request $request, int $branchId): void
    {
        $scopedBranchId = $this->userBranchScope($request);

        abort_unless($scopedBranchId === null || $scopedBranchId === $branchId, 403);
    }

    private function userBranchScope(Request $request): ?int
    {
        return $request->user()?->branchScopeId();
    }

    private function paymentBlockers(Order $order): array
    {
        $blockers = [];

        if ($order->collaterals->contains(fn ($collateral) => $collateral->doc_status !== TrackBDocStatus::FinalDivalidasi)) {
            $blockers[] = 'Seluruh dokumen final harus tervalidasi.';
        }

        if ($order->collaterals->contains(fn ($collateral) => $collateral->covernote_status === TrackCCovernoteStatus::Kedaluwarsa)) {
            $blockers[] = 'Covernote kedaluwarsa harus diperpanjang.';
        }

        if ($order->risk_flag) {
            $blockers[] = 'Order masih ditandai risiko tinggi.';
        }

        return $blockers;
    }

    private function makeOrderNo(): string
    {
        return 'ORD-'.now()->format('Ymd').'-'.str_pad((string) (Order::whereDate('created_at', today())->count() + 1), 4, '0', STR_PAD_LEFT);
    }

    private function slaPolicies(?int $branchId = null): array
    {
        return SlaPolicy::query()
            ->where('is_active', true)
            ->when($branchId, fn ($query) => $query->where(fn ($query) => $query->where('branch_id', $branchId)->orWhereNull('branch_id')))
            ->get()
            ->groupBy('job_type_id')
            ->map(fn ($policies) => $policies->sortBy(fn ($item) => $item->branch_id === $branchId ? 0 : 1)->first())
            ->mapWithKeys(fn ($item) => [$item->job_type_id => ['days' => $item->days, 'source' => $item->branch_id ? 'cabang' : 'global']])
            ->all();
    }

    private function collateralTypeOptions(): array
    {
        return CollateralType::query()->orderBy('name')->pluck('name')->all();
    }

    private function rememberCollateralType(?string $name): void
    {
        $name = trim((string) $name);

        if ($name !== '') {
            CollateralType::query()->firstOrCreate(['name' => $name]);
        }
    }

    private function paymentSchemeOptions(): array
    {
        return self::PAYMENT_SCHEMES;
    }

    private function resolveSla(array $collateralData, int $branchId, ?string $startDate): array
    {
        $jobTypeId = (int) ($collateralData['job_type_id'] ?? 0);
        $standard = SlaPolicy::query()
            ->where('job_type_id', $jobTypeId)
            ->where('is_active', true)
            ->where(fn ($query) => $query->where('branch_id', $branchId)->orWhereNull('branch_id'))
            ->orderByRaw('branch_id is null')
            ->first();
        $standardDays = $standard?->days;
        $requestedDays = filled($collateralData['sla_days'] ?? null) ? (int) $collateralData['sla_days'] : $standardDays;
        $isOverride = $requestedDays !== null && $requestedDays !== $standardDays;

        return [
            'sla_days' => $requestedDays,
            'sla_source' => $isOverride ? 'override' : 'standard',
            'sla_override_reason' => $isOverride ? ($collateralData['sla_override_reason'] ?? null) : null,
            'sla_due_at' => $startDate && $requestedDays ? Carbon::parse($startDate)->addDays($requestedDays) : null,
        ];
    }
}
