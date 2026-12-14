<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('order_progress', 'kendala')) {
            Schema::table('order_progress', function (Blueprint $table): void {
                $table->text('kendala')->nullable()->after('catatan');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('order_progress', 'kendala')) {
            Schema::table('order_progress', function (Blueprint $table): void {
                $table->dropColumn('kendala');
            });
        }
    }
};
