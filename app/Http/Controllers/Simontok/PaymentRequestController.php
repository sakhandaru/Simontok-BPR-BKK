<?php

namespace App\Http\Controllers\Simontok;

use App\Enums\TrackAStatus;
use App\Enums\TrackBDocStatus;
use App\Enums\TrackCCovernoteStatus;
use App\Enums\TrackDPaymentStatus;
use App\Http\Controllers\Controller;
use App\Models\Order;
use App\Models\PaymentRequest;
use App\Support\Audit;
use App\Support\DocumentArchiveService;
use App\Support\InAppNotification;
use App\Support\OrderRisk;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class PaymentRequestController extends Controller
{
    public function store(Request $request, Order $order): RedirectResponse
    {
        $this->authorizeNotary($request, $order);
        abort_unless(! $order->hasPendingCovernoteApproval(), 422, 'Aktivitas notaris dikunci sampai covernote baru disetujui Admin Legal.');
        $this->ensurePaymentPrerequisites($order);
        abort_unless($order->notary_agreement_acknowledged_at, 422, 'PKS wajib dibaca dan disetujui sebelum invoice diajukan.');

        $existingPaymentRequest = $order->paymentRequest;
        if ($existingPaymentRequest && $existingPaymentRequest->status !== TrackDPaymentStatus::DitolakAdmin) {
            throw ValidationException::withMessages([
                'invoice' => 'Invoice untuk order ini sudah pernah diajukan.',
            ]);
        }

        $data = $request->validate([
            'invoice_no' => ['required', 'string', 'max:50'],
            'nominal' => ['required', 'numeric', 'min:1'],
            'catatan_notaris' => ['nullable', 'string', 'max:2000'],
        ]);

        if (! in_array($order->skema_pembayaran, ['Bayar awal', 'Bayar sebagian', 'Bayar setelah selesai'], true)) {
            throw ValidationException::withMessages([
                'skema_pembayaran' => 'Skema pembayaran belum diatur pada order. Hubungi Admin Legal untuk melengkapi data order.',
            ]);
        }

        $data['skema_pembayaran'] = $order->skema_pembayaran;

        $expectedNominal = $order->totalServiceFee();
        if ((float) $data['nominal'] !== $expectedNominal) {
            throw ValidationException::withMessages(['nominal' => 'Nominal invoice harus sama dengan harga utama ditambah seluruh biaya langkah pekerjaan.']);
        }

        DB::transaction(function () use ($request, $order, $data, $existingPaymentRequest) {
            $paymentRequest = $existingPaymentRequest ?: $order->paymentRequest()->make();
            $before = $paymentRequest->exists ? $paymentRequest->status->value : null;
            $paymentRequest->fill([
                ...$data,
                'status' => TrackDPaymentStatus::Diajukan,
                'requested_at' => now(),
                'verified_by' => null,
                'verified_at' => null,
                'catatan_verifikasi' => null,
                'rejected_by' => null,
                'rejected_at' => null,
            ]);
            $paymentRequest->save();

            $this->recordStatus($request, $order, $before, TrackDPaymentStatus::Diajukan->value, $before ? 'Invoice diajukan ulang notaris.' : 'Invoice diajukan notaris.');

            Audit::record($request, 'payments', $paymentRequest, $before ? 'resubmit_invoice' : 'request_invoice', $before ? 'Notaris mengajukan ulang invoice setelah penolakan admin.' : 'Notaris mengajukan invoice.', [
                'after' => $paymentRequest->only(['invoice_no', 'nominal', 'skema_pembayaran', 'status']),
            ]);

            InAppNotification::forInternalOrder(
                $order,
                'Invoice menunggu verifikasi',
                "Invoice order {$order->order_no} diajukan notaris untuk diverifikasi.",
                "/orders/{$order->id}",
            );
        });

        return back()->with('success', 'Invoice diajukan.');
    }

    public function verify(Request $request, Order $order, PaymentRequest $paymentRequest): RedirectResponse
    {
        $this->authorizeInternal($request, $order, 'payments.verify');
        $this->ensureBelongsToOrder($order, $paymentRequest);
        $this->ensurePaymentPrerequisites($order);
        abort_unless($paymentRequest->status === TrackDPaymentStatus::Diajukan, 422);

        $data = $request->validate([
            'decision' => ['required', Rule::in(['verify', 'reject'])],
            'catatan_verifikasi' => [
                Rule::requiredIf(fn () => $request->string('decision')->toString() === 'reject'),
                'nullable',
                'string',
                'max:2000',
            ],
        ]);

        DB::transaction(function () use ($request, $order, $paymentRequest, $data) {
            $before = $paymentRequest->status;
            $status = $data['decision'] === 'verify'
                ? TrackDPaymentStatus::DiverifikasiAdmin
                : TrackDPaymentStatus::DitolakAdmin;

            $paymentRequest->update([
                'status' => $status,
                'verified_by' => $request->user()->id,
                'verified_at' => now(),
                'catatan_verifikasi' => $data['catatan_verifikasi'] ?? null,
                'rejected_by' => $data['decision'] === 'reject' ? $request->user()->id : null,
                'rejected_at' => $data['decision'] === 'reject' ? now() : null,
            ]);

            $this->recordStatus($request, $order, $before->value, $status->value, $status === TrackDPaymentStatus::DiverifikasiAdmin ? 'Invoice diverifikasi admin.' : 'Invoice ditolak admin.');

            Audit::record($request, 'payments', $paymentRequest, $data['decision'] === 'verify' ? 'verify_invoice' : 'reject_invoice_admin', 'Admin memproses verifikasi invoice.', [
                'before' => ['status' => $before->value],
                'after' => $paymentRequest->fresh()->only(['status', 'verified_by', 'verified_at', 'catatan_verifikasi']),
            ]);

            if ($status === TrackDPaymentStatus::DitolakAdmin) {
                InAppNotification::forNotary($order, 'Invoice ditolak admin', "Invoice order {$order->order_no} ditolak admin.");
            } else {
                InAppNotification::forInternalOrder($order, 'Invoice siap dilunasi', "Invoice order {$order->order_no} sudah diverifikasi Admin Legal dan siap dicatat pelunasannya.", "/orders/{$order->id}");
            }
        });

        return back()->with('success', $data['decision'] === 'verify' ? 'Invoice diverifikasi.' : 'Invoice ditolak admin.');
    }

    public function approve(Request $request, Order $order, PaymentRequest $paymentRequest): RedirectResponse
    {
        $this->authorizeInternal($request, $order, 'payments.approve');
        $this->ensureBelongsToOrder($order, $paymentRequest);
        abort_unless($paymentRequest->status === TrackDPaymentStatus::DiverifikasiAdmin, 422);

        $data = $request->validate([
            'decision' => ['required', Rule::in(['approve', 'reject'])],
            'catatan_approver' => ['nullable', 'string', 'max:2000'],
        ]);

        DB::transaction(function () use ($request, $order, $paymentRequest, $data) {
            $before = $paymentRequest->status;
            $status = $data['decision'] === 'approve'
                ? TrackDPaymentStatus::Disetujui
                : TrackDPaymentStatus::DitolakManajemen;

            $paymentRequest->update([
                'status' => $status,
                'approved_by' => $data['decision'] === 'approve' ? $request->user()->id : null,
                'approved_at' => $data['decision'] === 'approve' ? now() : null,
                'rejected_by' => $data['decision'] === 'reject' ? $request->user()->id : null,
                'rejected_at' => $data['decision'] === 'reject' ? now() : null,
                'catatan_approver' => $data['catatan_approver'] ?? null,
            ]);

            $this->recordStatus($request, $order, $before->value, $status->value, $status === TrackDPaymentStatus::Disetujui ? 'Pembayaran disetujui manajemen.' : 'Pembayaran ditolak manajemen.');

            Audit::record($request, 'payments', $paymentRequest, $data['decision'] === 'approve' ? 'approve_payment' : 'reject_payment_management', 'Manajemen memproses approval pembayaran.', [
                'before' => ['status' => $before->value],
                'after' => $paymentRequest->fresh()->only(['status', 'approved_by', 'approved_at', 'rejected_by', 'rejected_at', 'catatan_approver']),
            ]);

            InAppNotification::forNotary(
                $order,
                $status === TrackDPaymentStatus::Disetujui ? 'Pembayaran disetujui' : 'Pembayaran ditolak manajemen',
                $status === TrackDPaymentStatus::Disetujui ? "Pembayaran order {$order->order_no} disetujui." : "Pembayaran order {$order->order_no} ditolak manajemen.",
            );
        });

        return back()->with('success', $data['decision'] === 'approve' ? 'Pembayaran disetujui.' : 'Pembayaran ditolak manajemen.');
    }

    public function pay(Request $request, Order $order, PaymentRequest $paymentRequest): RedirectResponse
    {
        $this->authorizeInternal($request, $order, 'payments.pay');
        $this->ensureBelongsToOrder($order, $paymentRequest);
        abort_unless($order->status === TrackAStatus::DokumenFisikDiterima, 422, 'Pembayaran hanya dapat dicatat setelah handover dokumen fisik selesai.');
        abort_unless(in_array($paymentRequest->status, [
            TrackDPaymentStatus::DiverifikasiAdmin,
            TrackDPaymentStatus::Disetujui,
        ], true), 422, 'Invoice harus diverifikasi Admin Legal sebelum pembayaran dicatat.');

        $data = $request->validate([
            'bukti' => ['required', 'file', 'mimes:pdf,jpg,jpeg,png', 'max:10240'],
            'catatan' => ['nullable', 'string', 'max:2000'],
        ]);

        DB::transaction(function () use ($request, $order, $paymentRequest, $data) {
            $path = $request->file('bukti')?->store("payments/{$order->id}", 'local');
            $before = $paymentRequest->status;
            $paidAt = now();

            $payment = $paymentRequest->payments()->create([
                'order_id' => $order->id,
                'paid_at' => $paidAt,
                'nominal' => $paymentRequest->nominal,
                'bukti_path' => $path,
                'uploaded_by' => $request->user()->id,
                'catatan' => $data['catatan'] ?? null,
            ]);
            if ($path) {
                DocumentArchiveService::archiveFile($request, Order::class, $order->id, 'payment_proof', 'payment_'.$payment->id, 'bukti_pembayaran', 'Bukti pelunasan', basename($path), $path, $request->file('bukti')->getSize(), [
                    'order_id' => $order->id,
                    'payment_request_id' => $paymentRequest->id,
                    'payment_id' => $payment->id,
                    'paid_at' => $payment->paid_at?->toDateString(),
                    'nominal' => $payment->nominal,
                ], 'Bukti pelunasan diunggah.');
            }

            $paymentRequest->update([
                'status' => TrackDPaymentStatus::Dibayar,
                'paid_at' => $paidAt,
            ]);

            $this->recordStatus($request, $order, $before->value, TrackDPaymentStatus::Dibayar->value, 'Bukti pelunasan diunggah.');

            Audit::record($request, 'payments', $paymentRequest, 'upload_payment_proof', 'Bukti pelunasan diunggah.', [
                'payment' => ['paid_at' => $paidAt->toDateTimeString(), 'nominal' => $paymentRequest->nominal, 'catatan' => $data['catatan'] ?? null],
            ]);

            $order->loadMissing('collaterals');
            OrderRisk::refresh($order);
            $orderCompleted = $order->status === TrackAStatus::DokumenFisikDiterima
                && ! $order->risk_flag
                && $order->collaterals->every(fn ($collateral) => $collateral->doc_status === TrackBDocStatus::FinalDivalidasi);

            if ($orderCompleted) {
                $order->update(['status' => TrackAStatus::Selesai]);
                $order->statusHistories()->create([
                    'track' => 'A',
                    'from_status' => TrackAStatus::DokumenFisikDiterima->value,
                    'to_status' => TrackAStatus::Selesai->value,
                    'actor_type' => 'user',
                    'actor_id' => $request->user()->id,
                    'reason' => 'Bukti pelunasan diunggah setelah dokumen fisik diterima; seluruh kewajiban order selesai.',
                ]);
                Audit::record($request, 'orders', $order, 'close', 'Order otomatis ditutup setelah bukti pelunasan diunggah.');
            }

            InAppNotification::forNotary($order, 'Bukti pelunasan tersedia', "Bukti pelunasan order {$order->order_no} sudah dicatat.");
            if ($orderCompleted) {
                InAppNotification::forNotary($order, 'Order selesai', "Seluruh dokumen dan pembayaran order {$order->order_no} sudah selesai.");
            }
        });

        return back()->with('success', $order->fresh()->status === TrackAStatus::Selesai
            ? 'Bukti pelunasan dicatat dan order selesai.'
            : 'Bukti pelunasan dicatat.');
    }

    public function downloadProof(Request $request, Order $order, PaymentRequest $paymentRequest, int $payment): mixed
    {
        $this->ensureBelongsToOrder($order, $paymentRequest);
        $this->authorizePaymentAccess($request, $order);
        $record = $paymentRequest->payments()->whereKey($payment)->firstOrFail();

        abort_if(! $record->bukti_path || ! Storage::disk('local')->exists($record->bukti_path), 404);

        Audit::record($request, 'payments', $record, 'download_payment_proof', 'Bukti pelunasan diunduh.');

        return Storage::disk('local')->download($record->bukti_path);
    }

    public function previewProof(Request $request, Order $order, PaymentRequest $paymentRequest, int $payment): mixed
    {
        $this->ensureBelongsToOrder($order, $paymentRequest);
        $this->authorizePaymentAccess($request, $order);
        $record = $paymentRequest->payments()->whereKey($payment)->firstOrFail();

        abort_if(! $record->bukti_path || ! Storage::disk('local')->exists($record->bukti_path), 404);

        return response()->file(Storage::disk('local')->path($record->bukti_path), [
            'Content-Disposition' => 'inline; filename="'.addslashes(basename($record->bukti_path)).'"',
        ]);
    }

    private function authorizeNotary(Request $request, Order $order): void
    {
        abort_unless($request->user()?->notary_id && $order->notary_id === $request->user()->notary_id, 403);
        abort_unless($order->sent_to_notary_at !== null, 404);
    }

    private function authorizeInternal(Request $request, Order $order, string $permission): void
    {
        abort_if($request->user()?->notary_id, 403);
        abort_unless($request->user() && $order->isVisibleTo($request->user()), 404);
        abort_unless($request->user()->hasPermission($permission), 403);
    }

    private function authorizePaymentAccess(Request $request, Order $order): void
    {
        $user = $request->user();

        if ($user?->notary_id) {
            abort_unless($order->notary_id === $user->notary_id, 403);

            return;
        }

        abort_unless($user && $order->isVisibleTo($user), 404);
    }

    private function ensureBelongsToOrder(Order $order, PaymentRequest $paymentRequest): void
    {
        abort_unless($paymentRequest->order_id === $order->id, 404);
    }

    private function ensurePaymentPrerequisites(Order $order): void
    {
        $order->loadMissing('collaterals');
        OrderRisk::refresh($order);

        if (! in_array($order->status, [TrackAStatus::DokumenFinalDiunggah, TrackAStatus::DokumenFisikDiterima], true)) {
            throw ValidationException::withMessages([
                'invoice' => 'Invoice baru tersedia setelah seluruh dokumen final disetujui Admin Legal.',
            ]);
        }

        $notReady = $order->collaterals->contains(fn ($collateral) => $collateral->doc_status !== TrackBDocStatus::FinalDivalidasi);
        $expired = $order->collaterals->contains(fn ($collateral) => $collateral->covernote_status === TrackCCovernoteStatus::Kedaluwarsa);

        if ($notReady || $expired || $order->risk_flag) {
            throw ValidationException::withMessages([
                'invoice' => 'Invoice hanya dapat diajukan jika seluruh dokumen final sudah divalidasi dan tidak ada covernote kedaluwarsa.',
            ]);
        }
    }

    private function recordStatus(Request $request, Order $order, ?string $from, string $to, string $reason): void
    {
        $order->statusHistories()->create([
            'track' => 'D',
            'from_status' => $from,
            'to_status' => $to,
            'actor_type' => $request->user()?->notary_id ? 'notary' : 'user',
            'actor_id' => $request->user()->id,
            'reason' => $reason,
        ]);
    }
}
