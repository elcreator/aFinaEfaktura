# aFinaEfaktura

aFinaEfaktura helps Slovak Evolution CMS shop owners meet Peppol e-invoicing duties for B2B and B2G orders by issuing
each paid order's invoice in efaktura.sk, sending it through efaktura.sk's Peppol access point and recording it as a
legal document in aFina.

> **Status: early development.** Nothing here is ready for production use yet.

## What it does

An efaktura.sk connection is an aFina connection of the provider `efaktura`. The package routes paid orders that must
go through Peppol, checks the buyer's Peppol eligibility, maps lines and taxes, issues and sends the invoice, and
follows its status through webhooks. It talks to the shop only through aFina.

## Features

- [Configuration reference](docs/configuration.md): every option in one place.
- [Connection](docs/connection.md): OAuth connect (recommended) or API key, health check.
- [Plans, calls and Peppol credits](docs/connection.md#plans-calls-and-peppol-credits).
- [Routing](docs/routing-and-mappings.md#routing), [buyer](docs/routing-and-mappings.md#buyer), [lines](docs/routing-and-mappings.md#lines) and [mappings](docs/routing-and-mappings.md#mappings).
- [Tax and the invoice](docs/invoicing.md#tax-and-the-invoice) and [Peppol eligibility](docs/invoicing.md#peppol-eligibility-and-the-recipient).
- [One invoicing service per order](docs/invoicing.md#one-invoicing-service-per-order), beside other invoicing packages.
- [Issuing, sending and payments](docs/invoicing.md#issuing-sending-and-payments).
- [Refunds and cancelled orders](docs/invoicing.md#refunds-and-cancelled-orders).
- [Webhooks and statuses](docs/webhooks-and-review.md#webhooks-and-statuses) and the [review queue](docs/webhooks-and-review.md#review-queue).

## Requirements

- PHP 8.3 or newer, Evolution CMS with [aFina](https://github.com/elcreator/aFina) 0.1.81 or newer (one invoicing service per order, with legal duties).
  On an older aFina the package registers nothing and says so in the log.
- An efaktura.sk account.

## Install

```sh
cd core
php artisan package:installrequire elcreator/afinaefaktura "*"
php artisan migrate
```

The CMS's own command adds the package to `core/custom/composer.json` and puts the previous state back when the
installation fails.

## Quick start

1. Create the connection in aFina, then Connections, with a short account name (such as `shop`), sign-in `oauth` on `live`, the seller DIČ and VAT payer.
   Leave the organisation empty.
2. Press **Connect** on its card and sign in at efaktura.sk, approve the permissions and choose your company.
3. aFina tests the connection; it is `active` or `degraded` with the reason. See [Connection](docs/connection.md).

## Documentation

- [Connection, plans and credits](docs/connection.md)
- [Routing, buyer, lines and mappings](docs/routing-and-mappings.md)
- [Tax, Peppol eligibility, issuing and payments](docs/invoicing.md)
- [Webhooks, statuses and the review queue](docs/webhooks-and-review.md)
- [Configuration reference](docs/configuration.md)
- [Legal basis](docs/legal-basis.md)
- [efaktura.sk API notes](docs/efaktura-api-notes.md)

## Agent tools

With eMCP (evolution-cms/emcp) installed, AI agents get `efaktura.status` (read), `efaktura.invoice.issue`,
`efaktura.poll` and `efaktura.peppol.record` (actions, `afina_manage`); the review queue is handled by aFina's review
tools. Switch them off with `mcp.enabled`. See [Configuration](docs/configuration.md#agent-tools-mcp).

## Turning the package off

Set `AFINAEFAKTURA_ENABLED=false` (config key `enabled`). The package then registers nothing in the aFina kernel: no
efaktura.sk connection kind, event consumers, job handlers, webhook, Reviews source, schedules, agent tools or `efaktura:*` commands. Migrations, config and
translations stay, and the data already stored stays in aFina's tables, where the kernel's erasure and export still
cover it.

Events published while the package is off are not queued for it and do not arrive after it is turned on again. To
pause only temporarily, pause the package's consumer in Manager (Deliveries): the queue keeps filling meanwhile. For a staging copy of a site, set
`AFINAEFAKTURA_ENABLED=false`.

## Support, security, license

See [CONTRIBUTING.md](CONTRIBUTING.md), [SECURITY.md](SECURITY.md) and [LICENSE](LICENSE).
