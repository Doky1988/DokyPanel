<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('sites', function (Blueprint $table) {
            $table->id();
            $table->string('domain')->unique();
            $table->json('aliases')->nullable();
            $table->string('php_version', 5)->default('8.4');
            $table->string('user', 20);
            $table->boolean('enabled')->default(true);
            $table->boolean('ssl')->default(false);
            $table->timestamps();
        });

        Schema::create('databases', function (Blueprint $table) {
            $table->id();
            $table->string('name')->unique();
            $table->string('username')->unique();
            $table->text('password');
            $table->timestamps();
        });

        Schema::create('dns_zones', function (Blueprint $table) {
            $table->id();
            $table->string('domain')->unique();
            $table->timestamps();
        });

        Schema::create('dns_records', function (Blueprint $table) {
            $table->id();
            $table->foreignId('zone_id')->constrained('dns_zones')->cascadeOnDelete();
            $table->string('name')->default('@');
            $table->string('type', 10);
            $table->text('content');
            $table->unsignedInteger('ttl')->default(300);
            $table->unsignedInteger('priority')->nullable();
            $table->timestamps();
            $table->index(['zone_id', 'name']);
        });

        Schema::create('ftp_users', function (Blueprint $table) {
            $table->id();
            $table->foreignId('site_id')->constrained('sites')->cascadeOnDelete();
            $table->string('username')->unique();
            $table->string('password');
            $table->boolean('active')->default(true);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ftp_users');
        Schema::dropIfExists('dns_records');
        Schema::dropIfExists('dns_zones');
        Schema::dropIfExists('databases');
        Schema::dropIfExists('sites');
    }
};
