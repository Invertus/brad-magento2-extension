# CLAUDE.md

This file provides guidance to Claude Code (claude.ai/code) when working with code in this repository.

## Project Overview

BradSearch Magento 2 Extension (`bradsearch/magento-extension`) - four independent Magento 2 modules that integrate BradSearch API with Magento's GraphQL layer. Installed into a Magento project at `app/code/BradSearch/` via Composer mapping.

## Modules

- **SearchGraphQl** - Core module. Intercepts Magento's `products` GraphQL resolver via plugin to route keyword searches through BradSearch API instead of ElasticSuite. Includes real-time product sync via cron that reads ElasticSuite's `catalogsearch_fulltext_cl` changelog table and notifies BradSearch via webhook.
- **ProductFeatures** - Extends GraphQL product type with additional attributes: `is_in_stock`, `allows_backorders`, `full_url`, `image_optimized`, and dynamic product features.
- **Autocomplete** - Configuration-only module exposing BradSearch autocomplete widget settings (script URL, public key, config JSON) via GraphQL StoreConfig.
- **Analytics** - Observes `checkout_submit_all_after` and queues the order-paid event in `bradsearch_order_outbox`; the `bradsearch_send_order_events` cron sends it every minute and retries failures. Also observes `customer_delete_before` (inside the delete transaction, while `sales_order.customer_id` still names the customer) and queues the customer with their order entity ids in `bradsearch_shopper_deletion_outbox` once per distinct sync webhook URL and token; the `bradsearch_send_shopper_deletions` cron posts `customer_id` with the order ids in requests of 100 (a retry or 429 resumes at the first request not yet accepted, kept in `chunks_sent`) to the webhook URL with `products-changed` replaced by `shopper-deletions`, whether product sync is on or off. Adds `Customer.bradsearch_customer_id` to GraphQL: the signed-in customer's own id (the order event's `customer_id`), null for guests, read from the GraphQL context only. Adds the `bradsearchVisitor(vid)` GraphQL mutation: it echoes a valid visitor ID (lowercase UUID v4) back as a 400-day `bradsearch_vid` cookie with the same attributes the storefront script uses (host-only, `Path=/`, `SameSite=Lax`, `Secure` on https, no `Expires`), and rejects `Sec-Fetch-Site: cross-site`.

## Commands

Tests run inside a Magento Docker container:

```bash
# All SearchGraphQl tests
vendor/bin/phpunit app/code/BradSearch/SearchGraphQl/Test/Unit/

# Single test class
vendor/bin/phpunit app/code/BradSearch/SearchGraphQl/Test/Unit/Plugin/CatalogGraphQl/Model/Resolver/ProductsTest.php

# ProductFeatures tests
vendor/bin/phpunit app/code/BradSearch/ProductFeatures/Test/Unit/
```

After modifying code:
```bash
bin/magento setup:di:compile        # After changing constructor dependencies or plugins
bin/magento setup:upgrade           # After changing db_schema.xml
bin/magento cache:clean config      # After changing schema.graphqls
```

Deployment: `./deploy-bradsearch.sh` (use `--dry-run` first, `--compile` for DI compilation).

## Architecture

**Request flow**: GraphQL `products` query → `Products` plugin checks if operation is `ProductSearch` and BradSearch is enabled → `ProductsProvider` calls `Client` → `ResponseMapper` transforms API response to Magento GraphQL format.

**Sync flow**: Cron runs every minute → reads `catalogsearch_fulltext_cl` changelog MAX version → compares with `bradsearch_sync_state` table → if behind, reads changed product IDs (plus `cataloginventory_stock_cl` from its own cursor `last_stock_version_id`, plus the bundle, grouped and configurable parents of every changed product from `catalog_product_relation`) → `ChangeFilter` keeps only the products whose indexed data changed (a hash per product and store view, compared with `bradsearch_product_state`) → sends them by webhook to the BradSearch backend. Hashes are stored only after a 2xx. If the filter fails, every changelog product is sent and their stored hashes are deleted. Each store view with sync on is hashed and sent on its own, so every store view a BradSearch application reads needs sync on.

**Key files in SearchGraphQl**:
- `Plugin/CatalogGraphQl/Model/Resolver/Products.php` - Main intercept point (decides BradSearch vs ElasticSuite)
- `Model/Api/Client.php` - HTTP client for BradSearch API
- `Model/Api/ResponseMapper.php` - API response → GraphQL format
- `Model/Sync/ChangelogReader.php` - Reads ElasticSuite changelog
- `Model/Sync/ChangeFilter.php` - Drops changelog products whose indexed data did not change (`ProductStateReader` reads the rows, `ProductStateHasher` hashes them)
- `Cron/SyncChangedProducts.php` - Sync orchestration
- `etc/di.xml` - 125-line DI config, virtual types for dedicated logger

