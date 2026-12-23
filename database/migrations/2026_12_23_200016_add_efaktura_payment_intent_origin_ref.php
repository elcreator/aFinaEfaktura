<?php

// SPDX-License-Identifier: GPL-3.0-or-later

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class () extends Migration {
    public function up(): void
    {
        // ACC-07ef: the local ref the intent's export is recorded under in aFina (Payments\PaymentIntents::originRef()),
        // chosen once and kept, so a retry or a recovery confirms the export it opened.
        if (!Schema::hasColumn('efaktura_payment_intents', 'origin_ref')) {
            Schema::table('efaktura_payment_intents', function (Blueprint $table) {
                $table->string('origin_ref', 191)->nullable();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('efaktura_payment_intents', 'origin_ref')) {
            Schema::table('efaktura_payment_intents', function (Blueprint $table) {
                $table->dropColumn('origin_ref');
            });
        }
    }
};
