<?php

// SPDX-License-Identifier: GPL-3.0-or-later

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Facts about a connection the package learns at run time and its check shows (EF02): a refused Peppol credit, a
 * read-only organisation, an inactive Peppol account, the last organisation refresh, the daily quota warning.
 * Kept here, not in the connection's settings, so they never raise its config revision; and not only as its status
 * reason, which keeps the first reason while the connection stays degraded.
 */
return new class () extends Migration {
    public function up(): void
    {
        if (!Schema::hasTable('efaktura_connection_flags')) {
            Schema::create('efaktura_connection_flags', function (Blueprint $table) {
                $table->id();
                $table->char('connection_id', 36);
                $table->string('flag', 32);
                $table->timestamp('set_at')->useCurrent();
                $table->unique(['connection_id', 'flag']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('efaktura_connection_flags');
    }
};
