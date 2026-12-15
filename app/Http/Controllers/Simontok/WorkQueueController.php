<?php

namespace App\Http\Controllers\Simontok;

use App\Enums\TrackAStatus;
use App\Enums\TrackDPaymentStatus;
use App\Http\Controllers\Controller;
use App\Models\Order;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class WorkQueueController extends Controller
{
    public function __invoke(Request $request): Response
    {
        $user = $request->user();
        if ($request->routeIs('notary.work-queue.index')) {
            abort_unless($user->notary_id, 403);
        }
        $orders = Order::query()->submitted()->visibleTo($user)->with(['branch:id,name', 'notary:id,name', 'paymentRequest:id,order_id,status']);
        $tasks = collect();

        if ($user->notary_id) {
            $notaryOrders = (clone $orders)->whereNotNull('sent_to_notary_at');
            $this->add($tasks, (clone $notaryOrders)->where('status', TrackAStatus::MenungguVerifikasiNotaris->value)->get(), 'Verifikasi order baru', 'Periksa dokumen dan putuskan penerimaan order.', 'important');
            $this->add($tasks, (clone $notaryOrders)->where('status', TrackAStatus::PersiapanPekerjaan->value)->whereNotNull('covernote_file_path')->get(), 'Siapkan biaya pekerjaan', 'Covernote sudah tersedia. Lengkapi biaya dan ajukan persetujuan.', 'normal');
            $this->add($tasks, (clone $notaryOrders)->where('status', TrackAStatus::MenungguPersiapanBiaya->value)->get(), 'Siapkan biaya pekerjaan', 'Covernote awal tersedia. Lengkapi biaya langkah dan ajukan persetujuan.', 'normal');
            $this->add($tasks, (clone $notaryOrders)->where('status', TrackAStatus::PerbaikanCovernote->value)->get(), 'Perbaiki biaya pekerjaan', 'Tinjau catatan perbaikan lalu ajukan kembali.', 'important');
            $this->add($tasks, (clone $notaryOrders)->whereIn('status', [TrackAStatus::CovernoteDisetujui->value, TrackAStatus::DokumenValid->value, TrackAStatus::ProsesAkta->value, TrackAStatus::ProsesBpnSamsat->value, TrackAStatus::DraftDiunggah->value])->get(), 'Lanjutkan pekerjaan', 'Catat progres dan lengkapi dokumen final sesuai tahap.', 'normal');
        }

        if ($user->hasPermission('orders.approve')) {
            $this->add($tasks, (clone $orders)->whereIn('status', [TrackAStatus::Diajukan->value, TrackAStatus::MenungguApproval->value, TrackAStatus::DisetujuiKepalaCabang->value])->get(), 'Persetujuan order', 'Tinjau dan putuskan order yang menunggu persetujuan.', 'important');
        }
        if ($user->hasPermission('documents.validate')) {
            $this->add($tasks, (clone $orders)->whereIn('status', [TrackAStatus::MenungguValidasiBpr->value, TrackAStatus::DokumenFinalDiunggah->value])->get(), 'Validasi dokumen final', 'Dokumen final menunggu pemeriksaan legal.', 'important');
        }
        if ($user->hasPermission('covernotes.approve')) {
            $this->add($tasks, (clone $orders)->whereIn('status', [TrackAStatus::MenungguApprovalCovernote->value, TrackAStatus::MenungguApprovalCovernoteKepalaCabang->value])->get(), 'Persetujuan biaya notaris', 'Biaya langkah notaris menunggu persetujuan.', 'important');
        }
        if ($user->hasPermission('payments.pay')) {
            $this->add($tasks, (clone $orders)->whereIn('status', [TrackAStatus::DokumenFinalDiunggah->value, TrackAStatus::DokumenFisikDiterima->value])->whereHas('paymentRequest', fn ($query) => $query->whereIn('status', [TrackDPaymentStatus::Diajukan->value, TrackDPaymentStatus::DiverifikasiAdmin->value, TrackDPaymentStatus::Disetujui->value]))->get(), 'Periksa tagihan & catat pembayaran', 'Rincian tagihan menunggu pemeriksaan Admin Legal dan bukti transaksi.', 'important');
        }
        if ($user->hasPermission('orders.manage')) {
            $this->add($tasks, (clone $orders)->where('status', TrackAStatus::PerluPerbaikanOrder->value)->get(), 'Lengkapi order', 'Order dikembalikan untuk diperbaiki.', 'normal');
            $this->add($tasks, (clone $orders)->where('status', TrackAStatus::PerluPengalihanNotaris->value)->get(), 'Alihkan notaris', 'Notaris pertama menolak order dan perlu dipilihkan notaris pengganti.', 'important');
        }

        $tasks = $tasks->unique(fn (array $task) => $task['id'].'-'.$task['title'])->sortByDesc(fn (array $task) => ($task['priority'] === 'important' ? 2 : 1).'-'.$task['created_at'])->values();

        return Inertia::render($user->notary_id ? 'simontok/notary/work-queue' : 'simontok/work-queue/index', [
            'summary' => ['total' => $tasks->count(), 'important' => $tasks->where('priority', 'important')->count()],
            'tasks' => $tasks->take(60)->values()->all(),
            'isNotary' => (bool) $user->notary_id,
        ]);
    }

    private function add(&$tasks, $orders, string $title, string $reason, string $priority): void
    {
        foreach ($orders as $order) {
            $tasks->push([
                'id' => $order->id,
                'order_no' => $order->order_no,
                'title' => $title,
                'reason' => $reason,
                'priority' => $priority,
                'branch' => $order->branch?->name,
                'notary' => $order->notary?->name,
                'status' => $order->status?->label() ?? $order->status,
                'created_at' => $order->created_at?->format('d M Y H:i'),
            ]);
        }
    }
}
