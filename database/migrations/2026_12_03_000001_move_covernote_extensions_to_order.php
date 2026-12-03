<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('covernote_extensions', 'order_id')) {
            Schema::table('covernote_extensions', function (Blueprint $table): void {
                $table->foreignId('order_id')->nullable()->after('id')->constrained()->cascadeOnDelete();
            });
        }
        if (! Schema::hasColumn('covernote_extensions', 'issued_on')) {
            Schema::table('covernote_extensions', function (Blueprint $table): void {
                $table->date('issued_on')->nullable()->after('new_end');
            });
        }
        if (! Schema::hasColumn('covernote_extensions', 'source')) {
            Schema::table('covernote_extensions', function (Blueprint $table): void {
                $table->string('source', 20)->default('upload')->after('file_path');
            });
        }
        Schema::table('covernote_extensions', function (Blueprint $table): void {
            $table->foreignId('order_collateral_id')->nullable()->change();
        });

        DB::table('covernote_extensions')->orderBy('id')->get()->each(function (object $extension): void {
            $collateral = DB::table('order_collaterals')->where('id', $extension->order_collateral_id)->first();
            if (! $collateral) {
                return;
            }

            DB::table('covernote_extensions')->where('id', $extension->id)->update([
                'order_id' => $collateral->order_id,
                'issued_on' => $extension->created_at ? substr($extension->created_at, 0, 10) : null,
            ]);
        });

        DB::table('document_archives')
            ->where('documentable_type', 'App\\Models\\OrderCollateral')
            ->where('category', 'covernote')
            ->orderBy('id')
            ->get()
            ->each(function (object $archive): void {
                $collateral = DB::table('order_collaterals')->where('id', $archive->documentable_id)->first();
                if (! $collateral) {
                    return;
                }

                // Give the row a globally unused version before changing its
                // unique-key columns to the order scope.
                $temporaryVersion = ((int) DB::table('document_archives')->max('version')) + (int) $archive->id + 1;
                DB::table('document_archives')->where('id', $archive->id)->update([
                    'version' => $temporaryVersion,
                ]);

                DB::table('document_archives')->where('id', $archive->id)->update([
                    'documentable_type' => 'App\\Models\\Order',
                    'documentable_id' => $collateral->order_id,
                    'document_key' => 'covernote',
                ]);
            });

        DB::table('orders')->orderBy('id')->get(['id', 'covernote_file_path'])->each(function (object $order): void {
            $archives = DB::table('document_archives')
                ->where('documentable_type', 'App\\Models\\Order')
                ->where('documentable_id', $order->id)
                ->where('category', 'covernote')
                ->orderBy('created_at')
                ->orderBy('id')
                ->get();

            foreach ($archives as $archive) {
                $temporaryVersion = ((int) DB::table('document_archives')->max('version')) + (int) $archive->id + 1;
                DB::table('document_archives')->where('id', $archive->id)->update([
                    'version' => $temporaryVersion,
                ]);
            }

            foreach ($archives as $index => $archive) {
                DB::table('document_archives')->where('id', $archive->id)->update([
                    'version' => $index + 1,
                    'status' => $archive->file_path === $order->covernote_file_path ? 'active' : 'archived',
                    'archived_at' => $archive->file_path === $order->covernote_file_path ? null : ($archive->archived_at ?? $archive->created_at),
                ]);
            }
        });
    }

    public function down(): void
    {
        Schema::table('covernote_extensions', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('order_id');
            $table->dropColumn(['issued_on', 'source']);
        });
    }
};
