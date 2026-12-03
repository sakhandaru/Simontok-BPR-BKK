<?php

namespace App\Http\Controllers\Simontok;

use App\Enums\TrackAStatus;
use App\Enums\TrackCCovernoteStatus;
use App\Http\Controllers\Controller;
use App\Models\CovernoteExtension;
use App\Models\Order;
use App\Support\Audit;
use App\Support\DocumentArchiveService;
use App\Support\InAppNotification;
use App\Support\OrderRisk;
use App\Services\CovernotePdfService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class CovernoteController extends Controller
{
    public function previewOrder(Request $request, Order $order): BinaryFileResponse
    {
        abort_unless($order->isVisibleTo($request->user()), 404);
        abort_unless(filled($order->covernote_file_path), 404);

        $disk = Storage::disk('local');
        abort_unless($disk->exists($order->covernote_file_path), 404);

        return response()->file($disk->path($order->covernote_file_path), [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="covernote-'.$order->order_no.'.pdf"',
        ]);
    }

    public function previewExtension(Request $request, Order $order, CovernoteExtension $extension): BinaryFileResponse
    {
        abort_unless($order->isVisibleTo($request->user()), 404);
        abort_unless($extension->order_id === $order->id && filled($extension->file_path), 404);

        $disk = Storage::disk('local');
        abort_unless($disk->exists($extension->file_path), 404);

        return response()->file($disk->path($extension->file_path), [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="covernote-'.$order->order_no.'-perpanjangan-'.$extension->id.'.pdf"',
        ]);
    }

    public function extend(Request $request, Order $order, CovernotePdfService $pdfService): RedirectResponse
    {
        $user = $request->user();
        abort_unless($user?->notary_id && $order->notary_id === $user->notary_id, 404);
        abort_unless(! $order->hasPendingCovernoteApproval(), 422, 'Aktivitas notaris dikunci sampai covernote yang diajukan mendapat keputusan Admin Legal.');
        abort_unless($order->sent_to_notary_at !== null, 422, 'Covernote belum tersedia sebelum order dikirim ke notaris.');
        abort_unless(! in_array($order->status, [TrackAStatus::Draft, TrackAStatus::MenungguApproval, TrackAStatus::PerluPerbaikanOrder], true), 422, 'Covernote belum tersedia pada tahap order ini.');
        abort_unless($order->covernote_end !== null, 422, 'Tanggal jatuh tempo covernote belum tersedia.');

        $source = $request->validate(['source' => ['required', 'in:upload,generate']])['source'];
        if ($source === 'generate') {
            $request->merge(['issued_on' => today()->toDateString()]);
        }

        $data = $request->validate([
            'source' => ['required', 'in:upload,generate'],
            'issued_on' => ['required', 'date'],
            'new_end' => ['required', 'date', 'after:'.$order->covernote_end->toDateString(), 'after_or_equal:issued_on'],
            'catatan' => ['nullable', 'string', 'max:2000'],
            'file' => ['nullable', 'file', 'mimes:pdf', 'max:10240'],
        ]);
        if ($data['source'] === 'upload') {
            $request->validate(['file' => ['required', 'file', 'mimes:pdf', 'max:10240']]);
        } else {
            abort_if($request->hasFile('file'), 422, 'Pilih satu cara untuk membuat covernote perpanjangan.');
        }

        $issuedOn = Carbon::parse($data['issued_on']);
        $newEnd = Carbon::parse($data['new_end']);
        $path = $data['source'] === 'upload'
            ? $request->file('file')->store("documents/{$order->order_no}/covernote", 'local')
            : $this->storeGeneratedPdf(
                $order,
                $pdfService->generate($order, $issuedOn, $issuedOn, $newEnd, true),
                'perpanjangan',
            );

        DB::transaction(function () use ($request, $order, $data, $issuedOn, $path) {
            $extension = $order->covernoteExtensions()->create([
                'old_end' => $order->covernote_end,
                'new_end' => $data['new_end'],
                'issued_on' => $issuedOn,
                'extended_by' => $request->user()->id,
                'catatan' => $data['catatan'] ?? null,
                'file_path' => $path,
                'source' => $data['source'],
                'status' => 'menunggu_approval',
                'created_at' => now(),
            ]);

            Audit::record($request, 'covernotes', $order, 'request_extension', 'Notaris mengajukan perpanjangan covernote order.', [
                'extension_id' => $extension->id,
                'source' => $data['source'],
                'old_end' => $order->covernote_end?->toDateString(),
                'issued_on' => $issuedOn->toDateString(),
                'new_end' => $data['new_end'],
            ]);
            InAppNotification::forOrderMaker($order, 'Perpanjangan covernote menunggu approval', "Perpanjangan covernote order {$order->order_no} menunggu approval Admin Legal.");
        });

        return back()->with('success', 'Perpanjangan covernote diajukan untuk approval Admin Legal.');
    }

    public function approveExtension(Request $request, Order $order, CovernoteExtension $extension): RedirectResponse
    {
        abort_unless($order->isVisibleTo($request->user()), 404);
        abort_unless($extension->order_id === $order->id && $request->user()->hasPermission('covernotes.approve') && $extension->status === 'menunggu_approval', 422);

        DB::transaction(function () use ($request, $order, $extension) {
            $extension->update(['status' => 'disetujui', 'approved_by' => $request->user()->id, 'approved_at' => now()]);
            $order->update([
                'covernote_no' => null,
                'covernote_start' => $extension->issued_on,
                'covernote_end' => $extension->new_end,
                'covernote_file_path' => $extension->file_path,
            ]);
            $order->collaterals()->update([
                'covernote_no' => null,
                'covernote_start' => $extension->issued_on,
                'covernote_end' => $extension->new_end,
                'covernote_file_path' => $extension->file_path,
                'covernote_status' => TrackCCovernoteStatus::Aktif,
            ]);
            $order->collaterals()->increment('extension_count');

            DocumentArchiveService::archiveFile($request, Order::class, $order->id, 'covernote', 'covernote', 'covernote', 'Covernote perpanjangan', basename($extension->file_path), $extension->file_path, Storage::disk('local')->size($extension->file_path), [
                'order_id' => $order->id,
                'extension_id' => $extension->id,
                'source' => $extension->source,
                'issued_on' => $extension->issued_on?->toDateString(),
                'covernote_start' => $extension->issued_on?->toDateString(),
                'covernote_end' => $extension->new_end?->toDateString(),
            ], 'Perpanjangan covernote disetujui.');

            OrderRisk::refresh($order->fresh());
            Audit::record($request, 'covernotes', $order, 'approve_extension', 'Perpanjangan covernote order disetujui Admin Legal.', ['extension_id' => $extension->id]);
            InAppNotification::forNotary($order, 'Perpanjangan covernote disetujui', "Perpanjangan covernote order {$order->order_no} disetujui Admin Legal.");
        });

        return back()->with('success', 'Perpanjangan covernote disetujui.');
    }

    public function rejectExtension(Request $request, Order $order, CovernoteExtension $extension): RedirectResponse
    {
        abort_unless($order->isVisibleTo($request->user()), 404);
        abort_unless($extension->order_id === $order->id && $request->user()->hasPermission('covernotes.approve') && $extension->status === 'menunggu_approval', 422);
        $data = $request->validate(['reason' => ['required', 'string', 'max:2000']]);
        $extension->update(['status' => 'ditolak', 'approved_by' => $request->user()->id, 'approved_at' => now(), 'rejection_reason' => $data['reason']]);
        Audit::record($request, 'covernotes', $order, 'reject_extension', 'Perpanjangan covernote dikembalikan untuk perbaikan.', ['extension_id' => $extension->id, 'reason' => $data['reason']]);
        InAppNotification::forNotary($order, 'Perpanjangan covernote perlu diperbaiki', "Perpanjangan covernote order {$order->order_no} dikembalikan Admin Legal.");

        return back()->with('success', 'Perpanjangan covernote dikembalikan untuk perbaikan.');
    }

    public function refreshRisk(Request $request, Order $order): RedirectResponse
    {
        abort_unless($order->isVisibleTo($request->user()), 404);
        DB::transaction(function () use ($request, $order) {
            $today = today();

            foreach ($order->collaterals as $collateral) {
                if (! $collateral->covernote_end || $collateral->covernote_status === TrackCCovernoteStatus::DigantiSertifikat) {
                    continue;
                }

                $status = match (true) {
                    $collateral->covernote_end->lt($today) => TrackCCovernoteStatus::Kedaluwarsa,
                    $collateral->covernote_end->diffInDays($today) <= 7 => TrackCCovernoteStatus::MendekatiJatuhTempo,
                    default => TrackCCovernoteStatus::Aktif,
                };

                $collateral->update(['covernote_status' => $status]);
            }

            OrderRisk::refresh($order->fresh());
            Audit::record($request, 'covernotes', $order, 'refresh_risk', 'Status covernote diperbarui.');
        });

        return back()->with('success', 'Status covernote diperbarui.');
    }

    private function storeGeneratedPdf(Order $order, string $contents, string $suffix): string
    {
        $path = "documents/{$order->order_no}/covernote/covernote-{$suffix}-".Str::uuid().'.pdf';
        Storage::disk('local')->put($path, $contents);

        return $path;
    }
}
