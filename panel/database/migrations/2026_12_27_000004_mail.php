<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('mail_domains', function (Blueprint $table) {
            $table->id();
            $table->string('domain')->unique();
            $table->string('dkim_selector', 32)->default('dkim');
            $table->text('dkim_public')->nullable();
            $table->boolean('active')->default(true);
            $table->timestamps();
        });

        Schema::create('mail_mailboxes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('domain_id')->constrained('mail_domains')->cascadeOnDelete();
            $table->string('email')->unique();
            $table->string('local_part', 64);
            $table->string('name', 120)->nullable();
            $table->text('password_hash');
            $table->unsignedInteger('quota_mb')->default(1024);
            $table->boolean('active')->default(true);
            $table->boolean('autoresponder_enabled')->default(false);
            $table->string('autoresponder_subject', 200)->nullable();
            $table->text('autoresponder_body')->nullable();
            $table->timestamps();
            $table->index(['domain_id', 'local_part']);
        });

        Schema::create('mail_aliases', function (Blueprint $table) {
            $table->id();
            $table->foreignId('domain_id')->constrained('mail_domains')->cascadeOnDelete();
            $table->string('source');
            $table->string('destination');
            $table->boolean('active')->default(true);
            $table->timestamps();
            $table->unique(['domain_id', 'source']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('mail_aliases');
        Schema::dropIfExists('mail_mailboxes');
        Schema::dropIfExists('mail_domains');
    }
};
