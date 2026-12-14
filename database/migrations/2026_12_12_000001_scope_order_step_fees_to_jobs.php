<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('order_step_fees', function (Blueprint $table): void {
            $table->foreignId('order_collateral_job_id')->nullable()->after('order_collateral_id')->constrained('order_collateral_jobs')->cascadeOnDelete();
        });

        DB::table('order_step_fees')->orderBy('id')->each(function (object $fee): void {
            $jobId = DB::table('order_collateral_jobs')->where('order_collateral_id', $fee->order_collateral_id)->orderBy('id')->value('id');
            if ($jobId) {
                DB::table('order_step_fees')->where('id', $fee->id)->update(['order_collateral_job_id' => $jobId]);
            }
        });

        DB::table('order_collaterals')->orderBy('id')->each(function (object $collateral): void {
            $jobIds = DB::table('order_collateral_jobs')->where('order_collateral_id', $collateral->id)->orderBy('id')->pluck('id');
            $sourceJobId = $jobIds->first();
            if (! $sourceJobId || $jobIds->count() < 2) {
                return;
            }

            $sourceFees = DB::table('order_step_fees')->where('order_collateral_job_id', $sourceJobId)->orderBy('sort_order')->orderBy('id')->get();
            foreach ($jobIds->skip(1) as $jobId) {
                foreach ($sourceFees as $fee) {
                    DB::table('order_step_fees')->insert([
                        'order_id' => $fee->order_id,
                        'order_collateral_id' => $fee->order_collateral_id,
                        'order_collateral_job_id' => $jobId,
                        'job_type_step_id' => null,
                        'step_name' => $fee->step_name,
                        'amount' => 0,
                        'sort_order' => $fee->sort_order,
                        'entered_by' => $fee->entered_by,
                        'created_at' => $fee->created_at,
                        'updated_at' => $fee->updated_at,
                    ]);
                }
            }
        });

        Schema::table('order_step_fees', function (Blueprint $table): void {
            $table->dropUnique('order_step_fee_step_unique');
            $table->unique(['order_collateral_job_id', 'job_type_step_id'], 'order_step_fee_job_step_unique');
            $table->index(['order_id', 'order_collateral_job_id'], 'order_step_fee_order_job_index');
        });
    }

    public function down(): void
    {
        Schema::table('order_step_fees', function (Blueprint $table): void {
            $table->dropUnique('order_step_fee_job_step_unique');
            $table->dropIndex('order_step_fee_order_job_index');
            $table->dropConstrainedForeignId('order_collateral_job_id');
        });
    }
};
