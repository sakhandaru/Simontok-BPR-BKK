<?php

namespace Tests\Feature;

use App\Enums\TrackAStatus;
use App\Models\Branch;
use App\Models\JobPosition;
use App\Models\JobType;
use App\Models\Notary;
use App\Models\Order;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class OrderProgressIssueTest extends TestCase
{
    use RefreshDatabase;

    public function test_notary_records_and_resolves_issue_without_completing_step(): void
    {
        $permission = Permission::create(['code' => 'notary.actions', 'name' => 'Aksi notaris', 'module' => 'notary']);
        $portal = Permission::create(['code' => 'notary.portal', 'name' => 'Portal notaris', 'module' => 'notary']);
        $role = Role::create(['code' => 'notaris', 'name' => 'Notaris']);
        $role->permissions()->attach([$permission->id, $portal->id]);
        $position = JobPosition::create(['code' => 'NOTARY', 'name' => 'Notaris', 'role_id' => $role->id]);
        $notary = Notary::create(['name' => 'Notaris Test', 'is_active' => true]);
        $user = User::factory()->create(['job_position_id' => $position->id, 'notary_id' => $notary->id, 'is_active' => true]);
        $branch = Branch::create(['code' => 'T001', 'name' => 'Cabang Test']);
        $jobType = JobType::create(['code' => 'TST', 'name' => 'Pengikatan']);
        $order = Order::create([
            'order_no' => 'ORD-ISSUE-001', 'branch_id' => $branch->id, 'notary_id' => $notary->id,
            'customer_name' => 'Nasabah Test', 'no_rekening' => '001',
            'status' => TrackAStatus::CovernoteDisetujui, 'created_by' => $user->id,
            'sent_to_notary_at' => now(),
        ]);
        $collateral = $order->collaterals()->create([
            'job_type_id' => $jobType->id, 'nama_agunan' => 'Agunan Test',
            'covernote_end' => today()->addMonth(),
        ]);
        $job = $collateral->jobs()->firstOrFail();

        $this->actingAs($user)->post(route('notary.orders.progress-issues.store', $order), [
            'order_collateral_id' => $collateral->id,
            'order_collateral_job_id' => $job->id,
            'description' => 'Dokumen dari instansi belum tersedia.',
        ])->assertRedirect();

        $issue = $order->progressIssues()->firstOrFail();
        $this->assertSame('Dokumen dari instansi belum tersedia.', $issue->description);
        $this->assertSame(0, $order->progress()->count());
        $this->assertSame(TrackAStatus::CovernoteDisetujui, $order->fresh()->status);

        $this->actingAs($user)->post(route('notary.orders.progress-issues.resolve', [$order, $issue]), [
            'resolution_note' => 'Dokumen diterima dari instansi.',
        ])->assertRedirect();

        $this->assertNotNull($issue->fresh()->resolved_at);
        $this->assertSame('Dokumen diterima dari instansi.', $issue->fresh()->resolution_note);
        $this->assertSame(0, $order->progress()->count());
    }
}
