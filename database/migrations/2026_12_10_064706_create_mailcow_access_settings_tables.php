<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $usesMysql = in_array(Schema::getConnection()->getDriverName(), ['mysql', 'mariadb'], true);

        Schema::create('domains', function (Blueprint $table) use ($usesMysql) {
            $table->id();
            $name = $table->string('name', 253)->unique();
            if ($usesMysql) {
                $name->charset('ascii')->collation('ascii_bin');
            }
            $table->boolean('source_active')->default(false);
            $table->boolean('ai_enabled')->default(false);
            $table->boolean('present_on_server')->default(false);
            $table->timestamp('last_seen_at')->nullable();
            $table->timestamps();
        });

        Schema::create('mailboxes', function (Blueprint $table) use ($usesMysql) {
            $table->id();
            $table->foreignId('domain_id')->constrained()->restrictOnDelete();
            $email = $table->string('email', 254)->unique();
            if ($usesMysql) {
                $email->charset('ascii')->collation('ascii_bin');
            }
            $table->string('source_created', 19)->nullable();
            $table->boolean('source_active')->default(false);
            $table->boolean('ai_enabled')->default(false);
            $table->boolean('present_on_server')->default(false);
            $table->timestamp('last_seen_at')->nullable();
            $table->timestamps();
            $table->index(['domain_id', 'email']);
        });

        Schema::create('app_settings', function (Blueprint $table) {
            $table->unsignedTinyInteger('id')->primary();
            $table->string('notification_email', 254)->nullable();
            $table->timestamp('inventory_synced_at')->nullable();
            $table->string('inventory_error')->nullable();
            $table->timestamps();
        });

        Schema::create('access_audit_logs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('actor_user_id')->constrained('users')->restrictOnDelete();
            $table->string('action', 40);
            $table->string('target_type', 20);
            $table->unsignedBigInteger('target_id');
            $table->json('old_value');
            $table->json('new_value');
            $table->timestamp('created_at');
            $table->index(['target_type', 'target_id']);
        });

        DB::table('app_settings')->insert(['id' => 1, 'created_at' => now(), 'updated_at' => now()]);
    }

    public function down(): void
    {
        Schema::dropIfExists('access_audit_logs');
        Schema::dropIfExists('app_settings');
        Schema::dropIfExists('mailboxes');
        Schema::dropIfExists('domains');
    }
};
