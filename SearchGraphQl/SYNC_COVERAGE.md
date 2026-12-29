# What detects a change to each field BradSearch receives

Every field brad-app's products query returns, where it comes from, and what notices a change to it.
`SyncCoverageTest` fails when the query or the module's GraphQL schema has a field that is not listed here.

- **hash** - the product hash (`ProductStateReader`, `ProductStateHasher`). Real-time sync within a minute when the
  row reaches a changelog, the nightly check otherwise.
- **names** - the nightly check's fingerprint per category, option or attribute (`RelatedDataReader::names`).
- **rows** - the nightly check's fingerprint of the product's other rows (`RelatedDataReader::productRows`).
- **settings** - the nightly check's store-wide settings (`StoreWideSettings`). A change sends the whole store view.
  Of the tax tables only the rates the store view calculates with count: for a guest at the default address and for
  the price's own tax at the shipping origin, per product tax class (`MagentoStoreSettings::taxRates`). Magento works
  them out, so every input of a rate counts: country, region, postcode, customer groups, rules, priorities. Of the
  currency rates only the one from the base to the store view's default currency counts: where that is another
  currency and the rates are imported daily, the whole store view is sent every night.
- **parents** - a child also sends its bundle, grouped and configurable parents when something they use changed: its
  price, special price and dates, tax class, catalog rule price, tier prices, bundle options, fixed product taxes,
  status, website, stock, type, or an attribute a price calculator names. Its name, texts, images, categories and URL
  do not reach a parent.
- **NOTHING** - no check sees it. Only a full sync does.

## Fields

| Field | Source | Detected by |
|---|---|---|
| `id` | `catalog_product_entity` | hash |
| `sku` | `catalog_product_entity` | hash |
| `name` | product EAV | hash |
| `full_url` | `url_key`; `url_rewrite`; base URLs, URL suffix, PWA URL | hash, rows, settings |
| `is_in_stock` | `cataloginventory_stock_status` (stock 1) | hash |
| `stock_status` | `cataloginventory_stock_status` (stock 1) | hash |
| `allows_backorders` | `cataloginventory_stock_item.backorders` | hash |
| `short_description.html` | product EAV; content of CMS blocks and widgets it includes | hash, NOTHING |
| `description.html` | product EAV; content of CMS blocks and widgets it includes | hash, NOTHING |
| `attributes.attribute_id` | `eav_attribute` | names |
| `attributes.code` | `eav_attribute` | names |
| `attributes.label` | `eav_attribute`, `eav_attribute_label` | names |
| `attributes.value` | product EAV; option labels; labels a custom source model or a translation gives; locale and currency format | hash, names, settings, NOTHING |
| `attributes.formatted` | as `attributes.value`, and `eav_attribute.mm_format` | hash, names, settings, NOTHING |
| `attributes.position` | `catalog_eav_attribute` | names |
| `attributes.is_searchable` | `catalog_eav_attribute` | names |
| `attributes.is_filterable` | `catalog_eav_attribute` | names |
| `attributes.is_visible` | `catalog_eav_attribute` | names |
| `attributes.unit` | parsed from `attributes.value` | hash, names |
| `attributes.numeric_value` | parsed from `attributes.value` | hash, names |
| `attributes.has_unit` | parsed from `attributes.value` | hash, names |
| `image_optimized` | `image` attribute; media base URL, placeholder | hash, settings |
| `calculated_price.minimum_price.regular_price` | price attributes, children, tax and currency settings, the price calculator's own settings | hash, rows, parents, settings |
| `calculated_price.minimum_price.final_price` | as above, and special price dates, catalog rule price of the day, tier prices, bundle options | hash, rows, parents, settings |
| `calculated_price.minimum_price.final_price_excl_tax` | as above | hash, rows, parents, settings |
| `calculated_price.maximum_price` | as `minimum_price`; not in brad-app's query | hash, rows, parents, settings |
| `categories.id` | `catalog_category_product_index_store*` | hash |
| `categories.name` | category EAV | names |
| `categories.url_path` | category EAV (Magento writes a renamed parent's path into its children's own rows) | names |
| `categories.level` | `catalog_category_entity` | names |
| `categories.path` | `catalog_category_entity` (ids, not names) | names |
| `sort_popularity` | `mm_popularity` attribute | hash |
| `sort_popularity_sales` | `mm_popularity` attribute | hash |

Whether a product is returned at all: status, visibility, website and existence are in the hash;
`cataloginventory/options/show_out_of_stock` is in the settings.

## Deletions

A product gone from the catalog is sent like a change. When more than 1% of a store view's products, and more than
500, are gone since the last check, those deletions are held and everything else is still sent. The same goes for
categories, options and attributes when more than half of a type, and more than 100, are gone. An admin sees a system
message; `bin/magento bradsearch:catalog-check:accept` sends them. A product that comes back is taken off the list.

BradSearch has its own limit for real-time deletions, 1% of the store and at least 500 in 24 hours. Above it BradSearch
accepts the push, and keeps the products in search until someone approves the deletion there. The extension counts such
a deletion as sent and does not send it again: BradSearch keeps its own list of them. So after `accept` many deletions
can need a second approval in BradSearch.

## What no check sees

- The content of a CMS block or widget included in a description.
- Option labels that come from code or a translation file (a custom source model, "Yes"/"No").
- Code: a new version of this module, of a price calculator, or a plugin on the product collection.
- Non-default stocks of Magento's multi-source inventory. bradProducts does not return them either.
- A direct edit of `eav_entity_attribute` (an attribute taken out of an attribute set). Magento itself deletes the
  products' values then, which the hash sees.
- The tax of customers in other groups than the guest and the default one, in other currencies than the store view's
  default, or at another address. BradSearch is sent one price per store view.
- A setting of a third-party module or a price calculator that no `StoreWideSettingsProviderInterface` names.
- `bradFeatures` (the attribute definitions behind the index's field mapping). It is not part of a product, and a
  products push does not refresh it.

A full sync covers these. Run one after a deployment.

A change seen only by the nightly check reaches BradSearch up to a day late. One that BradSearch reads and that is
undone before the next check is seen too: where the check sends, what a product shows (its hash, rows and names, and the
settings) is compared before a page is built and again after it. Not seen is only what is made and undone while a single
page is being built, and what is made and undone without BradSearch reading the product in between, which leaves
BradSearch right. Where the check only reports, or is off, this comparison is not made.

The check runs at 01:30 in Magento's default timezone. A website whose own timezone is more than 1 h 30 behind it is
still on the day before then, so a catalog rule price that starts or ends that day reaches BradSearch with the next
night's check.

A real-time push is done once BradSearch has accepted it. Unlike the nightly check, real-time sync does not notice when
BradSearch then fails to read the products. From extension 2.4.0 BradSearch must run its release with durable live sync
(BRD-1580), which keeps an accepted push until its products are in search; BradSearch releases it first. With an older
BradSearch such a product stays missing until it changes again or a full sync runs: it was recorded as sent, so the
nightly check does not see it either.
