<?php

// SPDX-License-Identifier: GPL-3.0-or-later

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * EF05: the payments the package posts (recorded before they are sent), named row locks, the start of a delivery's
 * recipient lookup window, and the attempt of an invoice create (a new `Idempotency-Key` after a proven unsent one).
 * No personal data: orders, invoices and payments are referred to by id only. The one exception is a create
 * attempt's `recipient`, kept only until K44 records the issued invoice (then cleared).
 */
return new class () extends Migration {
    public function up(): void
    {
        if (!Schema::hasTable('efaktura_payment_intents')) {
            Schema::create('efaktura_payment_intents', function (Blueprint $table) {
                $table->id();
                $table->char('connection_id', 36);
                $table->string('environment', 32);
                $table->string('invoice_id', 64);
                $table->bigInteger('amount_minor');
                $table->char('currency', 3);
                $table->date('paid_on');
                $table->string('fact_ref', 191);
                $table->string('operation_key', 191);
                $table->char('finance_payment_id', 36)->nullable();
                $table->string('payment_id', 64)->nullable();
                $table->string('status', 16)->default('pending'); // pending|posted|failed|void
                $table->timestamps();
                $table->unique(['connection_id', 'operation_key']);
                $table->index(['connection_id', 'invoice_id']);
                $table->index(['finance_payment_id']);
            });
        }

        // A row per name, created once and locked for update inside a transaction (Support\Locks).
        if (!Schema::hasTable('efaktura_locks')) {
            Schema::create('efaktura_locks', function (Blueprint $table) {
                $table->string('name', 191)->primary();
                $table->timestamp('created_at')->nullable();
            });
        }

        // When a delivery first failed to look its Peppol recipient up; kept across redeliveries (EKR-41).
        if (!Schema::hasTable('efaktura_first_tries')) {
            Schema::create('efaktura_first_tries', function (Blueprint $table) {
                $table->id();
                $table->char('connection_id', 36);
                $table->string('subject_key', 128);
                $table->timestamp('first_tried_at');
                $table->unique(['connection_id', 'subject_key']);
            });
        }

        if (!Schema::hasColumn('efaktura_create_intents', 'attempt')) {
            Schema::table('efaktura_create_intents', function (Blueprint $table) {
                $table->unsignedInteger('attempt')->default(1);
                $table->timestamp('attempt_at')->nullable();
            });
        }

        // The order number an attempt was sent with: its recovery reads efaktura.sk by it, never by today's order.
        if (!Schema::hasColumn('efaktura_create_intents', 'order_number')) {
            Schema::table('efaktura_create_intents', function (Blueprint $table) {
                $table->string('order_number', 100)->nullable();
            });
        }

        // What had changed in an order whose invoice recovery adopted: the durable mark of its hold before the send.
        if (!Schema::hasColumn('efaktura_create_intents', 'changed_fields')) {
            Schema::table('efaktura_create_intents', function (Blueprint $table) {
                $table->string('changed_fields', 191)->nullable();
            });
        }

        // Whether the attempt was decided for Peppol: its recovery does not decide again on a changed order.
        if (!Schema::hasColumn('efaktura_create_intents', 'peppol_expected')) {
            Schema::table('efaktura_create_intents', function (Blueprint $table) {
                $table->boolean('peppol_expected')->nullable();
            });
        }

        // The hold gate before every send and payment: the attempt's build context, so the order can be rebuilt as it
        // was issued and compared with payload_hash, and the difference held, its review and the one accepted.
        if (!Schema::hasColumn('efaktura_create_intents', 'build_context')) {
            Schema::table('efaktura_create_intents', function (Blueprint $table) {
                $table->string('build_context', 255)->nullable();
                $table->char('held_fingerprint', 64)->nullable();
                $table->char('accepted_fingerprint', 64)->nullable();
                $table->unsignedBigInteger('hold_review_id')->nullable();
            });
        }

        // The recipient the attempt was issued to, so its K44 record names them and never the order as it is later.
        // Personal data, kept only until K44 records the invoice or the attempt is proven unsent.
        if (!Schema::hasColumn('efaktura_create_intents', 'recipient')) {
            Schema::table('efaktura_create_intents', function (Blueprint $table) {
                $table->text('recipient')->nullable();
            });
        }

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
        foreach (['create_sent_at', 'recipient', 'build_context', 'held_fingerprint', 'accepted_fingerprint', 'hold_review_id', 'peppol_expected', 'changed_fields', 'order_number'] as $column) {
            if (Schema::hasColumn('efaktura_create_intents', $column)) {
                Schema::table('efaktura_create_intents', function (Blueprint $table) use ($column) {
                    $table->dropColumn($column);
                });
            }
        }

        if (Schema::hasColumn('efaktura_create_intents', 'attempt')) {
            Schema::table('efaktura_create_intents', function (Blueprint $table) {
                $table->dropColumn(['attempt', 'attempt_at']);
            });
        }

        foreach (['efaktura_first_tries', 'efaktura_locks', 'efaktura_payment_intents'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
