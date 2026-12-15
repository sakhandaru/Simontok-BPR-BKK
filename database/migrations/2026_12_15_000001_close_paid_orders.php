<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::transaction(function (): void {
            $orders = DB::table('orders')
                ->join('payment_requests', 'payment_requests.order_id', '=', 'orders.id')
                ->whereIn('orders.status', ['dokumen_final_diunggah', 'dokumen_fisik_diterima'])
                ->where('payment_requests.status', 'dibayar')
                ->where('orders.risk_flag', false)
                ->select('orders.id', 'orders.status')
                ->orderBy('orders.id')
                ->get();

            foreach ($orders as $order) {
                $collaterals = DB::table('order_collaterals')->where('order_id', $order->id);
                if (! $collaterals->exists()
                    || (clone $collaterals)->where('doc_status', '!=', 'final_divalidasi')->exists()
                    || (clone $collaterals)->whereNull('doc_status')->exists()
                    || (clone $collaterals)->where('covernote_status', 'kedaluwarsa')->exists()) {
                    continue;
                }

                DB::table('orders')->where('id', $order->id)->update([
                    'status' => 'selesai',
                    'updated_at' => now(),
                ]);
                DB::table('order_status_histories')->insert([
                    'order_id' => $order->id,
                    'track' => 'A',
                    'from_status' => $order->status,
                    'to_status' => 'selesai',
                    'actor_type' => 'system',
                    'reason' => 'Order yang sudah dibayar diselesaikan sesuai alur pembayaran baru.',
                    'created_at' => now(),
                ]);
            }
        });
    }

    public function down(): void
    {
        // Penutupan order yang sudah dibayar tidak dibatalkan saat rollback kode.
    }
};
