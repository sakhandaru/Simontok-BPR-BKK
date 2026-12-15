<?php

namespace Tests\Feature;

use App\Enums\TrackAStatus;
use App\Models\Branch;
use App\Models\JobPosition;
use App\Models\Notary;
use App\Models\Order;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Support\InAppNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class NotaryWorkQueueTest extends TestCase
{
    use RefreshDatabase;

    public function test_notary_sees_only_actionable_own_orders_and_notifications(): void
    {
        $this->withoutVite();
        $portal = Permission::create(['code' => 'notary.portal', 'name' => 'Portal Notaris', 'module' => 'notary']);
        $role = Role::create(['code' => 'notaris', 'name' => 'Notaris']);
        $role->permissions()->attach($portal);
        $position = JobPosition::create(['code' => 'NOTARY', 'name' => 'Notaris', 'role_id' => $role->id]);
        $notary = Notary::create(['name' => 'Notaris Satu', 'is_active' => true]);
        $otherNotary = Notary::create(['name' => 'Notaris Dua', 'is_active' => true]);
        $user = User::factory()->create(['job_position_id' => $position->id, 'notary_id' => $notary->id, 'is_active' => true]);
        $branch = Branch::create(['code' => 'T001', 'name' => 'Cabang Test']);

        $actionable = $this->order('ORD-NOTARY-1', $branch, $notary, $user, TrackAStatus::MenungguVerifikasiNotaris);
        $this->order('ORD-NOTARY-2', $branch, $notary, $user, TrackAStatus::MenungguValidasiBpr);
        $this->order('ORD-NOTARY-3', $branch, $otherNotary, $user, TrackAStatus::MenungguVerifikasiNotaris);
        InAppNotification::forNotary($actionable, 'Order baru', 'Periksa order ini.');

        $response = $this->actingAs($user)->get(route('notary.work-queue.index'));
        $response->assertOk();
        $props = $response->original->getData()['page']['props'];
        $this->assertSame('simontok/notary/work-queue', $response->original->getData()['page']['component']);
        $this->assertSame(1, $props['summary']['total']);
        $this->assertSame($actionable->id, $props['tasks'][0]['id']);
        $this->assertSame('Verifikasi order baru', $props['tasks'][0]['title']);
        $this->assertSame('Order baru', $props['notifications']['items'][0]['title']);
    }

    private function order(string $number, Branch $branch, Notary $notary, User $user, TrackAStatus $status): Order
    {
        return Order::create([
            'order_no' => $number,
            'branch_id' => $branch->id,
            'notary_id' => $notary->id,
            'customer_name' => 'Nasabah Test',
            'no_rekening' => '001',
            'status' => $status->value,
            'created_by' => $user->id,
            'sent_to_notary_at' => now(),
        ]);
    }
}
