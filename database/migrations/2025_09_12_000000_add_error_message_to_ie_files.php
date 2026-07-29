<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        if (Schema::hasTable('ie_files') && !Schema::hasColumn('ie_files', 'error_message')) {
            Schema::table('ie_files', function (Blueprint $table) {
                $table->text('error_message')->nullable()->after('failed_rows');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('ie_files') && Schema::hasColumn('ie_files', 'error_message')) {
            Schema::table('ie_files', function (Blueprint $table) {
                $table->dropColumn('error_message');
            });
        }
    }
};