**Logging**: All modules log to `var/log/bradsearch.log` via a dedicated virtual type logger configured in `di.xml`.

**Admin config**: Stores → Configuration → BradSearch (API URLs, tokens, enable/disable, sync webhook URL, autocomplete settings, analytics settings).

## Important Notes

- Modules have no inter-dependencies; each can be deployed independently
- PHP compatibility: see `require.php` in composer.json (PHP 8.5 needs Magento 2.4.9)
- Test files and `Test/` directories are excluded from deployment automatically
- The `bradsearch_sync_state`, `bradsearch_product_state`, `bradsearch_held_product`, `bradsearch_resend_product` and `bradsearch_stock_status` tables (SearchGraphQl) and the `bradsearch_order_outbox` and `bradsearch_shopper_deletion_outbox` tables (Analytics) are created via `db_schema.xml`
- A new attribute that the sync always reads (`BradProducts::COLLECTION_ATTRIBUTES`, `ProductDataLoader::WHITELIST_ATTRIBUTES`) must also go into `ChangeFilter`'s `attributeCodes` in `SearchGraphQl/etc/di.xml`; `ChangeFilterConfigTest` fails otherwise
- After installing the release that adds `bradsearch_product_state`, the first wave sends every changelog product once, because no hashes are stored yet
- The stored hash is the product at the push; BradSearch reads it later. `bradProducts` reads the store's sync cursor before any data, and after the whole GraphQL request (`FlushFetchRecords` plugin) marks in `bradsearch_resend_product` every fetched product with a changelog row after that cursor, and every fetched product held for Magento's index and not sent at the hold limit (the cursor moved past its changes, but no hash describes them). Named ids count even when not returned, a catalog page counts every id from the previous page's last product to its own last one. The next run sends marked products whatever their hash, so a change undone after BradSearch read it is not lost
- Stock: the stock item trigger writes `catalogsearch_fulltext_cl` only when it was built after Magento subscribed the search view to `cataloginventory_stock_item` (`setup:upgrade` rebuilds every trigger), so the sync also reads `cataloginventory_stock_cl`. A null `last_stock_version_id` starts at that changelog's end; a missing column (no `setup:upgrade` yet) logs an error and the search changelog still syncs. Some writers change `cataloginventory_stock_status` with no changelog row (a stock import that writes it directly while the stock item stays the same; the inventory modules' order consumer, which writes it from reservations), so `bradsearch_stock_status` keeps the default stock's status as the sync last saw it. Each run compares it with Magento's table (one join, about 0.2 s for 157k rows), holds the changed products in every store with sync on, then stores the statuses read; held products go through the filter and stay held until sent, and count as changed, so one already sent at the hold limit is sent again. An empty copy is filled without sending anything. The fetch check also reads the stock changelog, marks a fetched product whose stock status differs from that copy, and marks a fetched parent whose child has a row after the cursor
- Special price dates are hashed raw, plus whether the special price applies today (`isScopeDateInInterval` in the admin scope, as Magento's `SpecialPrice` does), so a special price that starts or ends is sent with the product's next changelog entry
- A filtered push carries `X-BradSearch-Changes-Only: 1`; the backend then does not drop the same ids a minute later as a duplicate. An unfiltered push (filter failed) sends `0`
- `bradProducts` reads categories from the scheduled category index (`catalog_category_product_index_store*`), catalog rule prices from `catalogrule_product_price` and the stock status from `cataloginventory_stock_status`. Magento's index cron job updates them after the sync job has run. So the sync holds a product while that view's changelog (`catalog_product_category_cl`; `catalogrule_product_cl` on websites with an active rule; `cataloginventory_stock_cl` only while `bradsearch_stock_status` is missing or its compare failed this run: the status compare finds a status written after the stock item, and a parent's status the stock index writes when it indexes a child, so with it nothing waits for the stock index; without it a parent also waits while a child has rows) has rows for it past `mview_state.version_id`. During a full reindex (`status` `suspended`) every product waits, because the hourly changelog cleanup may have deleted the rows of earlier changes, and so it does while an indexer of the view (or one sharing its index) is not `valid` in `indexer_state`: a failed reindex leaves the view idle with that version and the old tables live until the rebuild, see `IndexState`. Held products live in `bradsearch_held_product` and are sent once the index has caught up. A product held 15 minutes is sent anyway with a warning, marked `sent_at_limit` and kept held: until the index catches up only a new change or a resend mark sends it again, and once it has, it goes through the filter again, so the indexed data still reaches BradSearch. If the check or the table fails, nothing is held
