<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // ProFTPD's SQLUserInfo needs the numeric uid/gid, the home directory and a shell.
        Schema::table('sites', function (Blueprint $table) {
            $table->unsignedInteger('uid')->nullable()->after('user');
            $table->unsignedInteger('gid')->nullable()->after('uid');
        });

        Schema::table('ftp_users', function (Blueprint $table) {
            $table->unsignedInteger('uid')->nullable()->after('password');
            $table->unsignedInteger('gid')->nullable()->after('uid');
            $table->string('homedir')->nullable()->after('gid');
            $table->string('shell', 64)->default('/usr/sbin/nologin')->after('homedir');
        });
    }

    public function down(): void
    {
        Schema::table('ftp_users', function (Blueprint $table) {
            $table->dropColumn(['uid', 'gid', 'homedir', 'shell']);
        });
        Schema::table('sites', function (Blueprint $table) {
            $table->dropColumn(['uid', 'gid']);
        });
    }
};
