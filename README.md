# BradSearch Magento 2 Extension

[![License: Apache-2.0](https://img.shields.io/badge/License-Apache%202.0-blue.svg)](https://opensource.org/licenses/Apache-2.0)

Magento 2 modules for integrating BradSearch with your store's GraphQL layer.

## Requirements

- Magento 2.4.x
- PHP 7.4, 8.1, 8.2, 8.3, 8.4, or 8.5 (PHP 8.5 needs Magento 2.4.9)
- Composer 2.x
- From 2.4.0: the BradSearch release with durable live sync (BRD-1580). BradSearch releases it before this extension.
  With an older BradSearch, a change BradSearch accepted but then failed to put in search stays missing until the
  product changes again or a full sync runs: the extension records it as sent once BradSearch accepts it, so neither
  live sync nor the nightly check sends it again. An older BradSearch also takes only 10 pushes a minute from a store,
  so pushes are refused more often and products reach search later; none of them are lost.

### Release order

1. BradSearch with durable live sync.
2. This extension, tagged 2.4.0. No other change may take the 2.4.0 tag.
3. The Verkter price adapter, together with the extension or after it, never before. It requires
   `bradsearch/magento-extension` ^2.4.

## Installation

```bash
composer require bradsearch/magento-extension:^2.4
bin/magento module:enable BradSearch_Analytics BradSearch_Autocomplete BradSearch_ProductFeatures BradSearch_SearchGraphQl
bin/magento setup:upgrade
bin/magento setup:di:compile
bin/magento cache:clean
```

## Configuration

**Stores → Configuration → BradSearch** in Magento Admin.

To connect a store view, open **Search Settings → Private Endpoint (BradSearch Sync)**, paste the **Private API Key** from
the BradSearch dashboard, set **Enable Private Endpoint** to Yes and save. The key can differ between store views.

The top of the page then shows whether BradSearch knows the key. It is checked each time the page opens, so also after
every save, with one request per different key in the chosen scope. The server needs outgoing HTTPS access to
`dashboard.bradsearch.com`. When BradSearch does not answer within 5 seconds the page says so; saving never depends on it.

A test shop that uses another BradSearch server needs its address in the `core_config_data` table, path
`bradsearch_search/general/dashboard_url`, and then `bin/magento cache:flush`. There is no field for it in the admin.

Turn live sync on in every store view your BradSearch application reads. Each store view
sends only the products whose data changed in that store view, so a change seen only in a
store view with live sync off is not sent.

Set the **Stock** indexer to "Update by Schedule" (`bin/magento indexer:set-mode schedule
cataloginventory_stock`). Live sync reads its changelog to send stock changes. It also compares
each product's stock status with the one it last saw, which finds changes that leave no
changelog row (imports that write the status directly, orders).

### Nightly catalog check

Live sync reads Magento's changelogs, so it misses a direct database edit, a renamed category or a changed tax rate.
The nightly check compares the whole catalog with what BradSearch was sent. It is off by default and set per store
view under **Real-time Sync Configuration → Nightly Catalog Check**:

1. Run `bin/magento bradsearch:catalog-check:baseline` and then a full sync in BradSearch. The baseline records the
   catalog as already sent, so changes made before it reach BradSearch only with that full sync. It also removes the
   products that were still waiting to be sent. Run both again when the admin message asks for it, as after adding or
   removing a price calculator module.
2. Set **Report only**. The products each check finds are listed in `var/log/bradsearch_catalog_check.csv`, the counts
   in `var/log/bradsearch.log`. Nothing is sent. Without the baseline the first reports list products BradSearch
   already has.
3. Ask BradSearch to move the full sync of every BradSearch store on this Magento from nightly to weekly. The check
   sends nothing while any of them runs, so long nightly full syncs would leave it almost no time. Keep the weekly one:
   some changes only a full sync sees.
4. Once the reports look right, set **Send changed products**. Until the baseline has finished nothing is sent, and an
   admin system message says so.

The check has its own cron group, `bradsearch_catalog_check`. Where cron runs named groups
(`bin/magento cron:run --group=...`) instead of all of them, add that group, or the check never runs.

The check sends 100 products at a time and waits until BradSearch has read them in every store view that sends, and it
waits while a full sync of any store on the same Magento runs. What BradSearch has not read after 30 minutes is sent
again later, and the store view rests first: 10 minutes, then longer each time, up to 6 hours.
`var/log/bradsearch.log` names the store view. When that repeats, check that your BradSearch application has this store
view, or switch its check off.

BradSearch takes a limited number of pushes a minute from a store. The check pushes to a store at most every 12 seconds,
leaving the rest to real-time sync. When BradSearch still refuses one of the check's pushes for coming too often (HTTP
429), the check waits as long as BradSearch's `Retry-After` says, at most 10 minutes, and then sends the batch again;
its products stay in the check's queue meanwhile, real-time sync does not send them. A refused real-time push is sent
again by real-time sync's next run, as after any failure.

When very many products, categories or options are gone at once, the check holds those deletions back and shows an admin
message: more than 1% of a store view's products and more than 500 (BradSearch's own limit for deletions in 24 hours),
or more than half of the categories, options or attributes and more than 100. If they really were deleted, run
`bin/magento bradsearch:catalog-check:accept`. It shows how many each store view holds and asks first; `--yes` or
`--no-interaction` skips the question.

A changed store-wide setting, such as a tax rate, sends the whole store view. A daily currency rate import therefore
sends every store view whose default currency is not the base currency, all of its products, every night.
[`SearchGraphQl/SYNC_COVERAGE.md`](SearchGraphQl/SYNC_COVERAGE.md) lists what the check does and does not see.

## Extending

- **Custom price logic for the `bradProducts` sync?** Implement
  `BradSearch\SearchGraphQl\Api\PriceCalculatorInterface` in a bridge
  module inside your project. See
  [`SearchGraphQl/PRICE_CALCULATOR.md`](SearchGraphQl/PRICE_CALCULATOR.md)
  for the full walkthrough.

## Updating

```bash
composer update bradsearch/magento-extension
bin/magento setup:upgrade
bin/magento setup:di:compile
bin/magento cache:clean
```

## Uninstalling

```bash
bin/magento module:disable BradSearch_Analytics BradSearch_Autocomplete BradSearch_ProductFeatures BradSearch_SearchGraphQl
bin/magento setup:upgrade
composer remove bradsearch/magento-extension
```

## Development

```bash
composer install              # installs captainhook pre-commit + pre-push hooks
composer phpcbf               # auto-fix Magento2 coding standard
composer phpcs                # Magento2 coding standard check
composer phpstan              # static analysis at level 6
composer psalm                # static analysis at error level 4
composer test                 # phpunit unit tests
composer check                # all of the above
```

Pre-commit hooks run `phpcbf` + `phpcs` + `phpstan` on staged PHP files.
Pre-push runs `psalm` + full test suite.

## License

Apache License 2.0 - see [LICENSE](LICENSE).
