# Routing, buyer, lines and mappings
## Routing

Each order goes to at most one efaktura.sk connection of its environment (live orders to live connections, test
orders to test connections). Without rules, the only connection takes it. With several connections, set
`routing.rules`; the first matching rule wins:

```php
'routing' => ['rules' => [
    ['match' => ['currency' => 'EUR', 'country' => ['SK', 'CZ']], 'connection' => 'org:<organisation id>'],
    ['match' => ['domain' => 'b2b.example.test'], 'connection' => 'id:<connection id>'],
]],
```

- `match` takes `currency`, `lang`, `domain` and `country` (the billing country), case-insensitive, one value or a
  list. A field the order lacks does not match.
- `connection` names a connection as `id:<connection id>`, `org:<organisation id>`, `key:<account key>` or
  `config:<config key>`. A plain name without a prefix is looked up as all four; if it fits more than one
  connection, routing stops (`ROUTING_RULES_INVALID`) and the message names the connections.
- If the matching rule's connection is not usable (not connected, paused, failing), the order waits. It never falls
  through to the next rule, because that rule may invoice from another company.
- Without a matching rule, the one connection no rule names takes the order. If there is none, the order waits. If
  there are several, the order is refused with `ROUTING_AMBIGUOUS`.
- A malformed rule stops all routing (`ROUTING_RULES_INVALID`) until it is fixed.
- Once the first document of an order is issued, its connection is fixed for good.

## Buyer

efaktura.sk takes the buyer inside each invoice. The package keeps no contact book there; it sends the buyer as the
order stored them:

| `customer` field | From the order |
|---|---|
| `name` | the company (customer, else billing address), else the person's name |
| `ico` | IČO (company id), only as 8 digits |
| `dic` | DIČ (tax id) without a country prefix |
| `ic_dph` | IČ DPH (VAT id) |
| `address` | billing address: `street` (lines 1 and 2), `city`, `postalCode`, `country` (ISO code, or `buyers.country_map`) |
| `email`, `phone` | only when `buyers.send_contact` allows it (on for companies, off for private persons), and only valid ones (phone in E.164) |

- The three ids stay apart. The IČO never stands in for the DIČ: Peppol finds the buyer by the DIČ.
- DIČ and IČ DPH are checked and sent without spaces, dots and dashes, in upper case (`sk 2099.000.001` goes as
  `SK2099000001`).
- A tax id typed with an `SK` prefix is an IČ DPH, not a DIČ. It is sent as `ic_dph` if the order has no VAT id.
- If the DIČ differs from the digits of a Slovak IČ DPH, or the tax id field holds another VAT id than the VAT id field, the
  order stops and a review item `BUYER_IDS_MISMATCH` is opened.
- The DIČ is never taken from the IČ DPH unless you set `buyers.derive_dic_from_vat = true`.
- An IČO that is not 8 digits is left out.
- An order without a buyer name is refused (`BUYER_NAME_MISSING`). So is a country name that `buyers.country_map`
  does not know (`COUNTRY_UNKNOWN`).

## Lines

Each line carries its name (cut to `items.description_max`, 255 by default) and its quantity. Its unit comes from the
`efaktura.unit` mapping of its SKU, then `*`, then `items.unit` (`ks`). Prices and VAT rates are set when the invoice
is built (see "Tax and the invoice"). No EAN is sent, because aFina's order lines carry none.

## Mappings

Mappings are kept per connection in aFina (its manager, or the agent tools `afina.mapping.list` and `afina.mapping.save`):

| Domain | Keys | Value |
|---|---|---|
| `efaktura.vat_rate` | `rate:<percent>`, `code:<tax code>`, `shipping`, `*` | `{"vat_rate": "23"}`, one of `tax.allowed_rates` |
| `efaktura.tax_treatment` | `country:<ISO>` (billing), `delivery:<ISO>` (a Slovak buyer whose goods go to that country; wins), `*` | `{"tax_treatment": "…", "exemption_reason": "…"}` |
| `efaktura.payment_method` | the shop's method code, `kind:<kind>`, `*` | `{"payment_method": "…"}` |
| `efaktura.language` | `<lang>` in lower case with `-` (`sk`, `en-us`), `*` | `{"language": "sk"}` |
| `efaktura.unit` | `sku:<sku>`, `*` | `{"unit": "ks"}` |

efaktura.sk does not publish the values of `tax_treatment` and `payment_method`, nor its list of languages. The
package checks only their form (see [docs/efaktura-api-notes.md](efaktura-api-notes.md)). Without a mapping
nothing is sent and the organisation's default applies. A mapping of the order source wins over the connection-wide
one; the most specific key wins over `*`.

aFina's manager does not check mapping values of this package yet. The package checks each value when it uses it,
and a broken one stops the order with `MAPPING_INVALID`. To find broken mappings first, and to copy mappings between
connections:

```
php artisan efaktura:mappings:check <connection>
php artisan efaktura:mappings:export <connection> [--domain=efaktura.vat_rate] > mappings.json
php artisan efaktura:mappings:import <connection> mappings.json [--dry-run]
```

An order in `en_US` uses `en-us`, then `en`, then `*`. Keys written another way (`en_US`, `sk-SK`, `rate:20.0`) are
refused with the form to use. The import checks the whole file first and writes nothing if one row is wrong, a
malformed `source` included; a row whose `source` is absent, `null` or empty is connection-wide. aFina cannot list a site's order sources, so a well-formed source is not checked against
them: the import warns about each source no mapping of the connection uses yet. Check it is the source your shop
sends, or those mappings never apply. It leaves mappings managed by config alone and reports them.
