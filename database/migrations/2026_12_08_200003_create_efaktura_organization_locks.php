<?php

// SPDX-License-Identifier: GPL-3.0-or-later

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * One row per environment and efaktura.sk organisation, locked while a connection binds that organisation (EF02),
 * so two checks at once never bind it to two connections. Only a lock key: the connection's settings say which
 * connection has the organisation, and a row left behind by a deleted connection holds nothing back.
 */
return new class () extends Migration {
    public function up(): void
    {
        if (!Schema::hasTable('efaktura_organization_locks')) {
            Schema::create('efaktura_organization_locks', function (Blueprint $table) {
                $table->id();
                $table->string('environment', 16);
                $table->string('organization_id', 64);
                $table->unique(['environment', 'organization_id']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('efaktura_organization_locks');
    }
};
