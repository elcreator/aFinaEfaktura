<?php

// SPDX-License-Identifier: GPL-3.0-or-later

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The package's own tables (spec §22). No personal data: orders and invoices are referred to by id only.
 * Everything else (references, mappings, operations, documents, credentials) lives in the kernel. The code that
 * writes them comes with EF02 (quota), EF03 (reviews), EF05 (create intents) and EF07 (deadlines).
 */
return new class () extends Migration {
    public function up(): void
    {
        // Monthly budget of API calls and Peppol sends per connection (month in Europe/Bratislava).
        if (!Schema::hasTable('efaktura_quota')) {
            Schema::create('efaktura_quota', function (Blueprint $table) {
                $table->id();
                $table->char('connection_id', 36);
                $table->char('month', 7); // YYYY-MM
                $table->unsignedInteger('calls')->default(0);
                $table->unsignedInteger('sends')->default(0);
                $table->unsignedInteger('limit_calls')->nullable();
                $table->timestamp('synced_at')->nullable();
                $table->unique(['connection_id', 'month']);
            });
        }

        // Manual review items.
        if (!Schema::hasTable('efaktura_reviews')) {
            Schema::create('efaktura_reviews', function (Blueprint $table) {
                $table->id();
                $table->char('connection_id', 36);
                $table->string('environment', 32);
                $table->string('code', 64);
                $table->string('subject_key', 128); // order:<id>, document:<id>
                $table->json('details')->nullable();
                $table->unsignedInteger('count')->default(1);
                $table->string('status', 16)->default('open'); // open|resolved|dismissed
                // 1 while open, null otherwise: a portable "unique while open" (unique indexes ignore nulls).
                $table->boolean('open_marker')->nullable()->default(true);
                $table->string('resolved_by', 64)->nullable();
                $table->string('reason', 500)->nullable();
                // The chosen action; for a buyer outside Peppol the path and the basis of consent, never the correspondence.
                $table->json('resolution')->nullable();
                $table->timestamps();
                $table->unique(['connection_id', 'code', 'subject_key', 'open_marker'], 'efaktura_reviews_open_unique');
                $table->index(['status', 'updated_at']);
            });
        }

        // An invoice create recorded before it is dispatched (spec §18.2); the payload itself is not kept.
        if (!Schema::hasTable('efaktura_create_intents')) {
            Schema::create('efaktura_create_intents', function (Blueprint $table) {
                $table->id();
                $table->char('connection_id', 36);
                $table->string('environment', 32);
                $table->string('operation_key', 191);
                $table->string('order_local_id', 64);
                $table->string('commerce_source', 64);
                $table->string('document_type', 32);
                $table->date('issue_date');
                $table->string('order_revision', 64)->nullable();
                $table->char('payload_hash', 64);
                $table->string('invoice_id', 64)->nullable(); // efaktura.sk UUID once answered
                $table->string('status', 16)->default('pending'); // pending|created|failed
                $table->timestamps();
                $table->unique(['connection_id', 'operation_key']);
                $table->index(['connection_id', 'order_local_id']);
            });
        }

        // Issue deadlines of documents not issued yet (parked deliveries); after issue the deadline lives in K44.
        if (!Schema::hasTable('efaktura_deadlines')) {
            Schema::create('efaktura_deadlines', function (Blueprint $table) {
                $table->id();
                $table->char('connection_id', 36);
                $table->string('environment', 32);
                $table->string('order_local_id', 64);
                $table->string('commerce_source', 64);
                $table->string('kind', 32); // issue_by
                $table->date('due_on');
                $table->string('status', 16)->default('open'); // open|met|missed
                $table->timestamps();
                $table->unique(['connection_id', 'environment', 'commerce_source', 'order_local_id', 'kind'], 'efaktura_deadlines_subject_unique');
                $table->index(['status', 'due_on']);
            });
        }
    }

    public function down(): void
    {
        foreach (['efaktura_deadlines', 'efaktura_create_intents', 'efaktura_reviews', 'efaktura_quota'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
