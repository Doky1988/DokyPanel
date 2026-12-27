<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->unsignedBigInteger('audit_last_seen_id')->default(0)->after('last_login_ip');
        });

        // A meglévő naplóbejegyzéseket ne jelezzük olvasatlanként a frissítés után.
        $latestId = (int) DB::table('audit_logs')->max('id');
        if ($latestId > 0) {
            DB::table('users')->update(['audit_last_seen_id' => $latestId]);
        }
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('audit_last_seen_id');
        });
    }
};
