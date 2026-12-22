<?php

// SPDX-License-Identifier: GPL-3.0-or-later

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class () extends Migration {
    public function up(): void
    {
        // ACC-12: the `refunds.blocked_codes` code of a blocked row, kept until its ledger block and review are done, so a
        // redelivery finishes them after a stop.
        if (!Schema::hasColumn('efaktura_credit_notes', 'blocked_code')) {
            Schema::table('efaktura_credit_notes', function (Blueprint $table) {
                $table->string('blocked_code', 191)->nullable();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('efaktura_credit_notes', 'blocked_code')) {
            Schema::table('efaktura_credit_notes', function (Blueprint $table) {
                $table->dropColumn('blocked_code');
            });
        }
    }
};
