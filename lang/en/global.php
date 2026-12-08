<?php

// SPDX-License-Identifier: GPL-3.0-or-later

/*
 * English source strings of aFinaEfaktura (namespace `aFinaEfaktura::global.*`). Only this file is edited by hand.
 * Codes not raised yet are added by the cards that introduce them.
 */

return [
    'module_name' => 'aFinaEfaktura',

    // Errors of the efaktura.sk client (spec §20).
    'error_access_refused' => 'efaktura.sk refused the API key or the sign-in of the connection.',
    'error_account_blocked' => 'The efaktura.sk account cannot work at the moment (a payment of the account failed).',
    'error_org_read_only' => 'The efaktura.sk organisation is read-only: its plan has expired.',
    'error_peppol_no_credit' => 'efaktura.sk has no Peppol sends or credits left for this organisation.',
    'error_not_found' => 'efaktura.sk does not know the record.',
    'error_conflict' => 'efaktura.sk reports a conflict: the same request is still running, or it was sent before with different data.',
    'error_buyer_identity_mismatch' => "The buyer's company ids do not match the business register.",
    'error_send_day_missed' => 'efaktura.sk refused the Peppol send: the invoice was not issued today (Bratislava time).',
    'error_issue_date_too_old' => 'efaktura.sk refused the Peppol send: the invoice is older than efaktura.sk allows.',
    'error_rate_limited' => "efaktura.sk's per-minute request limit is reached.",
    'error_quota_exhausted' => "The organisation's monthly efaktura.sk API calls are used up.",
    'error_transient' => 'efaktura.sk failed or could not be reached. The package tries again.',
    'error_in_doubt' => 'efaktura.sk may have applied the request, but its answer was lost. The package checks before anything is sent again.',
    'error_service_unavailable' => 'efaktura.sk does not answer at all. Deliveries wait until it is back.',
    'error_pagination_limit' => 'The efaktura.sk list is longer than the package reads in one go.',
    'error_download_too_large' => 'The efaktura.sk file is larger than aFina stores.',
    'error_scope_missing' => 'The efaktura.sk API key lacks a permission (scope) this request needs.',
    'error_forbidden' => 'efaktura.sk refused the request for this key or organisation.',
    'error_plan_feature_unavailable' => "The organisation's efaktura.sk plan does not include this feature.",
    'error_plan_limit_reached' => "A limit of the organisation's efaktura.sk plan is reached.",
    'error_module_access_denied' => 'The efaktura.sk module this request needs is not enabled for the organisation.',
    'error_peppol_inactive' => "The organisation's Peppol account in efaktura.sk is not active.",
    'error_peppol_network_mismatch' => 'The organisation is registered in the other Peppol network than the key (test against live).',
    'error_policy_refused' => 'efaktura.sk refused the request.',
    'error_validation' => 'efaktura.sk refused the invoice data.',
    'error_client_error' => 'efaktura.sk refused the request as malformed.',
    'error_http_413' => 'The request to efaktura.sk is too large.',
    'error_config_key_missing' => 'The connection has no efaktura.sk API key.',
    'error_config_organization' => 'The connection has no valid efaktura.sk organisation id.',
    'error_key_environment_mismatch' => 'The efaktura.sk key does not belong to the environment of the connection (sandbox key on live, or live key on test).',
    'error_config_base_url' => 'The efaktura.sk base URL is refused.',
    'error_config_app_name' => 'The User-Agent application name is invalid.',
    'error_config_mode' => 'The sign-in mode of the connection is unknown.',
    'error_config_environment' => 'An efaktura.sk connection is either live or test.',

    // What the operator changes before redelivering.
    'remedy_access_refused' => 'Enter a valid efaktura.sk API key, or connect the account again, then test the connection.',
    'remedy_account_blocked' => 'Settle the efaktura.sk account in efaktura.sk, then test the connection.',
    'remedy_org_read_only' => "Renew the organisation's efaktura.sk plan, then test the connection.",
    'remedy_peppol_no_credit' => 'Buy Peppol credits in efaktura.sk today: from 2027 an invoice must be sent on the day it is issued.',
    'remedy_not_found' => 'Check that the record still exists in efaktura.sk, then redeliver.',
    'remedy_buyer_identity_mismatch' => "Correct the buyer's IČO, DIČ or IČ DPH in the order, then redeliver.",
    'remedy_send_day_missed' => 'Do not send the invoice again automatically. Decide with your accountant: cancel or credit the first invoice, then issue a new one from the manager.',
    'remedy_issue_date_too_old' => 'Decide with your accountant how to deliver this invoice; the package does not change issued invoices.',
    'remedy_pagination_limit' => 'Narrow the request (for example by date) or raise http.max_pages.',
    'remedy_download_too_large' => 'Raise documents.max_bytes in the aFina settings if the file is legitimate, then redeliver.',
    'remedy_scope_missing' => 'Create a new efaktura.sk API key with the scopes invoice:read, invoice:create, invoice:update, invoice:send and invoice:download (scopes of a key cannot be changed), store it in the connection and test it.',
    'remedy_forbidden' => 'Check that the key belongs to the organisation set in the connection (efaktura:organizations lists them), then test the connection.',
    'remedy_plan_feature_unavailable' => 'Upgrade the efaktura.sk plan (the API needs Pro or higher), then redeliver.',
    'remedy_plan_limit_reached' => 'Raise the limit in the efaktura.sk plan, then redeliver.',
    'remedy_module_access_denied' => 'Enable the module in efaktura.sk, then redeliver.',
    'remedy_peppol_inactive' => "Activate the organisation's Peppol account in efaktura.sk (choose efaktura.sk as the provider on the Financial Administration portal), then redeliver.",
    'remedy_peppol_network_mismatch' => 'Use a sandbox key with a test connection and a live key with a live connection for an organisation registered in that network.',
    'remedy_policy_refused' => 'Check the efaktura.sk account and the key, then redeliver.',
    'remedy_validation' => 'Correct the order data efaktura.sk names, then redeliver.',
    'remedy_client_error' => 'This is likely a package problem: report it with the request id from the log.',
    'remedy_config_key_missing' => 'Store the efaktura.sk API key in the connection, then test it.',
    'remedy_config_organization' => 'Set the organisation id of the connection (efaktura:organizations lists them), then test it.',
    'remedy_key_environment_mismatch' => 'Use a sandbox key (efk_pk_test_) with a test connection and a live key (efk_live_ or efk_pk_live_) with a live connection.',
    'remedy_config_base_url' => 'Remove http.base_url; it is meant for the fake server on test connections only.',
    'remedy_config_app_name' => 'Set http.app_name to letters, digits, dots, dashes or underscores.',
    'remedy_config_mode' => 'Set the sign-in mode of the connection to api_key or oauth.',
    'remedy_config_environment' => 'Create the connection with the environment live or test.',
];
