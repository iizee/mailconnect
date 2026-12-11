<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('mailboxes', function (Blueprint $table): void {
            $table->unsignedInteger('smtp_credential_version')->default(0);
            $table->string('smtp_credential_state', 24)->default('none');
            $table->string('smtp_credential_marker', 64)->nullable()->unique();
            $table->unsignedBigInteger('smtp_credential_remote_id')->nullable();
            $table->string('smtp_credential_source_created', 19)->nullable();
            $table->text('smtp_credential_password')->nullable();
            $table->json('smtp_credential_protocols')->nullable();
            $table->string('smtp_credential_error')->nullable();
            $table->timestamp('smtp_credential_verified_at')->nullable();
            $table->timestamp('smtp_credential_revoked_at')->nullable();
            $table->index(['domain_id', 'smtp_credential_state']);
        });

        Schema::create('interactive_email_actions', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignId('actor_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('mailbox_id')->constrained()->restrictOnDelete();
            $table->string('mailbox_revision', 32);
            $table->string('message_id', 320)->unique();
            $table->char('confirmation_hash', 64)->nullable();
            $table->mediumText('encrypted_draft')->nullable();
            $table->string('status', 16);
            $table->timestamp('expires_at');
            $table->timestamp('claimed_at')->nullable()->index();
            $table->timestamp('completed_at')->nullable();
            $table->timestamps();
            $table->index(['actor_user_id', 'status']);
            $table->index(['mailbox_id', 'claimed_at']);
            $table->index(['status', 'expires_at']);
            $table->index('completed_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('interactive_email_actions');

        Schema::table('mailboxes', function (Blueprint $table): void {
            $table->dropUnique(['smtp_credential_marker']);
            $table->dropIndex(['domain_id', 'smtp_credential_state']);
            $table->dropColumn([
                'smtp_credential_version', 'smtp_credential_state', 'smtp_credential_marker',
                'smtp_credential_remote_id', 'smtp_credential_source_created', 'smtp_credential_password',
                'smtp_credential_protocols', 'smtp_credential_error', 'smtp_credential_verified_at',
                'smtp_credential_revoked_at',
            ]);
        });
    }
};
