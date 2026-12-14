<?php

namespace App\Http\Controllers\Simontok;

use App\Enums\OrderDocumentType;
use App\Enums\TrackAStatus;
use App\Enums\TrackBDocStatus;
use App\Enums\TrackCCovernoteStatus;
use App\Http\Controllers\Controller;
use App\Models\DocumentArchive;
use App\Models\Notary;
use App\Models\Order;
use App\Models\OrderCollateral;
use App\Models\OrderProgress;
use App\Models\OrderStepFee;
use App\Services\CovernotePdfService;
use App\Support\Audit;
use App\Support\DocumentArchiveService;
use App\Support\InAppNotification;
use App\Support\OrderFinalDocumentState;
use App\Support\OrderRisk;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class NotaryPortalController extends Controller
{
    public function __construct(private readonly OrderFinalDocumentState $finalDocuments) {}

    public function index(Request $request): Response
    {
        $notaryId = $request->user()?->notary_id;
        $isMonitor = in_array($request->user()?->roleCode(), ['it_admin', 'admin_legal_pusat'], true);
        abort_unless($notaryId || $isMonitor, 403);
        $filters = $request->validate([
            'search' => ['nullable', 'string', 'max:100'],
            'status' => ['nullable', 'string', 'max:50'],
            'summary' => ['nullable', 'in:total,normal,risk,completed,cancelled'],
        ]);
        $status = TrackAStatus::tryFrom($filters['status'] ?? '');
        $visibleSentOrders = Order::query()
            ->when(! $isMonitor, fn ($query) => $query->where('notary_id', $notaryId))
            ->whereNotNull('sent_to_notary_at');
        OrderRisk::refreshMatching(clone $visibleSentOrders);
        $statusCounts = (clone $visibleSentOrders)
            ->selectRaw('status, COUNT(*) as total')
            ->groupBy('status')
            ->pluck('total', 'status')
            ->map(fn ($total) => (int) $total);
        $countStatuses = fn (array $statuses): int => collect($statuses)->sum(fn (TrackAStatus $status) => $statusCounts->get($status->value, 0));
        $closedStatuses = [TrackAStatus::Selesai->value, TrackAStatus::Dibatalkan->value, TrackAStatus::DitolakNotaris->value];
        $covernoteAlerts = Order::query()
            ->with(['covernoteExtensions'])
            ->whereNotNull('sent_to_notary_at')
            ->when(! $isMonitor, fn ($query) => $query->where('notary_id', $notaryId))
            ->whereNotIn('status', $closedStatuses)
            ->where(fn ($query) => $query
                ->whereBetween('covernote_end', [today(), today()->addDays(7)])
                ->orWhereHas('collaterals', fn ($query) => $query->whereBetween('covernote_end', [today(), today()->addDays(7)])))
            ->orderBy('covernote_end')
            ->limit(20)
            ->get()
            ->map(function (Order $order): ?array {
                $hasPendingExtension = $order->covernoteExtensions->contains(fn ($extension) => $extension->status === 'menunggu_approval');
                $covernoteEnd = $order->covernote_end ?: $order->collaterals->first(fn ($collateral) => $collateral->covernote_end)?->covernote_end;
                if ($hasPendingExtension || ! $covernoteEnd) {
                    return null;
                }

                return [
                    'id' => $order->id,
                    'order_id' => $order->id,
                    'order_no' => $order->order_no,
                    'nama_agunan' => $order->collaterals->first()?->nama_agunan,
                    'covernote_end' => $covernoteEnd->format('d M Y'),
                    'days_left' => today()->diffInDays($covernoteEnd),
                ];
            })
            ->filter()
            ->values()
            ->all();

        return Inertia::render('simontok/notary/index', [
            'orders' => Order::query()
                ->with(['branch:id,code,name', 'collaterals.jobs.progress', 'stepFees'])
                ->when(! $isMonitor, fn ($query) => $query->where('notary_id', $notaryId))
                ->whereNotNull('sent_to_notary_at')
                ->when($filters['search'] ?? null, fn ($query, string $search) => $query->where(fn ($query) => $query->where('order_no', 'like', "%{$search}%")->orWhere('customer_name', 'like', "%{$search}%")->orWhere('no_rekening', 'like', "%{$search}%")))
                ->when($status, fn ($query) => $query->where('status', $status->value))
                ->when(($filters['summary'] ?? null) === 'risk', fn ($query) => $query->where('risk_flag', true))
                ->when(($filters['summary'] ?? null) === 'normal', fn ($query) => $query->whereNotIn('status', [TrackAStatus::Selesai->value, TrackAStatus::Dibatalkan->value, TrackAStatus::DitolakNotaris->value, TrackAStatus::PerluPengalihanNotaris->value])->where('risk_flag', false))
                ->when(($filters['summary'] ?? null) === 'completed', fn ($query) => $query->where('status', TrackAStatus::Selesai->value))
                ->when(($filters['summary'] ?? null) === 'cancelled', fn ($query) => $query->where('status', TrackAStatus::Dibatalkan->value))
                ->latest('sent_to_notary_at')
                ->paginate(15)
                ->through(fn (Order $order) => [
                    'id' => $order->id,
                    'order_no' => $order->order_no,
                    'customer_name' => $order->customer_name,
                    'no_rekening' => $order->no_rekening,
                    'status' => $order->status->label(),
                    'branch' => $order->branch?->name,
                    'sent_to_notary_at' => $order->sent_to_notary_at?->format('d M Y H:i'),
                    'risk_reasons' => OrderRisk::reasons($order),
                ]),
            'filters' => [
                'search' => $filters['search'] ?? '',
                'status' => $status?->value ?? '',
                'summary' => $filters['summary'] ?? '',
            ],
            'statusSummary' => [
                ['key' => 'total', 'label' => 'Total order', 'value' => $statusCounts->sum()],
                ['key' => 'normal', 'label' => 'Berjalan normal', 'value' => (clone $visibleSentOrders)->whereNotIn('status', [TrackAStatus::Selesai->value, TrackAStatus::Dibatalkan->value, TrackAStatus::DitolakNotaris->value, TrackAStatus::PerluPengalihanNotaris->value])->where('risk_flag', false)->count()],
                ['key' => 'risk', 'label' => 'Berisiko', 'value' => (clone $visibleSentOrders)->where('risk_flag', true)->count()],
                ['key' => 'completed', 'label' => 'Selesai', 'value' => $countStatuses([TrackAStatus::Selesai])],
                ['key' => 'cancelled', 'label' => 'Dibatalkan', 'value' => $countStatuses([TrackAStatus::Dibatalkan])],
            ],
            'covernoteAlerts' => $covernoteAlerts,
            'statusOptions' => array_map(fn (TrackAStatus $status) => ['value' => $status->value, 'label' => $status->label()], TrackAStatus::cases()),
            'isNotaryUser' => (bool) $notaryId,
            'isMonitor' => $isMonitor,
        ]);
    }

    public function show(Request $request, Order $order): Response|RedirectResponse
    {
        $this->authorizeOrder($request, $order);

        if (in_array($order->status, [
            TrackAStatus::PersiapanPekerjaan,
            TrackAStatus::MenungguApprovalCovernote,
            TrackAStatus::PerbaikanCovernote,
        ], true)) {
            return to_route('notary.orders.transition', $order);
        }

        $order->load([
            'branch:id,code,name',
            'notary:id,name,agreement_type,agreement_file_path,agreement_file_name',
            'notaryAgreement:id,original_name,version,file_path,file_size,metadata,created_at',
            'stepFees' => fn ($query) => $query->orderBy('order_collateral_id')->orderBy('sort_order')->orderBy('id'),
            'collaterals.jobType.steps:id,job_type_id,name,sort_order',
            'collaterals.jobs.jobType:id,name,code',
            'collaterals.jobs.jobType.steps:id,job_type_id,name,sort_order',
            'collaterals.checklists.documentChecklist:id,name,is_active,is_required',
            'collaterals.checklists.orderDocument:id,display_name,original_name,file_size,version,order_collateral_id,uploaded_by,created_at,mime_type',
            'collaterals.checklists.orderDocument.uploader:id,name',
            'collaterals.progress.user:id,name',
            'collaterals.jobs.progress.user:id,name',
            'collaterals.documents.uploader:id,name',
            'covernoteExtensions.extender:id,name',
            'covernoteExtensions.approver:id,name',
            'documentRequests.requester:id,name',
            'documentRequests.document:id,original_name,file_size,stored_path',
            'revisions.collateral.jobType:id,name',
            'revisions.requester:id,name',
            'progress.collateral.jobType:id,name',
            'progress.validator:id,name',
            'progress.job.jobType:id,name',
            'progress.user:id,name',
            'documents.uploader:id,name',
            'documents.collateral.jobType:id,name',
            'documents.job.jobType:id,name',
            'paymentRequest.payments.uploader:id,name',
            'statusHistories' => fn ($query) => $query->latest('created_at'),
        ]);

        $paymentBlockers = $this->paymentBlockers($order);
        $canAct = $this->canAct($request);
        $covernoteApprovalPending = $order->hasPendingCovernoteApproval();
        $agreement = $order->notaryAgreement ?: DocumentArchive::query()
            ->where('documentable_type', Notary::class)
            ->where('documentable_id', $order->notary_id)
            ->where('document_type', 'notary_agreement')
            ->where('status', 'active')
            ->latest('version')
            ->first();
        // Dokumen awal dipilih Legal sesuai kebutuhan pengikatan; tidak ada lagi daftar wajib global.
        $initialDocumentsComplete = $order->collaterals->isNotEmpty();
        $covernoteApprovedStage = in_array($order->status, [
            TrackAStatus::CovernoteDisetujui,
            TrackAStatus::DokumenValid,
            TrackAStatus::ProsesAkta,
            TrackAStatus::ProsesBpnSamsat,
            TrackAStatus::DraftDiunggah,
            TrackAStatus::MenungguValidasiBpr,
            TrackAStatus::DokumenFinalDiunggah,
            TrackAStatus::DokumenFisikDiterima,
            TrackAStatus::Selesai,
        ], true);
        $covernoteComplete = $order->covernote_start !== null && $order->covernote_end !== null
            && (filled($order->covernote_file_path) || $covernoteApprovedStage);
        $progressComplete = $this->allProgressComplete($order);
        $canViewDocuments = ! in_array($order->status, [
            TrackAStatus::MenungguVerifikasiNotaris,
            TrackAStatus::PerbaikanDokumen,
            TrackAStatus::PerluPengalihanNotaris,
        ], true);
        $canAddProgress = $canAct && ! $covernoteApprovalPending && $covernoteComplete && in_array($order->status, [
            TrackAStatus::CovernoteDisetujui,
            TrackAStatus::DokumenValid,
            TrackAStatus::ProsesAkta,
            TrackAStatus::ProsesBpnSamsat,
            TrackAStatus::DraftDiunggah,
        ], true);
        $canExtendCovernote = $canAct && ! $covernoteApprovalPending && $order->collaterals->contains(fn ($collateral) => $collateral->covernote_end !== null)
            && ! in_array($order->status, [TrackAStatus::Draft, TrackAStatus::MenungguApproval, TrackAStatus::PerluPerbaikanOrder], true);

        return Inertia::render('simontok/notary/show', [
            'order' => $order,
            'canReview' => $canAct && in_array($order->status, [
                TrackAStatus::MenungguVerifikasiNotaris,
                TrackAStatus::PerbaikanDokumen,
            ], true),
            'initialDocumentsComplete' => $initialDocumentsComplete,
            'canViewDocuments' => $canViewDocuments,
            'canAddProgress' => $canAddProgress,
            'canValidateProgress' => $request->user()->hasPermission('documents.validate') && ! $request->user()->notary_id,
            'canRequestAdditionalDocuments' => $canAct && ! $covernoteApprovalPending && $covernoteApprovedStage,
            'canSubmitFinal' => $canAct && ! $covernoteApprovalPending && $progressComplete && $order->status === TrackAStatus::DraftDiunggah && $order->documents()->where('document_type', 'final')->exists(),
            'canExtendCovernote' => $canExtendCovernote,
            'covernoteApprovalPending' => $covernoteApprovalPending,
            'isMonitor' => in_array($request->user()?->roleCode(), ['it_admin', 'admin_legal_pusat'], true),
            'paymentBlockers' => $paymentBlockers,
            'agreement' => $agreement ? [
                'id' => $agreement->id,
                'version' => $agreement->version,
                'original_name' => $agreement->original_name,
                'file_size' => $agreement->file_size,
                'agreement_type' => data_get($agreement->metadata, 'agreement_type'),
                'pks_no' => data_get($agreement->metadata, 'pks_no'),
                'pks_start' => data_get($agreement->metadata, 'pks_start'),
                'pks_end' => data_get($agreement->metadata, 'pks_end'),
                'acknowledged' => (bool) $order->notary_agreement_acknowledged_at,
                'acknowledged_at' => $order->notary_agreement_acknowledged_at?->format('d M Y H:i'),
            ] : null,
            'stepFees' => $order->stepFees->map(fn (OrderStepFee $fee) => [
                'id' => $fee->id,
                'order_collateral_id' => $fee->order_collateral_id,
                'order_collateral_job_id' => $fee->order_collateral_job_id,
                'job_type_step_id' => $fee->job_type_step_id,
                'step_name' => $fee->step_name,
                'amount' => (float) $fee->amount,
                'sort_order' => $fee->sort_order,
            ])->values()->all(),
        ]);
    }

    public function transition(Request $request, Order $order): Response|RedirectResponse
    {
        $this->authorizeOrder($request, $order);

        if (! in_array($order->status, [
            TrackAStatus::PersiapanPekerjaan,
            TrackAStatus::MenungguApprovalCovernote,
            TrackAStatus::PerbaikanCovernote,
        ], true)) {
            return to_route('notary.orders.show', $order);
        }

        $order->load([
            'branch:id,code,name',
            'notary:id,name,agreement_type,agreement_file_path,agreement_file_name',
            'notaryAgreement:id,original_name,version,file_path,file_size,metadata,created_at',
            'stepFees' => fn ($query) => $query->orderBy('order_collateral_id')->orderBy('sort_order')->orderBy('id'),
            'collaterals.jobType.steps:id,job_type_id,name,sort_order,is_active',
            'collaterals.jobs.jobType:id,name,code',
            'collaterals.jobs.jobType.steps:id,job_type_id,name,sort_order,is_active',
            'statusHistories' => fn ($query) => $query->latest('created_at'),
        ]);

        $agreement = $order->notaryAgreement ?: DocumentArchive::query()
            ->where('documentable_type', Notary::class)
            ->where('documentable_id', $order->notary_id)
            ->where('document_type', 'notary_agreement')
            ->where('status', 'active')
            ->latest('version')
            ->first();
        $stepFees = $order->stepFees;
        $covernoteComplete = $order->covernote_start !== null && $order->covernote_end !== null && filled($order->covernote_file_path);
        $revision = $order->statusHistories->first(fn ($history) => $history->to_status === TrackAStatus::PerbaikanCovernote->value);

        return Inertia::render('simontok/notary/transition', [
            'order' => $order,
            'agreement' => $agreement ? [
                'id' => $agreement->id,
                'version' => $agreement->version,
                'original_name' => $agreement->original_name,
                'file_size' => $agreement->file_size,
                'agreement_type' => data_get($agreement->metadata, 'agreement_type'),
                'pks_no' => data_get($agreement->metadata, 'pks_no'),
                'pks_start' => data_get($agreement->metadata, 'pks_start'),
                'pks_end' => data_get($agreement->metadata, 'pks_end'),
                'acknowledged' => (bool) $order->notary_agreement_acknowledged_at,
                'acknowledged_at' => $order->notary_agreement_acknowledged_at?->format('d M Y H:i'),
            ] : null,
            'stepFees' => $stepFees->map(fn (OrderStepFee $fee) => [
                'id' => $fee->id,
                'order_collateral_id' => $fee->order_collateral_id,
                'order_collateral_job_id' => $fee->order_collateral_job_id,
                'job_type_step_id' => $fee->job_type_step_id,
                'step_name' => $fee->step_name,
                'amount' => (float) $fee->amount,
                'sort_order' => $fee->sort_order,
            ])->values()->all(),
            'serviceFee' => [
                'main' => (float) ($order->nominal ?? 0),
                'steps' => (float) $order->stepFees->sum('amount'),
                'total' => (float) ($order->nominal ?? 0) + (float) $order->stepFees->sum('amount'),
            ],
            'canEditTransition' => $request->user()?->roleCode() === 'notaris'
                && in_array($order->status, [TrackAStatus::PersiapanPekerjaan, TrackAStatus::PerbaikanCovernote], true),
            'revisionReason' => $revision?->reason,
        ]);
    }

    public function agreementPreview(Request $request, Order $order): BinaryFileResponse
    {
        $this->authorizeOrder($request, $order);
        $agreement = $order->notaryAgreement ?: DocumentArchive::query()
            ->where('documentable_type', Notary::class)
            ->where('documentable_id', $order->notary_id)
            ->where('document_type', 'notary_agreement')
            ->where('status', 'active')
            ->latest('version')
            ->firstOrFail();
        abort_unless(Storage::disk($agreement->storage_disk)->exists($agreement->file_path), 404);

        return response()->file(Storage::disk($agreement->storage_disk)->path($agreement->file_path), [
            'Content-Disposition' => 'inline; filename="'.addslashes($agreement->original_name).'"',
        ]);
    }

    public function acknowledgeAgreement(Request $request, Order $order): RedirectResponse
    {
        $this->authorizeOrder($request, $order);
        abort_unless($request->user()?->roleCode() === 'notaris' && $this->canAct($request), 403);
        $agreement = DocumentArchive::query()
            ->where('documentable_type', Notary::class)
            ->where('documentable_id', $order->notary_id)
            ->where('document_type', 'notary_agreement')
            ->where('status', 'active')
            ->latest('version')
            ->firstOrFail();

        $order->update([
            'notary_agreement_archive_id' => $order->notary_agreement_archive_id ?: $agreement->id,
            'notary_agreement_acknowledged_at' => now(),
            'notary_agreement_acknowledged_by' => $request->user()->id,
        ]);
        Audit::record($request, 'notary_portal', $order, 'acknowledge_agreement', 'Notaris menyetujui PKS yang berlaku sebelum mengisi biaya langkah pekerjaan.', [
            'agreement_archive_id' => $agreement->id,
            'agreement_version' => $agreement->version,
        ]);

        return back()->with('success', 'PKS disetujui. Langkah dan biaya pekerjaan sekarang dapat diisi.');
    }

    public function saveStepFees(Request $request, Order $order): RedirectResponse
    {
        $this->authorizeOrder($request, $order);
        abort_unless($request->user()?->roleCode() === 'notaris' && $this->canAct($request), 403);
        $this->abortIfCovernoteApprovalPending($order);
        abort_unless(in_array($order->status, [TrackAStatus::PersiapanPekerjaan, TrackAStatus::PerbaikanCovernote], true), 422, 'Biaya langkah hanya dapat diubah pada halaman persiapan pekerjaan.');
        abort_unless($order->notary_agreement_acknowledged_at, 422, 'Baca dan setujui PKS terlebih dahulu.');
        $request->merge(['fees' => collect($request->input('fees', []))->map(function ($fee): array {
            $fee = is_array($fee) ? $fee : [];
            if (blank($fee['amount'] ?? null)) {
                $fee['amount'] = 0;
            }

            return $fee;
        })->all()]);
        $data = $request->validate([
            'fees' => ['required', 'array', 'min:1'],
            'fees.*.id' => ['nullable', 'integer'],
            'fees.*.order_collateral_id' => ['required', 'integer'],
            'fees.*.order_collateral_job_id' => ['required', 'integer'],
            'fees.*.job_type_step_id' => ['nullable', 'integer'],
            'fees.*.step_name' => ['required', 'string', 'max:255'],
            'fees.*.amount' => ['required', 'numeric', 'min:0'],
        ]);
        $submittedFees = collect($data['fees']);
        $submittedFinals = $submittedFees->filter(fn (array $fee): bool => strtolower(trim((string) ($fee['step_name'] ?? ''))) === 'selesai');
        $normalizedFees = $submittedFees->reject(fn (array $fee): bool => strtolower(trim((string) ($fee['step_name'] ?? ''))) === 'selesai')->values();
        $jobs = $order->collaterals()->with('jobs')->get()->flatMap->jobs;
        foreach ($jobs as $job) {
            $existingFinal = $submittedFinals->first(fn (array $fee): bool => (int) ($fee['order_collateral_job_id'] ?? 0) === (int) $job->id);
            $normalizedFees->push([
                'id' => $existingFinal['id'] ?? null,
                'order_collateral_id' => $job->order_collateral_id,
                'order_collateral_job_id' => $job->id,
                'job_type_step_id' => null,
                'step_name' => 'Selesai',
                'amount' => 0,
            ]);
        }
        $data['fees'] = $normalizedFees->values()->all();

        DB::transaction(function () use ($request, $order, $data): void {
            $retainedIds = [];
            foreach ($data['fees'] as $index => $fee) {
                $collateral = $order->collaterals()->findOrFail($fee['order_collateral_id']);
                $job = $collateral->jobs()->with('jobType.steps')->findOrFail($fee['order_collateral_job_id']);
                $stepId = $fee['job_type_step_id'] ?? null;
                if ($stepId !== null) {
                    $step = $job->jobType?->steps->firstWhere('id', (int) $stepId);
                    abort_unless($step && $step->is_active, 422, 'Langkah pekerjaan bawaan tidak valid untuk agunan ini.');
                }
                $attributes = [
                    'order_id' => $order->id,
                    'order_collateral_id' => $collateral->id,
                    'order_collateral_job_id' => $job->id,
                    'job_type_step_id' => $stepId,
                    'step_name' => trim($fee['step_name']),
                    'amount' => $fee['amount'],
                    'sort_order' => $index,
                    'entered_by' => $request->user()->id,
                ];
                if (! empty($fee['id'])) {
                    $saved = $order->stepFees()->findOrFail($fee['id']);
                    $saved->update($attributes);
                } else {
                    $saved = $stepId !== null
                        ? $order->stepFees()->where('order_collateral_job_id', $job->id)->where('job_type_step_id', $stepId)->first()
                        : null;
                    if ($saved) {
                        $saved->update($attributes);
                    } else {
                        $saved = $order->stepFees()->create($attributes);
                    }
                }
                $retainedIds[] = $saved->id;
            }
            $order->stepFees()->whereNotIn('id', $retainedIds)->delete();
            Audit::record($request, 'payments', $order, 'update_step_fees', 'Notaris memperbarui biaya tambahan per langkah pekerjaan.', [
                'step_fee_total' => $order->stepFees()->sum('amount'),
                'service_fee_total' => (float) ($order->nominal ?? 0) + (float) $order->stepFees()->sum('amount'),
            ]);
        });

        return back()->with('success', 'Draft biaya langkah pekerjaan disimpan.');
    }

    public function progressEvidence(Request $request, Order $order, OrderProgress $progress): BinaryFileResponse
    {
        $this->authorizeOrder($request, $order);
        abort_unless($progress->order_id === $order->id && filled($progress->evidence_path), 404);

        return response()->file(Storage::disk('local')->path($progress->evidence_path), [
            'Content-Disposition' => 'inline',
        ]);
    }

    public function acceptDocuments(Request $request, Order $order): RedirectResponse
    {
        $this->authorizeOrder($request, $order);
        abort_unless($this->canAct($request) && $order->status === TrackAStatus::MenungguVerifikasiNotaris, 422, 'Order sudah diproses atau belum tersedia untuk diterima.');
        DB::transaction(function () use ($request, $order) {
            $before = $order->status;

            $order->update([
                'status' => TrackAStatus::PersiapanPekerjaan,
            ]);
            $order->collaterals()->update(['doc_status' => TrackBDocStatus::DokumenValid]);

            $this->recordStatus($request, $order, 'A', $before->value, TrackAStatus::PersiapanPekerjaan->value, 'Order diterima notaris; notaris melanjutkan ke persiapan biaya dan covernote.');

            foreach ($order->collaterals as $collateral) {
                $this->recordStatus($request, $order, 'B', TrackBDocStatus::MenungguVerifikasi->value, TrackBDocStatus::DokumenValid->value, 'Dokumen agunan valid.', $collateral);
            }

            Audit::record($request, 'notary_portal', $order, 'accept_documents', 'Notaris menerima dokumen awal.');

            InAppNotification::forOrderMaker(
                $order,
                'Order diterima notaris',
                "Order {$order->order_no} masuk ke persiapan biaya dan covernote.",
            );
        });

        return to_route('notary.orders.transition', $order)->with('success', 'Dokumen awal diterima. Lengkapi biaya langkah dan covernote.');
    }

    public function acceptAndRequestDocuments(Request $request, Order $order): RedirectResponse
    {
        $this->authorizeOrder($request, $order);
        abort_unless($this->canAct($request) && $order->status === TrackAStatus::MenungguVerifikasiNotaris, 422, 'Order sudah diproses atau belum tersedia untuk diterima.');

        $data = $request->validate([
            'requests' => ['required', 'array', 'min:1'],
            'requests.*.order_collateral_id' => ['nullable', 'integer', 'exists:order_collaterals,id'],
            'requests.*.name' => ['required', 'string', 'max:255', 'distinct:ignore_case'],
            'requests.*.reason' => ['nullable', 'string', 'max:2000'],
        ]);

        foreach ($data['requests'] as $documentRequest) {
            if ($documentRequest['order_collateral_id'] ?? null) {
                abort_unless($order->collaterals()->whereKey($documentRequest['order_collateral_id'])->exists(), 403);
            }

            abort_unless(
                ! $order->documentRequests()->where('name', $documentRequest['name'])->whereIn('status', ['diminta', 'diunggah'])->exists(),
                422,
                "Permintaan dokumen {$documentRequest['name']} masih terbuka.",
            );
        }

        DB::transaction(function () use ($request, $order, $data) {
            $before = $order->status;
            $order->update(['status' => TrackAStatus::PersiapanPekerjaan]);
            $order->collaterals()->update(['doc_status' => TrackBDocStatus::DokumenValid]);

            $this->recordStatus($request, $order, 'A', $before->value, TrackAStatus::PersiapanPekerjaan->value, 'Order diterima notaris; dokumen tambahan diminta kepada Admin Legal.');

            foreach ($order->collaterals as $collateral) {
                $this->recordStatus($request, $order, 'B', TrackBDocStatus::MenungguVerifikasi->value, TrackBDocStatus::DokumenValid->value, 'Dokumen agunan diterima untuk diproses.', $collateral);
            }

            $names = [];
            foreach ($data['requests'] as $documentRequest) {
                $order->documentRequests()->create([
                    ...$documentRequest,
                    'requested_by' => $request->user()->id,
                    'status' => 'diminta',
                ]);
                $names[] = $documentRequest['name'];
            }

            Audit::record($request, 'notary_portal', $order, 'accept_and_request_documents', 'Notaris menerima order dan meminta dokumen tambahan.', [
                'requested_documents' => $data['requests'],
            ]);

            InAppNotification::forOrderMaker(
                $order,
                'Order diterima dengan permintaan dokumen',
                "Order {$order->order_no} diterima notaris. Dokumen yang diminta: ".implode(', ', $names).'.',
            );
        });

        return to_route('notary.orders.transition', $order)->with('success', 'Order diterima dan permintaan dokumen tambahan dikirim ke Admin Legal.');
    }

    public function submitCovernote(Request $request, Order $order, CovernotePdfService $pdfService): RedirectResponse
    {
        $this->authorizeOrder($request, $order);
        abort_unless($request->user()?->roleCode() === 'notaris' && $this->canAct($request), 403);
        abort_unless(in_array($order->status, [TrackAStatus::PersiapanPekerjaan, TrackAStatus::PerbaikanCovernote], true), 422, 'Covernote hanya dapat diubah pada halaman persiapan pekerjaan.');

        abort_unless($order->tgl_realisasi !== null, 422, 'Tanggal realisasi dari Nora belum tersedia untuk membuat covernote.');
        $data = $request->validate([
            'covernote_end' => ['required', 'date', 'after_or_equal:'.$order->tgl_realisasi->toDateString()],
        ]);
        $covernoteStart = $order->tgl_realisasi->toDateString();
        $issuedOn = now();
        $pdf = $pdfService->generate($order, $issuedOn, $covernoteStart, $data['covernote_end']);
        $path = "documents/{$order->order_no}/covernote/covernote-".bin2hex(random_bytes(8)).'.pdf';
        Storage::disk('local')->put($path, $pdf);

        DB::transaction(function () use ($request, $order, $data, $covernoteStart, $issuedOn, $path, $pdf) {
            $order->update([
                'covernote_no' => null,
                'covernote_start' => $covernoteStart,
                'covernote_end' => $data['covernote_end'],
                'covernote_file_path' => $path,
            ]);
            DocumentArchiveService::archiveFile($request, Order::class, $order->id, 'covernote', 'covernote', 'covernote', 'Covernote', basename($path), $path, strlen($pdf), [
                'order_id' => $order->id,
                'source' => 'generated',
                'issued_on' => $issuedOn->toDateString(),
                'covernote_start' => $covernoteStart,
                'covernote_end' => $data['covernote_end'],
            ], 'Covernote order dihasilkan oleh sistem.');
            Audit::record($request, 'notary_portal', $order, 'generate_covernote', 'Notaris menghasilkan covernote order dari data sistem.', [
                'issued_on' => $issuedOn->toDateString(),
                'covernote_start' => $covernoteStart,
                'covernote_end' => $data['covernote_end'],
            ]);
        });

        return back()->with('success', 'Draf covernote berhasil dibuat dan disimpan di arsip order.');
    }

    public function submitTransition(Request $request, Order $order): RedirectResponse
    {
        $this->authorizeOrder($request, $order);
        abort_unless($request->user()?->roleCode() === 'notaris' && $this->canAct($request), 403);
        $this->abortIfCovernoteApprovalPending($order);
        abort_unless(in_array($order->status, [TrackAStatus::PersiapanPekerjaan, TrackAStatus::PerbaikanCovernote], true), 422, 'Pengajuan biaya dan covernote belum tersedia pada tahap ini.');
        abort_unless($order->notary_agreement_acknowledged_at, 422, 'Baca dan setujui PKS terlebih dahulu.');

        $order->load(['collaterals.jobs', 'collaterals.jobType.steps', 'stepFees']);
        abort_unless($order->collaterals->flatMap->jobs->every(fn ($job) => $order->stepFees->contains(fn (OrderStepFee $fee) => $fee->order_collateral_job_id === $job->id)), 422, 'Tambahkan minimal satu langkah untuk setiap pekerjaan.');
        abort_unless($order->stepFees->every(fn (OrderStepFee $fee) => filled($fee->step_name)), 422, 'Nama langkah pekerjaan belum lengkap.');
        abort_unless($order->covernote_start !== null && $order->covernote_end !== null && filled($order->covernote_file_path), 422, 'Buat covernote order terlebih dahulu.');

        DB::transaction(function () use ($request, $order): void {
            $before = $order->status;
            $order->update([
                'status' => TrackAStatus::MenungguApprovalCovernote,
                'covernote_submitted_at' => now(),
            ]);
            $this->recordStatus($request, $order, 'A', $before->value, TrackAStatus::MenungguApprovalCovernote->value, 'Notaris mengajukan biaya per langkah dan covernote untuk approval Admin Legal.');
            Audit::record($request, 'notary_portal', $order, 'submit_transition', 'Notaris mengajukan biaya per langkah dan covernote secara bersamaan.', [
                'step_fee_total' => $order->stepFees()->sum('amount'),
                'service_fee_total' => (float) ($order->nominal ?? 0) + (float) $order->stepFees()->sum('amount'),
            ]);
            InAppNotification::forOrderMaker($order, 'Biaya & covernote menunggu approval', "Biaya dan covernote order {$order->order_no} menunggu approval Admin Legal.");
        });

        return to_route('notary.orders.transition', $order)->with('success', 'Biaya dan covernote diajukan untuk approval Admin Legal.');
    }

    public function approveCovernote(Request $request, Order $order): RedirectResponse
    {
        $this->authorizeOrder($request, $order);
        abort_unless($request->user()->hasPermission('covernotes.approve'), 403);
        abort_unless(in_array($order->status, [TrackAStatus::MenungguApprovalCovernote, TrackAStatus::MenungguApprovalCovernoteKepalaCabang], true), 422);
        if ($order->status === TrackAStatus::MenungguApprovalCovernoteKepalaCabang) {
            abort_unless(in_array($request->user()->roleCode(), ['kabid_ops_cabang', 'kadiv_ops_pusat'], true), 403);
        }
        $order->load(['collaterals.jobs.jobType.steps', 'collaterals.jobType.steps', 'stepFees']);
        abort_unless($order->collaterals->flatMap->jobs->every(fn ($job) => $order->stepFees->contains(fn (OrderStepFee $fee) => $fee->order_collateral_job_id === $job->id)), 422, 'Biaya belum lengkap untuk setiap pekerjaan.');
        abort_unless($order->stepFees->every(fn (OrderStepFee $fee) => filled($fee->step_name)), 422, 'Nama langkah pekerjaan belum lengkap.');
        $jobs = $order->collaterals->flatMap->jobs;
        abort_unless($jobs->isNotEmpty() && $jobs->every(fn ($job) => $job->sla_days !== null), 422, 'SLA belum tersedia untuk seluruh pekerjaan.');
        abort_unless($order->covernote_start !== null && $order->covernote_end !== null && filled($order->covernote_file_path), 422, 'Covernote order belum lengkap.');
        $before = $order->status;
        $approvedAt = now();
        $commitmentDate = $approvedAt->copy()->addDays((int) $jobs->sum('sla_days'))->toDateString();
        $order->update([
            'status' => TrackAStatus::CovernoteDisetujui,
            'covernote_approved_at' => $approvedAt,
            'covernote_approved_by' => $request->user()->id,
            'tgl_masuk_notaris' => $approvedAt->toDateString(),
            'komitmen_penyelesaian' => $commitmentDate,
            'sla_due_at' => $approvedAt->copy()->addDays((int) $jobs->sum('sla_days')),
        ]);
        foreach ($order->collaterals as $collateral) {
            $jobDueDates = $collateral->jobs->map(function ($job) use ($approvedAt) {
                $dueAt = $job->sla_days === null
                    ? null
                    : $approvedAt->copy()->addDays((int) $job->sla_days);
                $job->update(['sla_due_at' => $dueAt]);

                return $dueAt;
            })->filter();
            $collateral->update(['sla_due_at' => $jobDueDates->max()]);
        }
        $order->collaterals()->update([
            'covernote_no' => $order->covernote_no,
            'covernote_start' => $order->covernote_start,
            'covernote_end' => $order->covernote_end,
            'covernote_file_path' => $order->covernote_file_path,
            'covernote_status' => TrackCCovernoteStatus::Aktif,
        ]);
        $this->recordStatus($request, $order, 'A', $before->value, TrackAStatus::CovernoteDisetujui->value, 'Biaya per langkah dan covernote disetujui Admin Legal.');
        Audit::record($request, 'covernotes', $order, 'approve', 'Biaya per langkah dan covernote disetujui dalam satu approval.', [
            'step_fee_total' => $order->stepFees()->sum('amount'),
            'service_fee_total' => (float) ($order->nominal ?? 0) + (float) $order->stepFees()->sum('amount'),
        ]);
        InAppNotification::forNotary($order, 'Biaya & covernote disetujui', "Biaya dan covernote order {$order->order_no} disetujui. Detail order dapat dilanjutkan.");

        return back()->with('success', 'Biaya dan covernote disetujui.');
    }

    public function escalateCovernote(Request $request, Order $order): RedirectResponse
    {
        $this->authorizeOrder($request, $order);
        abort_unless(in_array($request->user()->roleCode(), ['admin_legal_pusat', 'admin_legal_cabang'], true), 403);
        abort_unless($order->status === TrackAStatus::MenungguApprovalCovernote, 422);
        $order->update(['status' => TrackAStatus::MenungguApprovalCovernoteKepalaCabang]);
        $this->recordStatus($request, $order, 'A', TrackAStatus::MenungguApprovalCovernote->value, TrackAStatus::MenungguApprovalCovernoteKepalaCabang->value, 'Admin Legal meminta approval Kepala Cabang.');
        Audit::record($request, 'covernotes', $order, 'escalate', 'Approval covernote dieskalasikan ke Kepala Cabang.');
        InAppNotification::forBranchApprovers($order, 'Covernote perlu approval Kepala Cabang', "Covernote order {$order->order_no} menunggu approval Kepala Cabang.");

        return back()->with('success', 'Covernote dikirim ke Kepala Cabang untuk approval.');
    }

    public function requestCovernoteRevision(Request $request, Order $order): RedirectResponse
    {
        $this->authorizeOrder($request, $order);
        abort_unless($request->user()->hasPermission('covernotes.approve'), 403);
        abort_unless(in_array($order->status, [TrackAStatus::MenungguApprovalCovernote, TrackAStatus::MenungguApprovalCovernoteKepalaCabang], true), 422);
        $data = $request->validate(['reason' => ['required', 'string', 'max:2000']]);
        $before = $order->status;
        $order->update(['status' => TrackAStatus::PerbaikanCovernote]);
        $this->recordStatus($request, $order, 'A', $before->value, TrackAStatus::PerbaikanCovernote->value, $data['reason']);
        Audit::record($request, 'covernotes', $order, 'return_revision', 'Biaya per langkah dan covernote dikembalikan untuk perbaikan.', ['reason' => $data['reason']]);
        InAppNotification::forNotary($order, 'Biaya & covernote perlu diperbaiki', "Biaya dan covernote order {$order->order_no} perlu diperbaiki.");

        return back()->with('success', 'Biaya dan covernote dikembalikan untuk perbaikan.');
    }

    public function requestRevision(Request $request, Order $order): RedirectResponse
    {
        $this->authorizeOrder($request, $order);
        abort(422, 'Notaris tidak perlu mengajukan revisi pada tahap penerimaan dokumen.');
        abort_unless($this->canAct($request) && $order->status === TrackAStatus::MenungguVerifikasiNotaris, 422, 'Permintaan perbaikan hanya tersedia untuk order baru.');

        $data = $request->validate([
            'order_collateral_id' => ['nullable', 'integer', 'exists:order_collaterals,id'],
            'alasan' => ['required', 'string', 'max:2000'],
        ]);

        if ($data['order_collateral_id'] ?? null) {
            abort_unless($order->collaterals()->whereKey($data['order_collateral_id'])->exists(), 403);
        }

        DB::transaction(function () use ($request, $order, $data) {
            $before = $order->status;
            $revisionNo = ((int) $order->revisions()->max('revision_no')) + 1;

            $order->revisions()->create([
                'order_collateral_id' => $data['order_collateral_id'] ?? null,
                'revision_no' => $revisionNo,
                'requested_by' => $request->user()->id,
                'alasan' => $data['alasan'],
                'status' => 'diajukan',
            ]);

            $order->update(['status' => TrackAStatus::PerbaikanDokumen]);

            if ($data['order_collateral_id'] ?? null) {
                OrderCollateral::whereKey($data['order_collateral_id'])->update(['doc_status' => TrackBDocStatus::PerluPerbaikan]);
            } else {
                $order->collaterals()->update(['doc_status' => TrackBDocStatus::PerluPerbaikan]);
            }

            $this->recordStatus($request, $order, 'A', $before->value, TrackAStatus::PerbaikanDokumen->value, 'Notaris meminta perbaikan dokumen.');

            Audit::record($request, 'notary_portal', $order, 'request_revision', 'Notaris meminta perbaikan dokumen.', [
                'revision_no' => $revisionNo,
                'reason' => $data['alasan'],
            ]);

            InAppNotification::forOrderMaker(
                $order,
                'Perbaikan dokumen diminta',
                "Notaris meminta perbaikan dokumen order {$order->order_no}.",
            );
        });

        return back()->with('success', 'Permintaan perbaikan dikirim.');
    }

    public function reject(Request $request, Order $order): RedirectResponse
    {
        $this->authorizeOrder($request, $order);
        abort_unless($this->canAct($request) && $order->status === TrackAStatus::MenungguVerifikasiNotaris, 422, 'Penolakan hanya tersedia untuk order baru.');

        $data = $request->validate([
            'reason' => ['required', 'string', 'max:2000'],
        ]);

        DB::transaction(function () use ($request, $order, $data) {
            $before = $order->status;

            $order->update(['status' => TrackAStatus::PerluPengalihanNotaris]);
            $this->recordStatus($request, $order, 'A', $before->value, TrackAStatus::PerluPengalihanNotaris->value, $data['reason']);

            Audit::record($request, 'notary_portal', $order, 'reject_order', 'Notaris menolak order.', [
                'reason' => $data['reason'],
            ]);

            InAppNotification::forOrderMaker(
                $order,
                'Order ditolak notaris',
                "Order {$order->order_no} ditolak notaris.",
            );
        });

        return back()->with('success', 'Order ditolak.');
    }

    public function validateProgress(Request $request, Order $order, OrderProgress $progress): RedirectResponse
    {
        $user = $request->user();
        abort_unless($user?->hasPermission('documents.validate') && ! $user->notary_id, 403);
        abort_unless($order->isVisibleTo($user), 404);
        abort_unless((int) $progress->order_id === (int) $order->id && $progress->completed_at !== null, 404);
        abort_unless($progress->validated_at === null, 422, 'Catatan progres ini sudah divalidasi.');

        DB::transaction(function () use ($request, $order, $progress) {
            $progress->update([
                'validated_at' => now(),
                'validated_by' => $request->user()->id,
            ]);

            Audit::record($request, 'notary_portal', $order, 'validate_progress', 'Admin Legal memvalidasi catatan progres notaris.', [
                'progress_id' => $progress->id,
                'progress_status' => $progress->status,
            ]);
        });

        return back()->with('success', 'Catatan progres berhasil divalidasi.');
    }

    public function storeProgress(Request $request, Order $order): RedirectResponse
    {
        $this->authorizeOrder($request, $order);
        $this->abortIfCovernoteApprovalPending($order);
        $covernoteApprovedStage = in_array($order->status, [
            TrackAStatus::CovernoteDisetujui,
            TrackAStatus::DokumenValid,
            TrackAStatus::ProsesAkta,
            TrackAStatus::ProsesBpnSamsat,
            TrackAStatus::DraftDiunggah,
        ], true);
        abort_unless($covernoteApprovedStage && $order->collaterals()->where(fn ($query) => $query
            ->whereNull('covernote_end')
            ->orWhereNull('covernote_end'))
            ->doesntExist(), 422, 'Progres pekerjaan belum tersedia sebelum covernote disetujui.');

        $data = $request->validate([
            'order_collateral_id' => ['required', 'integer', 'exists:order_collaterals,id'],
            'order_collateral_job_id' => ['required', 'integer', 'exists:order_collateral_jobs,id'],
            'status' => ['required', 'string', 'max:120'],
            'catatan' => ['nullable', 'string', 'max:2000'],
            'kendala' => ['nullable', 'string', 'max:2000'],
            'evidence' => ['nullable', 'file', 'mimes:pdf,jpg,jpeg,png', 'max:10240'],
            'final_documents' => ['nullable', 'array'],
            'final_documents.*' => ['file', 'mimes:pdf', 'max:10240'],
        ]);

        $collateral = $order->collaterals()->findOrFail($data['order_collateral_id']);
        $job = $collateral->jobs()->findOrFail($data['order_collateral_job_id']);
        $stepNames = $order->stepFees()
            ->where('order_collateral_job_id', $job->id)
            ->orderBy('sort_order')
            ->orderBy('id')
            ->pluck('step_name')
            ->filter()
            ->values()
            ->all();
        abort_unless($stepNames !== [], 422, 'Langkah pekerjaan belum diisi oleh notaris.');
        abort_unless(in_array($data['status'], $stepNames, true), 422, 'Langkah progres tidak tersedia untuk order ini.');
        $completedNames = $job->progress()
            ->whereNotNull('completed_at')
            ->pluck('status')
            ->filter(fn (string $status): bool => in_array($status, $stepNames, true))
            ->unique()
            ->values()
            ->all();
        $selectedIndex = array_search($data['status'], $stepNames, true);
        abort_unless($selectedIndex !== false, 422, 'Langkah progres tidak tersedia untuk order ini.');
        $isFinalStep = $selectedIndex === count($stepNames) - 1;
        $completedCount = count($completedNames);
        $isNextStep = $selectedIndex === $completedCount;
        $isExistingStep = in_array($data['status'], $completedNames, true);
        $isFinalReupload = $isFinalStep && $completedCount >= count($stepNames) - 1;
        abort_unless($isNextStep || $isExistingStep || $isFinalReupload, 422, 'Selesaikan langkah sebelumnya terlebih dahulu.');
        $finalDocuments = $request->file('final_documents', []);
        if ($isFinalStep) {
            validator(
                ['final_documents' => $finalDocuments],
                ['final_documents' => ['required', 'array', 'min:1'], 'final_documents.*' => ['file', 'mimes:pdf', 'max:10240']],
                [
                    'final_documents.required' => 'Minimal satu dokumen final wajib diunggah pada langkah terakhir.',
                    'final_documents.min' => 'Minimal satu dokumen final wajib diunggah pada langkah terakhir.',
                ],
            )->validate();
        }
        $evidencePath = $request->file('evidence')?->store("documents/{$order->order_no}/progress", 'local');

        DB::transaction(function () use ($request, $order, $data, $evidencePath, $collateral, $job, $finalDocuments, $isFinalStep) {
            $existingFinalProgress = $job->progress()->where('status', $data['status'])->latest('id')->first();
            $newKendala = trim((string) ($data['kendala'] ?? ''));
            $kendalaHistory = trim((string) ($existingFinalProgress?->kendala ?? ''));
            if ($newKendala !== '') {
                $kendalaEntry = now()->format('d/m/Y H:i').' — '.$newKendala;
                $kendalaHistory = $kendalaHistory !== ''
                    ? $kendalaHistory."\n".$kendalaEntry
                    : $kendalaEntry;
            }
            $progressData = [
                ...collect($data)->except(['evidence', 'final_documents'])->all(),
                'catatan' => $data['catatan'] ?? '',
                'kendala' => $kendalaHistory !== '' ? $kendalaHistory : null,
                'order_collateral_id' => $collateral->id,
                'order_collateral_job_id' => $job->id,
                'completed_at' => now(),
                'evidence_path' => $evidencePath,
                'created_by' => $request->user()->id,
            ];
            if ($existingFinalProgress) {
                $existingFinalProgress->update($progressData);
            } else {
                $order->progress()->create($progressData);
            }

            if ($isFinalStep && $finalDocuments !== []) {
                $documentIds = [];
                foreach ($finalDocuments as $finalDocument) {
                    $path = $finalDocument->store("documents/{$order->order_no}/final", 'local');
                    $document = $order->documents()->create([
                        'order_collateral_id' => $collateral->id,
                        'order_collateral_job_id' => $job->id,
                        'document_type' => OrderDocumentType::Final,
                        'display_name' => null,
                        'version' => ((int) $order->documents()->where('order_collateral_id', $collateral->id)->where('document_type', OrderDocumentType::Final)->max('version')) + 1,
                        'original_name' => $finalDocument->getClientOriginalName(),
                        'stored_name' => basename($path),
                        'stored_path' => $path,
                        'mime_type' => $finalDocument->getMimeType(),
                        'file_size' => $finalDocument->getSize(),
                        'uploaded_by' => $request->user()->id,
                    ]);
                    $documentIds[] = $document->id;
                    DocumentArchiveService::archiveOrderDocument($request, $document);
                }
                $this->finalDocuments->sync($order->fresh());
                $allFinalDocumentsUploaded = $this->finalDocuments->allUploaded($order->fresh());
                $before = $order->status;
                if ($allFinalDocumentsUploaded) {
                    $order->update([
                        'status' => TrackAStatus::MenungguValidasiBpr,
                        'final_submitted_at' => now(),
                    ]);
                    $order->statusHistories()->create([
                        'track' => 'B',
                        'from_status' => $before->value,
                        'to_status' => TrackAStatus::MenungguValidasiBpr->value,
                        'actor_type' => 'notary',
                        'actor_id' => $request->user()->id,
                        'reason' => 'Seluruh dokumen final otomatis diajukan untuk approval Admin Legal.',
                    ]);
                    InAppNotification::forInternalOrder(
                        $order,
                        'Dokumen final menunggu approval',
                        "Dokumen final order {$order->order_no} menunggu approval Admin Legal.",
                        "/orders/{$order->id}",
                    );
                } else {
                    $order->update(['status' => TrackAStatus::DraftDiunggah]);
                }
                Audit::record($request, 'documents', $order, 'upload_final', 'Dokumen final diunggah pada langkah progres terakhir.', ['document_ids' => $documentIds]);
            }

            $before = $order->status;
            if (in_array($order->status, [TrackAStatus::CovernoteDisetujui, TrackAStatus::DokumenValid], true)) {
                $order->update(['status' => TrackAStatus::ProsesAkta]);
                $this->recordStatus($request, $order, 'A', $before->value, TrackAStatus::ProsesAkta->value, 'Notaris mulai mencatat progres pekerjaan.');
            }

            Audit::record($request, 'notary_portal', $order, 'store_progress', 'Notaris menambahkan progres pekerjaan.', [
                'progress' => $data,
            ]);
        });

        OrderRisk::refresh($order->fresh());

        return back()->with('success', 'Progres ditambahkan.');
    }

    private function notaryId(Request $request): int
    {
        abort_unless($request->user()?->notary_id, 403);

        return (int) $request->user()->notary_id;
    }

    private function authorizeOrder(Request $request, Order $order): void
    {
        $user = $request->user();

        if ($user?->roleCode() === 'notaris') {
            abort_unless($order->notary_id === $this->notaryId($request), 403);
        } elseif ($user?->roleCode() !== 'it_admin') {
            abort_unless($order->isVisibleTo($user), 403);
        }

        abort_unless($order->sent_to_notary_at !== null, 404);
    }

    private function canAct(Request $request): bool
    {
        return in_array($request->user()?->roleCode(), ['notaris', 'it_admin'], true);
    }

    private function abortIfCovernoteApprovalPending(Order $order): void
    {
        abort_unless(! $order->hasPendingCovernoteApproval(), 422, 'Aktivitas notaris dikunci sampai covernote baru disetujui Admin Legal.');
    }

    private function isRequiredInitialChecklist(Order $order, $checklist): bool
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
            && ($documentChecklist?->is_required !== false || $spouseRequired);
    }

    private function recordStatus(Request $request, Order $order, string $track, ?string $from, string $to, string $reason, ?OrderCollateral $collateral = null): void
    {
        $order->statusHistories()->create([
            'order_collateral_id' => $collateral?->id,
            'track' => $track,
            'from_status' => $from,
            'to_status' => $to,
            'actor_type' => 'notary',
            'actor_id' => $request->user()->id,
            'reason' => $reason,
        ]);
    }

    private function paymentBlockers(Order $order): array
    {
        $blockers = [];
        OrderRisk::refresh($order);

        if ($order->collaterals->contains(fn ($collateral) => $collateral->doc_status !== TrackBDocStatus::FinalDivalidasi)) {
            $blockers[] = 'Seluruh dokumen final harus tervalidasi oleh BPR.';
        }

        if ($order->collaterals->contains(fn ($collateral) => $collateral->covernote_status === TrackCCovernoteStatus::Kedaluwarsa)) {
            $blockers[] = 'Covernote kedaluwarsa harus diperpanjang.';
        }

        if ($order->risk_flag) {
            $blockers[] = 'Order masih ditandai risiko tinggi.';
        }

        return $blockers;
    }

    private function allProgressComplete(Order $order): bool
    {
        $order->loadMissing('stepFees');

        return $order->collaterals->every(function ($collateral) use ($order) {
            if ($collateral->jobs->isEmpty()) {
                return false;
            }

            return $collateral->jobs->every(function ($job) use ($order) {
                $stepNames = $order->stepFees->where('order_collateral_job_id', $job->id)
                    ->sortBy(fn (OrderStepFee $fee) => [$fee->sort_order, $fee->id])->pluck('step_name')->filter()->values();
                if ($stepNames->isEmpty()) {
                    return false;
                }
                $completed = $job->progress
                    ->whereNotNull('completed_at')
                    ->pluck('status')
                    ->filter(fn (string $status): bool => $stepNames->contains($status))
                    ->unique()
                    ->count();

                return $completed >= $stepNames->count();
            });
        });
    }
}
