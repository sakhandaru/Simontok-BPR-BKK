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
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class CovernoteController extends Controller
{
    public function storeOrder(Request $request, Order $order): RedirectResponse
    {
        abort_unless($request->user()?->hasPermission('covernotes.manage') && $order->isVisibleTo($request->user()), 403);
        abort_unless($order->status === TrackAStatus::PersiapanPekerjaan, 422, 'Covernote awal hanya dapat diunggah setelah notaris menerima dokumen.');

        $data = $request->validate([
            'covernote_start' => ['required', 'date'],
            'covernote_end' => ['required', 'date', 'after_or_equal:covernote_start'],
            'file' => ['required', 'file', 'mimes:pdf', 'max:10240'],
        ]);
        $file = $data['file'];
        $path = $file->store("documents/{$order->order_no}/covernote", 'local');

        DB::transaction(function () use ($request, $order, $data, $file, $path): void {
            $order->update([
                'status' => TrackAStatus::MenungguPersiapanBiaya,
                'covernote_no' => null,
                'covernote_start' => $data['covernote_start'],
                'covernote_end' => $data['covernote_end'],
                'covernote_file_path' => $path,
            ]);
            DocumentArchiveService::archiveFile($request, Order::class, $order->id, 'covernote', 'covernote', 'covernote', 'Covernote', $file->getClientOriginalName(), $path, $file->getSize(), [
                'order_id' => $order->id,
                'source' => 'upload',
                'covernote_start' => $data['covernote_start'],
                'covernote_end' => $data['covernote_end'],
            ], 'Covernote order diunggah Admin Legal.');
            Audit::record($request, 'covernotes', $order, 'upload', 'Admin Legal mengunggah covernote order.');
            InAppNotification::forNotary($order, 'Covernote tersedia', "Covernote order {$order->order_no} telah diunggah Admin Legal. Isi langkah dan biaya pekerjaan untuk melanjutkan.");
        });

        return back()->with('success', 'Covernote diunggah. Notaris dapat melanjutkan persiapan pekerjaan.');
    }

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

    public function extend(Request $request, Order $order): RedirectResponse
    {
        $user = $request->user();
        abort_unless($user && $order->isVisibleTo($user), 404);
        abort_unless(
            ($user->notary_id && $order->notary_id === $user->notary_id && $user->hasPermission('notary.actions'))
            || (! $user->notary_id && $user->hasPermission('covernotes.manage') && ($user->isCentralUser() || $user->branchScopeId() === $order->branch_id)),
            403,
        );
        abort_unless($order->canUpdateCovernoteVersion(), 422, 'Perpanjangan tersedia pada order aktif setelah covernote awal disetujui.');

        $data = $request->validate([
            'change_type' => ['required', 'in:extension,correction'],
            'correction_reason' => ['required_if:change_type,correction', 'nullable', 'string', 'max:2000'],
            'base_file_path' => ['required', 'string'],
            'issued_on' => ['required', 'date'],
            'new_end' => ['required', 'date', 'after_or_equal:issued_on'],
            'catatan' => ['nullable', 'string', 'max:2000'],
            'file' => ['required', 'file', 'mimes:pdf', 'max:10240'],
        ]);

        if ($data['change_type'] === 'extension' && in_array($order->status, [TrackAStatus::Selesai], true)) {
            throw ValidationException::withMessages(['change_type' => 'Perpanjangan baru tidak tersedia untuk order selesai. Gunakan koreksi jika data atau file covernote perlu diperbaiki.']);
        }

        if ($data['change_type'] === 'correction' && blank(trim($data['correction_reason'] ?? ''))) {
            throw ValidationException::withMessages(['correction_reason' => 'Alasan koreksi wajib diisi.']);
        }

        $issuedOn = Carbon::parse($data['issued_on']);
        DB::transaction(function () use ($request, $order, $data, $issuedOn, $user): void {
            $current = Order::query()->whereKey($order->id)->lockForUpdate()->firstOrFail();
            abort_unless($current->isVisibleTo($user), 404);
            abort_unless(
                ($user->notary_id && $current->notary_id === $user->notary_id && $user->hasPermission('notary.actions'))
                || (! $user->notary_id && $user->hasPermission('covernotes.manage') && ($user->isCentralUser() || $user->branchScopeId() === $current->branch_id)),
                403,
            );
            abort_unless($current->canUpdateCovernoteVersion(), 422, 'Perubahan covernote tidak tersedia lagi pada tahap order ini.');
            if ($data['change_type'] === 'extension' && $current->status === TrackAStatus::Selesai) {
                throw ValidationException::withMessages(['change_type' => 'Perpanjangan baru tidak tersedia untuk order selesai. Gunakan koreksi jika data atau file covernote perlu diperbaiki.']);
            }
            if ($current->covernote_file_path !== $data['base_file_path']) {
                throw ValidationException::withMessages(['base_file_path' => 'Covernote sudah diperbarui pihak lain. Muat ulang halaman sebelum menyimpan.']);
            }
            if ($data['change_type'] === 'extension') {
                abort_unless(Carbon::parse($data['new_end'])->gt($current->covernote_end), 422, 'Tanggal akhir perpanjangan harus lebih baru dari covernote aktif.');
            }

            $file = $request->file('file');
            $path = $file->store("documents/{$order->order_no}/covernote", 'local');
            $extension = $current->covernoteExtensions()->create([
                'old_end' => $current->covernote_end,
                'new_end' => $data['new_end'],
                'issued_on' => $issuedOn,
                'extended_by' => $user->id,
                'catatan' => $data['catatan'] ?? null,
                'file_path' => $path,
                'source' => 'upload',
                'change_type' => $data['change_type'],
                'correction_reason' => $data['change_type'] === 'correction' ? trim($data['correction_reason']) : null,
                'status' => 'aktif',
                'created_at' => now(),
            ]);
            $current->covernoteExtensions()
                ->where('id', '!=', $extension->id)
                ->whereIn('status', ['aktif', 'menunggu_approval'])
                ->update([
                    'status' => 'diarsipkan',
                    'approved_by' => null,
                    'approved_at' => null,
                    'rejection_reason' => null,
                ]);
            $current->update([
                'covernote_no' => null,
                'covernote_start' => $issuedOn->toDateString(),
                'covernote_end' => $data['new_end'],
                'covernote_file_path' => $path,
            ]);
            $current->collaterals()->update([
                'covernote_no' => null,
                'covernote_start' => $issuedOn->toDateString(),
                'covernote_end' => $data['new_end'],
                'covernote_file_path' => $path,
                'covernote_status' => match (true) {
                    Carbon::parse($data['new_end'])->lt(today()) => TrackCCovernoteStatus::Kedaluwarsa,
                    Carbon::parse($data['new_end'])->diffInDays(today()) <= 7 => TrackCCovernoteStatus::MendekatiJatuhTempo,
                    default => TrackCCovernoteStatus::Aktif,
                },
            ]);
            if ($data['change_type'] === 'extension') {
                $current->collaterals()->increment('extension_count');
            }

            DocumentArchiveService::archiveFile($request, Order::class, $order->id, 'covernote', 'covernote', 'covernote', $data['change_type'] === 'correction' ? 'Koreksi covernote' : 'Covernote perpanjangan', $file->getClientOriginalName(), $path, $file->getSize(), [
                'order_id' => $order->id,
                'extension_id' => $extension->id,
                'source' => 'upload',
                'change_type' => $data['change_type'],
                'correction_reason' => $extension->correction_reason,
                'issued_on' => $issuedOn->toDateString(),
                'covernote_start' => $issuedOn->toDateString(),
                'covernote_end' => $data['new_end'],
            ], $data['change_type'] === 'correction' ? 'Koreksi covernote dengan alasan.' : 'Perpanjangan covernote diunggah.');
            OrderRisk::refresh($current->fresh());
            Audit::record($request, 'covernotes', $current, $data['change_type'], 'Versi covernote baru langsung aktif.', [
                'extension_id' => $extension->id,
                'old_end' => $extension->old_end?->toDateString(),
                'new_end' => $data['new_end'],
                'reason' => $extension->correction_reason,
            ]);
            if ($user->notary_id) {
                InAppNotification::forOperationalActivity($current, $user, "Versi covernote order {$order->order_no} yang diunggah notaris sudah aktif.", 'covernote_extension');
            } else {
                InAppNotification::forNotary($current, 'Covernote diperbarui Admin Legal', "Versi covernote order {$order->order_no} yang diunggah Admin Legal sudah aktif.");
                InAppNotification::forOperationalActivity($current, $user, "Versi covernote order {$order->order_no} yang diunggah Admin Legal sudah aktif.", 'covernote_extension');
            }
        });

        return back()->with('success', 'Versi covernote baru aktif dan tersimpan dalam riwayat.');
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

}
