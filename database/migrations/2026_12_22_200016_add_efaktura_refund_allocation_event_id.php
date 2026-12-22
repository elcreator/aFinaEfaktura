<?php

// SPDX-License-Identifier: GPL-3.0-or-later

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class () extends Migration {
    public function up(): void
    {
        // ACC-13c: the kernel event of the refund's last run, so a confirmation can check that its delivery still waits.
        // Null on rows opened before the update until the refund runs again.
        if (!Schema::hasColumn('efaktura_refund_allocations', 'event_id')) {
            Schema::table('efaktura_refund_allocations', function (Blueprint $table) {
                $table->char('event_id', 36)->nullable();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('efaktura_refund_allocations', 'event_id')) {
            Schema::table('efaktura_refund_allocations', function (Blueprint $table) {
                $table->dropColumn('event_id');
            });
        }
    }
};
