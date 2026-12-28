<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // The programs that ask for a sign-in. What stands in here was said by them, not checked by us.
        Schema::create('aiax_programs', function (Blueprint $table): void {
            $table->id();
            $table->char('hash', 64)->unique();
            $table->string('client', 500);
            $table->string('kind', 10);
            $table->string('name', 100);
            $table->text('redirects');
            $table->timestamp('read_at')->nullable();
            $table->timestamps();
        });
        Schema::create('aiax_connections', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->unsignedInteger('user_id');
            $table->foreignId('program_id')->nullable()->constrained('aiax_programs')->nullOnDelete();
            $table->string('kind', 10);
            $table->string('name', 100);
            $table->string('host', 255)->default('');
            $table->string('level', 12);
            $table->text('servers')->nullable();
            $table->text('off');
            $table->boolean('lifted')->default(false);
            $table->boolean('shell')->default(false);
            $table->text('ips');
            $table->string('state', 10);
            $table->string('why', 20)->nullable();
            $table->timestamp('ends_at')->nullable();
            $table->timestamp('used_at')->nullable();
            $table->string('used_ip', 45)->nullable();
            $table->timestamps();
            $table->index(['user_id', 'state']);
            $table->foreign('user_id')->references('id')->on('users')->cascadeOnDelete();
        });
        // Codes, tokens and keys: only their hashes are in here.
        Schema::create('aiax_tokens', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('connection_id')->constrained('aiax_connections')->cascadeOnDelete();
            $table->string('kind', 10);
            $table->char('hash', 64)->unique();
            $table->text('bound')->nullable();
            $table->timestamp('ends_at')->nullable()->index();
            $table->timestamp('used_at')->nullable();
            $table->timestamp('created_at')->nullable();
        });
        // Every step. What was sent, what came back and the way back are encrypted: they may hold a piece of a server.
        Schema::create('aiax_steps', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('connection_id')->constrained('aiax_connections')->cascadeOnDelete();
            $table->unsignedInteger('user_id');
            $table->unsignedInteger('server_id')->nullable();
            $table->string('tool', 80);
            $table->string('group', 20);
            $table->string('level', 12);
            $table->string('about', 300)->default('');
            $table->string('state', 10);
            $table->mediumText('asked')->nullable();
            $table->char('asked_hash', 64)->nullable();
            $table->char('seen', 64)->nullable();
            $table->mediumText('answer')->nullable();
            $table->mediumText('back')->nullable();
            $table->string('ip', 45)->nullable();
            $table->timestamp('waits_until')->nullable();
            $table->timestamp('ended_at')->nullable();
            $table->timestamps();
            $table->index(['user_id', 'id']);
            $table->index(['server_id', 'id']);
            $table->index(['state', 'updated_at']);
            $table->foreign('user_id')->references('id')->on('users')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        foreach (['aiax_steps', 'aiax_tokens', 'aiax_connections', 'aiax_programs'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
