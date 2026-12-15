<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('order_progress_issues', function (Blueprint $table) {
            $table->id();
            $table->foreignId('order_id')->constrained()->cascadeOnDelete();
            $table->foreignId('order_collateral_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('order_collateral_job_id')->nullable()->constrained()->nullOnDelete();
            $table->text('description');
            $table->string('evidence_path')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('resolved_at')->nullable();
            $table->foreignId('resolved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->text('resolution_note')->nullable();
            $table->timestamps();
            $table->index(['order_id', 'created_at']);
        });

        DB::table('order_progress')->whereNotNull('kendala')->orderBy('id')->chunkById(100, function ($rows) {
            foreach ($rows as $row) {
                foreach (preg_split('/\r?\n/', trim($row->kendala)) ?: [] as $entry) {
                    $entry = trim($entry);
                    if ($entry === '') continue;
                    $date = $row->created_at;
                    if (preg_match('/^(\d{2}\/\d{2}\/\d{4} \d{2}:\d{2}) — (.+)$/u', $entry, $match)) {
                        try { $date = Carbon::createFromFormat('d/m/Y H:i', $match[1])->toDateTimeString(); } catch (Throwable) {}
                        $entry = $match[2];
                    }
                    DB::table('order_progress_issues')->insert([
                        'order_id' => $row->order_id,
                        'order_collateral_id' => $row->order_collateral_id,
                        'order_collateral_job_id' => $row->order_collateral_job_id,
                        'description' => $entry,
                        'created_by' => $row->created_by,
                        'created_at' => $date,
                        'updated_at' => $date,
                    ]);
                }
            }
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('order_progress_issues');
    }
};
