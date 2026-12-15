<?php

namespace Tests\Feature;

use App\Enums\TrackAStatus;
use App\Models\Order;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Database\Seeders\DemoFullDataSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class CovernoteSharedWorkflowTest extends TestCase
{
    use RefreshDatabase;

    public function test_notary_and_admin_share_immediate_versions_and_corrections_require_a_reason(): void
    {
        Storage::fake('local');
        $this->seed(DatabaseSeeder::class);
        $this->seed(DemoFullDataSeeder::class);

        $notary = User::where('email', 'notaris')->firstOrFail();
        $legal = User::where('email', 'legal')->firstOrFail();
        $order = Order::where('order_no', 'DEMO-0009')->firstOrFail();
        $oldPath = "documents/{$order->order_no}/covernote/initial.pdf";
        Storage::disk('local')->put($oldPath, '%PDF-1.4 initial');
        $order->update([
            'notary_id' => $notary->notary_id,
            'status' => TrackAStatus::ProsesAkta,
            'covernote_start' => today(),
            'covernote_end' => today()->addDays(5),
            'covernote_file_path' => $oldPath,
        ]);
        $order->collaterals()->update([
            'covernote_start' => today(),
            'covernote_end' => today()->addDays(5),
            'covernote_file_path' => $oldPath,
        ]);

        $this->actingAs($notary)->post(route('notary.orders.covernote-extensions.store', $order), [
            'change_type' => 'extension',
            'base_file_path' => $oldPath,
            'issued_on' => today()->toDateString(),
            'new_end' => today()->addDays(20)->toDateString(),
            'file' => UploadedFile::fake()->create('extension.pdf', 100, 'application/pdf'),
        ])->assertRedirect();

        $first = $order->covernoteExtensions()->firstOrFail();
        $this->assertSame('aktif', $first->status);
        $this->assertSame($first->file_path, $order->fresh()->covernote_file_path);
        $this->assertSame(today()->addDays(20)->toDateString(), $order->collaterals()->firstOrFail()->covernote_end->toDateString());

        $correction = [
            'change_type' => 'correction',
            'base_file_path' => $first->file_path,
            'issued_on' => today()->toDateString(),
            'new_end' => today()->addDays(10)->toDateString(),
            'file' => UploadedFile::fake()->create('corrected.pdf', 100, 'application/pdf'),
        ];
        $this->actingAs($legal)->post(route('orders.covernote-extensions.store', $order), $correction)
            ->assertSessionHasErrors('correction_reason');
        $this->assertSame($first->file_path, $order->fresh()->covernote_file_path);

        $this->actingAs($legal)->post(route('orders.covernote-extensions.store', $order), [
            ...$correction,
            'correction_reason' => 'Tanggal pada PDF sebelumnya keliru.',
        ])->assertRedirect();

        $latest = $order->covernoteExtensions()->latest('id')->firstOrFail();
        $this->assertSame('correction', $latest->change_type);
        $this->assertSame('Tanggal pada PDF sebelumnya keliru.', $latest->correction_reason);
        $this->assertSame($latest->file_path, $order->fresh()->covernote_file_path);
        $this->assertSame(2, $order->covernoteExtensions()->count());
        $this->assertDatabaseHas('document_archives', ['file_path' => $first->file_path, 'status' => 'archived']);
        $this->assertDatabaseHas('document_archives', ['file_path' => $latest->file_path, 'status' => 'active']);

        $this->actingAs($notary)->post(route('notary.orders.covernote-extensions.store', $order), [
            'change_type' => 'extension',
            'base_file_path' => $first->file_path,
            'issued_on' => today()->toDateString(),
            'new_end' => today()->addMonth()->toDateString(),
            'file' => UploadedFile::fake()->create('stale.pdf', 100, 'application/pdf'),
        ])->assertSessionHasErrors('base_file_path');
        $this->assertSame(2, $order->covernoteExtensions()->count());
    }
}
