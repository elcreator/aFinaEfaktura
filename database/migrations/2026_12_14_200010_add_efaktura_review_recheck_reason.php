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
        if (!Schema::hasTable('efaktura_reviews')) {
            return;
        }

        // Only the column is guarded: a rerun after an interrupted copy resumes it below.
        if (!Schema::hasColumn('efaktura_reviews', 'recheck_reason')) {
            Schema::table('efaktura_reviews', function (Blueprint $table) {
                $table->string('recheck_reason', 500)->nullable();
            });
        }

        // Keyed by id: each update removes the row from the filter, so offset paging would skip rows.
        DB::table('efaktura_reviews')->where('details', 'like', '%"recheck_reason"%')->orderBy('id')
            ->chunkById(500, function ($rows): void {
                foreach ($rows as $row) {
                    $details = json_decode((string) $row->details, true);

                    if (!is_array($details) || !array_key_exists('recheck_reason', $details)) {
                        continue;
                    }

                    $reason = $details['recheck_reason'];
                    unset($details['recheck_reason']);
                    $update = ['details' => $details === [] ? null : json_encode($details, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)];

                    // A reason already in the column is newer than the one left in details: keep it.
                    if ($row->recheck_reason === null) {
                        $update['recheck_reason'] = is_string($reason) && $reason !== '' ? mb_substr($reason, 0, 500) : null;
                    }

                    DB::table('efaktura_reviews')->where('id', $row->id)->update($update);
                }
            });
    }

    public function down(): void
    {
        if (Schema::hasColumn('efaktura_reviews', 'recheck_reason')) {
            // The earlier version reads the reason from details: put it back before the column goes. A rerun after an
            // interruption is safe, as a reason already in details is kept.
            DB::table('efaktura_reviews')->whereNotNull('recheck_reason')->orderBy('id')
                ->chunkById(500, function ($rows): void {
                    foreach ($rows as $row) {
                        $details = $row->details === null ? [] : json_decode((string) $row->details, true);

                        if (!is_array($details) || array_key_exists('recheck_reason', $details)) {
                            continue;
                        }

                        $details['recheck_reason'] = $row->recheck_reason;
                        DB::table('efaktura_reviews')->where('id', $row->id)->update([
                            'details' => json_encode($details, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
                        ]);
                    }
                });

            Schema::table('efaktura_reviews', function (Blueprint $table) {
                $table->dropColumn('recheck_reason');
            });
        }
    }
};
