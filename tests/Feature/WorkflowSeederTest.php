<?php

namespace Tests\Feature;

use App\Enums\TrackBDocStatus;
use App\Enums\TrackAStatus;
use App\Enums\TrackDPaymentStatus;
use App\Models\Order;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Database\Seeders\DemoFullDataSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class WorkflowSeederTest extends TestCase
{
    use RefreshDatabase;

    public function test_full_seeder_registers_workflow_roles_and_statuses(): void
    {
        $this->seed(DatabaseSeeder::class);
        $this->seed(DemoFullDataSeeder::class);

        $this->assertNull(Role::where('code', 'keuangan')->first());
        $this->assertNotNull(Role::where('code', 'kadiv_ops_pusat')->first());
        $this->assertNull(Permission::where('code', 'payments.verify')->first());
        $this->assertNull(Permission::where('code', 'payments.approve')->first());
        $this->assertNotNull(Permission::where('code', 'payments.pay')->first());
        $this->assertNotNull(Permission::where('code', 'documents.validate')->first());

        $statuses = Order::query()->pluck('status')->map(fn ($status) => $status->value)->unique();

        $this->assertTrue($statuses->contains('menunggu_approval'));
        $this->assertTrue($statuses->contains('perlu_perbaikan_order'));
        $this->assertTrue($statuses->contains('disetujui_kepala_cabang'));

        $legal = User::where('email', 'legal')->firstOrFail();
        $this->assertTrue($legal->hasPermission('payments.pay'));
    }

    public function test_branch_manager_cannot_approve_pending_order(): void
    {
        $this->seed(DatabaseSeeder::class);
        $this->seed(DemoFullDataSeeder::class);

        $manager = User::where('email', 'pimpinan')->firstOrFail();
        $order = Order::where('order_no', 'DEMO-0003')->firstOrFail();

        $this->actingAs($manager)
            ->post(route('orders.approve', $order))
            ->assertForbidden();

        $this->assertSame('menunggu_approval', $order->fresh()->status->value);
        $this->assertNull($order->fresh()->sent_to_notary_at);
    }

    public function test_branch_approver_cannot_approve_another_branch_order(): void
    {
        $this->seed(DatabaseSeeder::class);
        $this->seed(DemoFullDataSeeder::class);

        $operational = User::where('email', 'kadiv')->firstOrFail();
        $order = Order::where('order_no', 'DEMO-0003')->firstOrFail();

        $this->actingAs($operational)
            ->post(route('orders.approve', $order))
            ->assertNotFound();

        $this->assertSame('menunggu_approval', $order->fresh()->status->value);
    }

    public function test_handover_route_is_removed(): void
    {
        $this->seed(DatabaseSeeder::class);
        $this->seed(DemoFullDataSeeder::class);

        $legal = User::where('email', 'legal')->firstOrFail();
        $order = Order::where('order_no', 'DEMO-0006')->firstOrFail();
        $this->actingAs($legal)
            ->post("/orders/{$order->id}/handovers")
            ->assertNotFound();
    }

    public function test_assigned_notary_can_accept_received_documents(): void
    {
        $this->seed(DatabaseSeeder::class);
        $this->seed(DemoFullDataSeeder::class);

        $notary = User::where('email', 'notaris')->firstOrFail();
        $order = Order::where('notary_id', $notary->notary_id)
            ->where('status', 'menunggu_verifikasi_notaris')
            ->firstOrFail();

        $this->actingAs($notary)
            ->post(route('notary.orders.accept-documents', $order))
            ->assertRedirect();

        $this->assertSame('persiapan_pekerjaan', $order->fresh()->status->value);
        $this->assertDatabaseHas('notifications', [
            'recipient_type' => 'user',
            'recipient_id' => $order->created_by,
            'title' => 'Order diterima notaris',
        ]);
    }

    public function test_assigned_notary_progress_starts_akta_stage(): void
    {
        $this->seed(DatabaseSeeder::class);
        $this->seed(DemoFullDataSeeder::class);

        $notary = User::where('email', 'notaris')->firstOrFail();
        $order = Order::where('status', 'dokumen_valid')->firstOrFail();
        $order->update(['notary_id' => $notary->notary_id]);
        $collateral = $order->collaterals()->with('jobType.steps')->firstOrFail();
        $job = $collateral->jobs()->firstOrFail();
        $step = $collateral->jobType->steps->first()->name;
        $order->stepFees()->create(['order_collateral_id' => $collateral->id, 'order_collateral_job_id' => $job->id, 'step_name' => $step, 'amount' => 0, 'sort_order' => 1, 'entered_by' => $notary->id]);
        $order->stepFees()->create(['order_collateral_id' => $collateral->id, 'order_collateral_job_id' => $job->id, 'step_name' => 'Selesai', 'amount' => 0, 'sort_order' => 2, 'entered_by' => $notary->id]);

        $this->actingAs($notary)
            ->post(route('notary.orders.progress.store', $order), [
                'order_collateral_id' => $collateral->id,
                'order_collateral_job_id' => $job->id,
                'status' => $step,
                'catatan' => 'Proses pekerjaan dimulai.',
            ])
            ->assertRedirect();

        $this->assertSame('proses_akta', $order->fresh()->status->value);
    }

    public function test_legal_can_settle_generated_billing_once(): void
    {
        $this->seed(DatabaseSeeder::class);
        $this->seed(DemoFullDataSeeder::class);
        Storage::fake('local');

        $order = Order::where('status', 'dokumen_final_diunggah')
            ->whereHas('paymentRequest', fn ($query) => $query->where('status', 'diajukan'))
            ->firstOrFail();
        $order->collaterals()->update(['doc_status' => TrackBDocStatus::FinalDivalidasi, 'covernote_end' => now()->addMonth(), 'covernote_status' => 'aktif']);
        $order->collaterals()->each(fn ($collateral) => $collateral->jobs()->update(['sla_due_at' => now()->addMonth()]));
        $order->update(['risk_flag' => false]);
        $paymentRequest = $order->paymentRequest;

        $legal = User::where('email', 'legal')->firstOrFail();
        $this->actingAs($legal)
            ->post(route('orders.payment-requests.pay', [$order, $paymentRequest]), [
                'bukti' => UploadedFile::fake()->create('bukti.pdf', 10, 'application/pdf'),
            ])
            ->assertRedirect();
        $this->assertSame('dibayar', $paymentRequest->fresh()->status->value);
        $this->assertSame(1, $paymentRequest->payments()->count());
        $this->assertSame('selesai', $order->fresh()->status->value);
        $this->assertDatabaseHas('order_status_histories', [
            'order_id' => $order->id,
            'track' => 'A',
            'from_status' => 'dokumen_final_diunggah',
            'to_status' => 'selesai',
        ]);

        $this->actingAs($legal)
            ->post(route('orders.payment-requests.pay', [$order, $paymentRequest]), [
                'bukti' => UploadedFile::fake()->create('bukti-lagi.pdf', 10, 'application/pdf'),
            ])
            ->assertStatus(422);
        $this->assertSame(1, $paymentRequest->payments()->count());
    }

    public function test_manual_close_route_is_removed(): void
    {
        $this->seed(DatabaseSeeder::class);
        $this->seed(DemoFullDataSeeder::class);

        $order = Order::where('status', 'selesai')->firstOrFail();
        $legal = User::where('email', 'legal')->firstOrFail();

        $this->actingAs($legal)
            ->post("/orders/{$order->id}/close")
            ->assertNotFound();
    }

    public function test_notary_cannot_extend_before_order_covernote_exists(): void
    {
        $this->seed(DatabaseSeeder::class);
        $this->seed(DemoFullDataSeeder::class);

        $notary = User::where('email', 'notaris')->firstOrFail();
        $order = Order::where('sent_to_notary_at', '!=', null)
            ->whereHas('collaterals', fn ($query) => $query->whereNotNull('covernote_end'))
            ->firstOrFail();
        $order->update(['notary_id' => $notary->notary_id]);
        $this->actingAs($notary)
            ->post(route('notary.orders.covernote-extensions.store', $order), [
                'source' => 'generate',
                'new_end' => now()->addMonth()->toDateString(),
            ])
            ->assertStatus(422);
    }

    public function test_admin_legal_uploads_covernote_before_notary_can_prepare_steps(): void
    {
        Storage::fake('local');
        $this->seed(DatabaseSeeder::class);
        $this->seed(DemoFullDataSeeder::class);

        $legal = User::where('email', 'legal')->firstOrFail();
        $notary = User::where('email', 'notaris')->firstOrFail();
        $order = Order::where('order_no', 'DEMO-0006')->firstOrFail();
        $order->update(['notary_id' => $notary->notary_id]);

        $this->actingAs($notary)->post(route('notary.orders.accept-documents', $order))->assertRedirect();
        $this->assertSame(TrackAStatus::PersiapanPekerjaan, $order->fresh()->status);
        $this->actingAs($notary)->put(route('notary.orders.step-fees.update', $order), ['fees' => []])->assertStatus(422);
        $this->actingAs($notary)->post("/notary/orders/{$order->id}/covernote")->assertNotFound();

        $this->actingAs($legal)->post(route('orders.covernote.store', $order), [
            'covernote_start' => today()->toDateString(),
            'covernote_end' => today()->addMonth()->toDateString(),
            'file' => UploadedFile::fake()->create('covernote.pdf', 200, 'application/pdf'),
        ])->assertRedirect();

        $this->assertNotNull($order->fresh()->covernote_file_path);
        Storage::disk('local')->assertExists($order->fresh()->covernote_file_path);
        $this->assertDatabaseHas('document_archives', [
            'documentable_id' => $order->id,
            'document_type' => 'covernote',
            'uploaded_by' => $legal->id,
        ]);
    }
}
