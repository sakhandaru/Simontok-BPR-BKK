<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('covernote_extensions', function (Blueprint $table): void {
            $table->string('change_type', 20)->default('extension')->after('source');
            $table->text('correction_reason')->nullable()->after('change_type');
        });

        DB::table('covernote_extensions')->update(['status' => 'diarsipkan']);

        DB::table('orders')->orderBy('id')->get(['id', 'covernote_file_path'])->each(function (object $order): void {
            if (! $order->covernote_file_path) {
                return;
            }

            $activeExtension = DB::table('covernote_extensions')
                ->where('order_id', $order->id)
                ->where('file_path', $order->covernote_file_path)
                ->latest('id')
                ->first(['id']);

            if ($activeExtension) {
                DB::table('covernote_extensions')->where('id', $activeExtension->id)->update(['status' => 'aktif']);
            }
        });
    }

    public function down(): void
    {
        Schema::table('covernote_extensions', fn (Blueprint $table) => $table->dropColumn(['change_type', 'correction_reason']));
    }
};
