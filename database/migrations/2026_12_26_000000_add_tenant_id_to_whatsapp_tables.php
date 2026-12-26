<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Existing accounts keep tenant_id = null: usable only by holders of WhatsApp.Accounts.Manage
// until the app assigns each account to a tenant. Tokens record the creator's tenant.
return new class extends Migration {
    private array $tables = ['whatsapp_accounts', 'whatsapp_tokens'];

    public function up(): void
    {
        foreach ($this->tables as $name) {
            Schema::table($name, fn (Blueprint $table) => $table->string('tenant_id')->nullable()->index());
        }
    }

    public function down(): void
    {
        foreach ($this->tables as $name) {
            Schema::table($name, function (Blueprint $table) {
                $table->dropIndex(['tenant_id']);
                $table->dropColumn('tenant_id');
            });
        }
    }
};
