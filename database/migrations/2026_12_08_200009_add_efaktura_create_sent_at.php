<?php

// SPDX-License-Identifier: GPL-3.0-or-later

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class () extends Migration {
    public function up(): void
    {
        // When the attempt's create was handed to efaktura.sk (null while only its dry run may have run): from then on
        // the attempt may have landed, so a retry skips the dry run.
        if (!Schema::hasColumn('efaktura_create_intents', 'create_sent_at')) {
            Schema::table('efaktura_create_intents', function (Blueprint $table) {
                $table->timestamp('create_sent_at')->nullable();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('efaktura_create_intents', 'create_sent_at')) {
            Schema::table('efaktura_create_intents', function (Blueprint $table) {
                $table->dropColumn('create_sent_at');
            });
        }
    }
};
