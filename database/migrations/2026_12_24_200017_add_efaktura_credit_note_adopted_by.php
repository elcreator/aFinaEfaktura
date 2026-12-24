<?php

// SPDX-License-Identifier: GPL-3.0-or-later

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class () extends Migration {
    public function up(): void
    {
        // ACC-13b: who adopted a credit note issued by hand in efaktura.sk as the row's; the package never sends such a one.
        if (!Schema::hasColumn('efaktura_credit_notes', 'adopted_by')) {
            Schema::table('efaktura_credit_notes', function (Blueprint $table) {
                $table->string('adopted_by', 64)->nullable();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('efaktura_credit_notes', 'adopted_by')) {
            Schema::table('efaktura_credit_notes', function (Blueprint $table) {
                $table->dropColumn('adopted_by');
            });
        }
    }
};
