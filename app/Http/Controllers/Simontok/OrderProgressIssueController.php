<?php

namespace App\Http\Controllers\Simontok;

use App\Enums\TrackAStatus;
use App\Http\Controllers\Controller;
use App\Models\Order;
use App\Models\OrderProgressIssue;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class OrderProgressIssueController extends Controller
{
    public function store(Request $request, Order $order): RedirectResponse
    {
        $this->authorizeOrder($request, $order, true);
        abort_unless(! $order->hasPendingCovernoteApproval() && in_array($order->status, [
            TrackAStatus::CovernoteDisetujui, TrackAStatus::DokumenValid, TrackAStatus::ProsesAkta,
            TrackAStatus::ProsesBpnSamsat, TrackAStatus::DraftDiunggah,
        ], true) && $order->collaterals()->whereNull('covernote_end')->doesntExist(), 422, 'Kendala baru dapat dicatat setelah covernote disetujui.');

        $data = $request->validate([
            'order_collateral_id' => ['required', 'integer', 'exists:order_collaterals,id'],
            'order_collateral_job_id' => ['required', 'integer', 'exists:order_collateral_jobs,id'],
            'description' => ['required', 'string', 'max:2000'],
            'evidence' => ['nullable', 'file', 'mimes:pdf,jpg,jpeg,png', 'max:10240'],
        ]);
        $collateral = $order->collaterals()->findOrFail($data['order_collateral_id']);
        $job = $collateral->jobs()->findOrFail($data['order_collateral_job_id']);
        $path = $request->file('evidence')?->store("documents/{$order->order_no}/issues", 'local');
        $order->progressIssues()->create([
            'order_collateral_id' => $collateral->id,
            'order_collateral_job_id' => $job->id,
            'description' => trim($data['description']),
            'evidence_path' => $path,
            'created_by' => $request->user()->id,
        ]);

        return back()->with('success', 'Kendala dicatat pada aktivitas order.');
    }

    public function resolve(Request $request, Order $order, OrderProgressIssue $issue): RedirectResponse
    {
        $this->authorizeOrder($request, $order, true);
        abort_unless($issue->order_id === $order->id, 404);
        abort_unless(! in_array($order->status, [TrackAStatus::Selesai, TrackAStatus::Dibatalkan, TrackAStatus::DitolakNotaris], true), 422, 'Kendala pada order yang sudah ditutup tidak dapat diubah.');
        abort_unless($issue->resolved_at === null, 422, 'Kendala ini sudah teratasi.');
        $data = $request->validate(['resolution_note' => ['required', 'string', 'max:2000']]);
        $issue->update([
            'resolution_note' => trim($data['resolution_note']),
            'resolved_at' => now(),
            'resolved_by' => $request->user()->id,
        ]);

        return back()->with('success', 'Kendala ditandai teratasi.');
    }

    public function evidence(Request $request, Order $order, OrderProgressIssue $issue): BinaryFileResponse
    {
        $this->authorizeOrder($request, $order, false);
        abort_unless($issue->order_id === $order->id && filled($issue->evidence_path), 404);
        abort_unless(Storage::disk('local')->exists($issue->evidence_path), 404);

        return response()->file(Storage::disk('local')->path($issue->evidence_path), ['Content-Disposition' => 'inline']);
    }

    private function authorizeOrder(Request $request, Order $order, bool $action): void
    {
        $user = $request->user();
        abort_unless($order->isVisibleTo($user) && $order->sent_to_notary_at !== null, 403);
        if ($action) abort_unless(in_array($user->roleCode(), ['notaris', 'it_admin'], true), 403);
    }
}
