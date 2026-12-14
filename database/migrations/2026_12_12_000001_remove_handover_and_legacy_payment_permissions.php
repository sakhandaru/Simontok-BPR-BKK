<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;

return new class extends Migration
{
    public function up(): void
    {
        // Retain existing progress and audit history while moving live orders
        // onto the final-document milestone used by the new billing flow.
        DB::table('orders')->where('status', 'dokumen_fisik_diterima')->update([
            'status' => 'dokumen_final_diunggah',
            'updated_at' => now(),
        ]);

        $eligibleOrders = DB::table('orders')
            ->whereIn('status', ['dokumen_final_diunggah', 'selesai'])
            ->orderBy('id')
            ->get(['id', 'nominal', 'skema_pembayaran']);

        foreach ($eligibleOrders as $order) {
            $collaterals = DB::table('order_collaterals')->where('order_id', $order->id);
            if (! $collaterals->exists() || (clone $collaterals)->where('doc_status', '!=', 'final_divalidasi')->exists() || (clone $collaterals)->whereNull('doc_status')->exists()) {
                continue;
            }

            $paymentRequest = DB::table('payment_requests')->where('order_id', $order->id)->first();
            $hasPayments = $paymentRequest && DB::table('payments')->where('payment_request_id', $paymentRequest->id)->exists();
            $now = now();
            $amount = (float) ($order->nominal ?? 0) + (float) DB::table('order_step_fees')->where('order_id', $order->id)->sum('amount');

            if (! $paymentRequest) {
                DB::table('payment_requests')->insert([
                    'order_id' => $order->id,
                    'invoice_no' => null,
                    'nominal' => $amount,
                    'skema_pembayaran' => $order->skema_pembayaran,
                    'status' => 'diajukan',
                    'requested_at' => $now,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            } elseif (! $hasPayments && $paymentRequest->status !== 'dibayar') {
                DB::table('payment_requests')->where('id', $paymentRequest->id)->update([
                    'invoice_no' => null,
                    'nominal' => $amount,
                    'skema_pembayaran' => $order->skema_pembayaran,
                    'status' => 'diajukan',
                    'catatan_notaris' => null,
                    'requested_at' => $now,
                    'verified_by' => null,
                    'verified_at' => null,
                    'catatan_verifikasi' => null,
                    'approved_by' => null,
                    'approved_at' => null,
                    'catatan_approver' => null,
                    'rejected_by' => null,
                    'rejected_at' => null,
                    'paid_at' => null,
                    'updated_at' => $now,
                ]);
            }
        }

        $handoverFiles = collect();

        if (Schema::hasTable('order_handovers')) {
            $handoverFiles = $handoverFiles->merge(
                DB::table('order_handovers')->whereNotNull('receipt_path')->pluck('receipt_path')
            );
        }

        if (Schema::hasTable('document_archives')) {
            $archives = DB::table('document_archives')
                ->where('category', 'serah_terima')
                ->orWhere('document_type', 'handover_receipt')
                ->get(['storage_disk', 'file_path']);

            foreach ($archives as $archive) {
                Storage::disk($archive->storage_disk ?: 'local')->delete($archive->file_path);
            }

            DB::table('document_archives')
                ->where('category', 'serah_terima')
                ->orWhere('document_type', 'handover_receipt')
                ->delete();
        }

        foreach ($handoverFiles->filter()->unique() as $path) {
            Storage::disk('local')->delete($path);
        }

        Schema::dropIfExists('order_handovers');

        $permissionIds = DB::table('permissions')
            ->whereIn('code', ['handovers.manage', 'payments.verify', 'payments.approve'])
            ->pluck('id');

        DB::table('role_permissions')->whereIn('permission_id', $permissionIds)->delete();
        DB::table('permissions')->whereIn('id', $permissionIds)->delete();
    }

    public function down(): void
    {
        Schema::create('order_handovers', function ($table): void {
            $table->id();
            $table->foreignId('order_id')->constrained('orders')->cascadeOnDelete();
            $table->foreignId('order_collateral_id')->nullable()->constrained('order_collaterals')->nullOnDelete();
            $table->string('receiver_name');
            $table->string('method', 30);
            $table->date('handed_over_at');
            $table->string('receipt_path')->nullable();
            $table->text('catatan')->nullable();
            $table->foreignId('maker_id')->constrained('users');
            $table->foreignId('checked_by')->nullable()->constrained('users');
            $table->timestamp('made_at')->nullable();
            $table->timestamp('checked_at')->nullable();
            $table->timestamps();
        });

        $permissions = [
            'handovers.manage' => ['name' => 'Catat handover dokumen', 'module' => 'documents'],
            'payments.verify' => ['name' => 'Verifikasi invoice', 'module' => 'payments'],
            'payments.approve' => ['name' => 'Setujui pembayaran', 'module' => 'payments'],
        ];

        foreach ($permissions as $code => $permission) {
            $id = DB::table('permissions')->insertGetId([
                'code' => $code,
                'name' => $permission['name'],
                'module' => $permission['module'],
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            $roleCodes = match ($code) {
                'handovers.manage', 'payments.verify' => ['admin_legal_pusat', 'admin_legal_cabang'],
                'payments.approve' => ['kadiv_ops_pusat', 'admin_legal_pusat', 'kabid_ops_cabang'],
            };

            $roleIds = DB::table('roles')->whereIn('code', $roleCodes)->pluck('id');
            foreach ($roleIds as $roleId) {
                DB::table('role_permissions')->insertOrIgnore([
                    'role_id' => $roleId,
                    'permission_id' => $id,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }
        }
    }
};
