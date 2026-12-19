<?php

// SPDX-License-Identifier: GPL-3.0-or-later

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * EF15: since when (UTC) the package cancels the invoices of cancelled orders itself (Refunds\CancellationStart).
 * Written here, with the update, and by nothing else: a time taken on the first run would be taken again, later, if
 * the row were ever lost, while a missing row now means "ask a person". `dateTime`, as a MySQL `timestamp` moves with
 * the session's time zone. A second run keeps the time.
 */
return new class () extends Migration {
    public function up(): void
    {
        if (!Schema::hasTable('efaktura_starts')) {
            Schema::create('efaktura_starts', function (Blueprint $table) {
                $table->string('name', 64)->primary();
                $table->dateTime('started_at');
            });
        }

        DB::table('efaktura_starts')->insertOrIgnore(['name' => 'order_cancellations', 'started_at' => gmdate('Y-m-d H:i:s')]);
    }

    public function down(): void
    {
        Schema::dropIfExists('efaktura_starts');
    }
};
