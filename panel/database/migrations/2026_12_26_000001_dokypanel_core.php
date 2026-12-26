<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->text('totp_secret')->nullable()->after('password');
            $table->timestamp('totp_enabled_at')->nullable()->after('totp_secret');
            $table->text('recovery_codes')->nullable()->after('totp_enabled_at');
            $table->timestamp('last_login_at')->nullable()->after('recovery_codes');
            $table->string('last_login_ip', 45)->nullable()->after('last_login_at');
        });

        Schema::create('audit_logs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('action', 100);
            $table->string('subject')->nullable();
            $table->text('details')->nullable();
            $table->string('ip', 45)->nullable();
            $table->timestamp('created_at')->nullable()->index();
        });

        Schema::create('metric_samples', function (Blueprint $table) {
            $table->id();
            $table->timestamp('captured_at')->index();
            $table->float('cpu')->default(0);
            $table->unsignedBigInteger('mem_used')->default(0);
            $table->unsignedBigInteger('mem_total')->default(0);
            $table->unsignedBigInteger('disk_used')->default(0);
            $table->unsignedBigInteger('disk_total')->default(0);
            $table->unsignedBigInteger('net_rx')->default(0);
            $table->unsignedBigInteger('net_tx')->default(0);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('metric_samples');
        Schema::dropIfExists('audit_logs');
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn(['totp_secret', 'totp_enabled_at', 'recovery_codes', 'last_login_at', 'last_login_ip']);
        });
    }
};
