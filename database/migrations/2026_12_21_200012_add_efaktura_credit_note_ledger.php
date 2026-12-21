<?php

// SPDX-License-Identifier: GPL-3.0-or-later

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class () extends Migration {
    public function up(): void
    {
        // ACC-12: set when the row attempt reserves its correction in aFina's ledger before any send, so a retry tells an
        // attempt that stopped before its reservation (nothing sent) from one sent by an earlier version without any.
        if (!Schema::hasColumn('efaktura_credit_notes', 'ledger')) {
            Schema::table('efaktura_credit_notes', function (Blueprint $table) {
                $table->boolean('ledger')->default(false);
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('efaktura_credit_notes', 'ledger')) {
            Schema::table('efaktura_credit_notes', function (Blueprint $table) {
                $table->dropColumn('ledger');
            });
        }
    }
};
