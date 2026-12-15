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
use Illuminate\Validation\ValidationException;

class PaymentRequestController extends Controller
{
    public function pay(Request $request, Order $order, PaymentRequest $paymentRequest): RedirectResponse
    {
        $this->authorizeInternal($request, $order);
        $this->ensureBelongsToOrder($order, $paymentRequest);

        abort_unless(in_array($paymentRequest->status, [
            TrackDPaymentStatus::Diajukan,
            TrackDPaymentStatus::DiverifikasiAdmin,
            TrackDPaymentStatus::Disetujui,
        ], true), 422, 'Rincian tagihan tidak sedang menunggu pemeriksaan.');

        $data = $request->validate([
            'bukti' => ['required', 'file', 'mimes:pdf,jpg,jpeg,png', 'max:10240'],
            'catatan' => ['nullable', 'string', 'max:2000'],
        ]);

        DB::transaction(function () use ($request, $order, $paymentRequest, $data) {
            $order = Order::whereKey($order->id)->lockForUpdate()->firstOrFail();
            $this->ensurePaymentCanBeSettled($order);
            $paymentRequest = PaymentRequest::whereKey($paymentRequest->id)->lockForUpdate()->firstOrFail();
            abort_unless(in_array($paymentRequest->status, [
                TrackDPaymentStatus::Diajukan,
                TrackDPaymentStatus::DiverifikasiAdmin,
                TrackDPaymentStatus::Disetujui,
            ], true) && ! $paymentRequest->payments()->exists(), 422, 'Pembayaran sudah dicatat atau tagihan tidak lagi menunggu pemeriksaan.');

            $file = $request->file('bukti');
            $path = $file->store("payments/{$order->id}", 'local');
            $paidAt = now();

            $payment = $paymentRequest->payments()->create([
                'order_id' => $order->id,
                'paid_at' => $paidAt,
                'nominal' => $paymentRequest->nominal,
                'bukti_path' => $path,
                'uploaded_by' => $request->user()->id,
                'catatan' => $data['catatan'] ?? null,
            ]);

            DocumentArchiveService::archiveFile($request, Order::class, $order->id, 'payment_proof', 'payment_'.$payment->id, 'bukti_pembayaran', 'Bukti pembayaran', basename($path), $path, $file->getSize(), [
                'order_id' => $order->id,
                'payment_request_id' => $paymentRequest->id,
                'payment_id' => $payment->id,
                'paid_at' => $payment->paid_at?->toDateString(),
                'nominal' => $payment->nominal,
            ], 'Bukti pembayaran diunggah.');

            $before = $paymentRequest->status;
            $paymentRequest->update([
                'status' => TrackDPaymentStatus::Dibayar,
                'verified_by' => $request->user()->id,
                'verified_at' => $paidAt,
                'approved_by' => $request->user()->id,
                'approved_at' => $paidAt,
                'paid_at' => $paidAt,
            ]);

            $order->statusHistories()->create([
                'track' => 'D',
                'from_status' => $before->value,
                'to_status' => TrackDPaymentStatus::Dibayar->value,
                'actor_type' => 'user',
                'actor_id' => $request->user()->id,
                'reason' => 'Rincian tagihan disetujui dan pembayaran dicatat beserta bukti transaksi.',
            ]);

            $previousOrderStatus = $order->status;
            $order->update(['status' => TrackAStatus::Selesai]);
            $order->statusHistories()->create([
                'track' => 'A',
                'from_status' => $previousOrderStatus->value,
                'to_status' => TrackAStatus::Selesai->value,
                'actor_type' => 'user',
                'actor_id' => $request->user()->id,
                'reason' => 'Pembayaran dicatat beserta bukti transaksi; order selesai.',
            ]);

            Audit::record($request, 'payments', $paymentRequest, 'approve_and_record_payment', 'Admin Legal menyetujui rincian tagihan dan mencatat pembayaran beserta bukti transaksi.', [
                'before' => ['status' => $before->value],
                'after' => $paymentRequest->fresh()->only(['nominal', 'status', 'verified_by', 'verified_at', 'approved_by', 'approved_at', 'paid_at']),
                'payment_id' => $payment->id,
                'catatan' => $data['catatan'] ?? null,
            ]);

            Audit::record($request, 'orders', $order, 'close', 'Order selesai otomatis setelah pembayaran dicatat beserta bukti transaksi.', [
                'from_status' => $previousOrderStatus->value,
            ]);

            InAppNotification::forNotary($order, 'Order selesai', "Pembayaran order {$order->order_no} sudah dicatat dan order selesai.");
        });

        return back()->with('success', 'Pembayaran dicatat beserta bukti transaksi. Order selesai.');
    }

    public function downloadProof(Request $request, Order $order, PaymentRequest $paymentRequest, int $payment): mixed
    {
        $this->ensureBelongsToOrder($order, $paymentRequest);
        $this->authorizePaymentAccess($request, $order);
        $record = $paymentRequest->payments()->whereKey($payment)->firstOrFail();

        abort_if(! $record->bukti_path || ! Storage::disk('local')->exists($record->bukti_path), 404);

        Audit::record($request, 'payments', $record, 'download_payment_proof', 'Bukti pembayaran diunduh.');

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

    private function ensurePaymentCanBeSettled(Order $order): void
    {
        $order->loadMissing('collaterals');
        OrderRisk::refresh($order);

        abort_unless(in_array($order->status, [TrackAStatus::DokumenFinalDiunggah, TrackAStatus::DokumenFisikDiterima], true), 422, 'Pembayaran hanya dapat dicatat setelah dokumen final tervalidasi.');
        abort_unless($order->collaterals->every(fn ($collateral) => $collateral->doc_status === TrackBDocStatus::FinalDivalidasi), 422, 'Seluruh dokumen final harus tervalidasi sebelum pembayaran dicatat.');
        abort_unless(! $order->collaterals->contains(fn ($collateral) => $collateral->covernote_status === TrackCCovernoteStatus::Kedaluwarsa), 422, 'Covernote kedaluwarsa harus diperpanjang sebelum pembayaran dicatat.');

        if ($order->risk_flag) {
            throw ValidationException::withMessages(['pembayaran' => 'Order masih ditandai risiko tinggi. Selesaikan risikonya sebelum menyetujui tagihan dan mencatat pembayaran.']);
        }
    }

    private function authorizeInternal(Request $request, Order $order): void
    {
        abort_if($request->user()?->notary_id, 403);
        abort_unless($request->user() && $order->isVisibleTo($request->user()), 404);
        abort_unless($request->user()->hasPermission('payments.pay'), 403);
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
}
