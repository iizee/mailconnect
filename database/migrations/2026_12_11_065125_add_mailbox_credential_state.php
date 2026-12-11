<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('domains', function (Blueprint $table): void {
            $table->unsignedInteger('access_revision')->default(0);
        });

        Schema::table('mailboxes', function (Blueprint $table): void {
            $table->unsignedInteger('access_revision')->default(0);
            $table->unsignedInteger('credential_version')->default(0);
            $table->string('credential_state', 24)->default('none');
            $table->string('credential_marker', 64)->nullable()->unique();
            $table->unsignedBigInteger('credential_remote_id')->nullable();
            $table->string('credential_source_created', 19)->nullable();
            $table->text('credential_password')->nullable();
            $table->json('credential_protocols')->nullable();
            $table->string('credential_error')->nullable();
            $table->timestamp('credential_verified_at')->nullable();
            $table->timestamp('credential_revoked_at')->nullable();
            $table->index(['domain_id', 'credential_state']);
        });
    }

    public function down(): void
    {
        Schema::table('mailboxes', function (Blueprint $table): void {
            $table->dropUnique(['credential_marker']);
            $table->dropIndex(['domain_id', 'credential_state']);
            $table->dropColumn([
                'access_revision', 'credential_version', 'credential_state', 'credential_marker',
                'credential_remote_id', 'credential_source_created', 'credential_password', 'credential_protocols', 'credential_error',
                'credential_verified_at', 'credential_revoked_at',
            ]);
        });

        Schema::table('domains', function (Blueprint $table): void {
            $table->dropColumn('access_revision');
        });
    }
};
