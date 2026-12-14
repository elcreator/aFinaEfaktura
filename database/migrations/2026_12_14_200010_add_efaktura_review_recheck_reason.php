<?php

// SPDX-License-Identifier: GPL-3.0-or-later

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * EF10b: the operator's free-text reason of the last recheck that left a review open, an audit field kept out of the
 * item's details (shown in the Reviews tab and to agents) because it may name the buyer. Reasons an earlier version
 * kept in details are moved here.
 */
return new class () extends Migration {
    public function up(): void
    {
        if (!Schema::hasTable('efaktura_reviews') || Schema::hasColumn('efaktura_reviews', 'recheck_reason')) {
            return;
        }

        Schema::table('efaktura_reviews', function (Blueprint $table) {
            $table->string('recheck_reason', 500)->nullable();
        });

        DB::table('efaktura_reviews')->where('details', 'like', '%"recheck_reason"%')->orderBy('id')
            ->each(function (object $row): void {
                $details = json_decode((string) $row->details, true);

                if (!is_array($details) || !array_key_exists('recheck_reason', $details)) {
                    return;
                }

                $reason = $details['recheck_reason'];
                unset($details['recheck_reason']);
                DB::table('efaktura_reviews')->where('id', $row->id)->update([
                    'recheck_reason' => is_string($reason) && $reason !== '' ? mb_substr($reason, 0, 500) : null,
                    'details' => $details === [] ? null : json_encode($details, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
                ]);
            });
    }

    public function down(): void
    {
        if (Schema::hasColumn('efaktura_reviews', 'recheck_reason')) {
            Schema::table('efaktura_reviews', function (Blueprint $table) {
                $table->dropColumn('recheck_reason');
            });
        }
    }
};
