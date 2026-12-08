<?php

// SPDX-License-Identifier: GPL-3.0-or-later

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Leases of work that calls efaktura.sk and must not run twice at once (Support\Leases): one row per name, its
 * owner and until when it holds. An expired row may be taken over.
 */
return new class () extends Migration {
    public function up(): void
    {
        if (!Schema::hasTable('efaktura_leases')) {
            Schema::create('efaktura_leases', function (Blueprint $table) {
                $table->string('name', 128)->primary();
                $table->string('owner', 32);
                $table->dateTime('expires_at');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('efaktura_leases');
    }
};
