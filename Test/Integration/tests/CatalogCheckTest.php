<?php
/**
 * Copyright (c) BradSearch. All rights reserved.
 */
declare(strict_types=1);

namespace BradSearch\Test\Integration;

/**
 * The nightly catalog check finds changes no changelog has, and its send job pushes them in small batches.
 */
class CatalogCheckTest extends IntegrationTestCase
{
    private const WEBHOOK_PATH = '/webhook/products';
    private const GROUP = 'bradsearch_catalog_check';

    protected function setUp(): void
    {
        $this->cleanUp();
        $this->resetBradSearch();
        $this->answer(200);
        $this->db()->exec('DELETE FROM bradsearch_catalog_check_queue');
        $this->db()->exec('DELETE FROM bradsearch_resend_product');
        $this->db()->exec('DELETE FROM bradsearch_held_product');
        $this->db()->exec("DELETE FROM flag WHERE flag_code LIKE 'bradsearch%'");
        $this->db()->exec('DELETE FROM bradsearch_related_fingerprint');
        $this->setMode('send');
        $this->runCli('bradsearch:catalog-check:baseline');
        // What the last test left for Magento's indexes would keep the sync waiting.
        $this->runCronJob('index', 'indexer_update_all_views');
        $this->runCronJob('default', 'bradsearch_sync_changed_products');
        $this->clearBradSearchJournal();
    }

    protected function tearDown(): void
    {
        $this->setMode('off');
        $this->cleanUp();
    }

    /**
     * Before a test too: one that was killed leaves its data in a stack that is used again
     */
    private function cleanUp(): void
    {
        $this->db()->exec("DELETE FROM tax_calculation WHERE tax_calculation_rule_id IN
            (SELECT tax_calculation_rule_id FROM tax_calculation_rule WHERE code LIKE 'catalog-check-test%')");
        $this->db()->exec("DELETE FROM tax_calculation_rule WHERE code LIKE 'catalog-check-test%'");
        $this->db()->exec("DELETE FROM tax_calculation_rate WHERE code LIKE 'catalog-check-test%'");
        $this->db()->exec("DELETE FROM directory_currency_rate WHERE currency_from = 'JPY'");
        $this->db()->exec("DELETE FROM catalog_product_entity WHERE sku LIKE 'CHECK-%'");
        $this->db()->exec('DELETE FROM catalog_product_relation');
        $this->db()->exec("UPDATE catalog_product_entity_varchar SET value = 'Brad Integration Beta' WHERE value LIKE 'Name %'");
        $this->db()->exec("DELETE FROM catalog_category_entity WHERE path = 'check'");
        $this->db()->exec('DELETE FROM catalog_product_entity_tier_price');
        $this->db()->exec("DELETE FROM url_rewrite WHERE request_path IN ('check-old', 'check-other')");
        // Tests prefix a product's URL; left there, every run of the suite made it longer until it no longer fit
        $this->db()->exec("UPDATE url_rewrite SET request_path = REGEXP_REPLACE(request_path, '^((check|crash)-)+', '')
            WHERE entity_type = 'product' AND request_path REGEXP '^(check|crash)-'");
        $this->db()->exec("UPDATE eav_attribute SET frontend_input = 'text' WHERE attribute_code = 'meta_title'");
        $this->db()->exec("DELETE FROM catalog_category_entity_varchar WHERE value LIKE 'check-category%'");
        $this->db()->exec("UPDATE catalog_category_entity_varchar SET value = REPLACE(value, ' check-new', '')
            WHERE value LIKE '% check-new'");
        $this->db()->exec("DELETE FROM core_config_data WHERE path = 'catalog/seo/product_url_suffix' AND value IN ('.a', '.b')");
        $this->db()->exec("DELETE FROM eav_attribute_option WHERE option_id IN
            (SELECT option_id FROM eav_attribute_option_value WHERE value LIKE 'check-%')");
    }

    public function testAnUnchangedCatalogSendsNothing(): void
    {
        $this->checkAndSend();

        $this->assertSame([], $this->pushedIds());
    }

    public function testAChangeWithNoChangelogRowIsSentOnce(): void
    {
        $this->changeNameWithoutTriggers('BRAD-IT-BETA');

        $this->runCronJob('default', 'bradsearch_sync_changed_products');
        $this->assertSame([], $this->pushedIds(), 'Real-time sync must not see this change');

        $this->checkAndSend();
        $this->assertSame([[$this->productId('BRAD-IT-BETA')]], $this->pushedIds());

        $this->openGate();
        $this->checkAndSend();
        $this->assertCount(1, $this->pushedIds());
    }

    public function testTheNextBatchWaitsUntilBradSearchHasReadTheLastOne(): void
    {
        $id = $this->productId('BRAD-IT-BETA');
        $this->changeNameWithoutTriggers('BRAD-IT-BETA');
        $this->checkAndSend();
        $this->assertFalse($this->flag('bradsearch_catalog_check_read_1'));

        $response = $this->graphQl(
            "{ bradProducts(filter: {entity_id: {in: [\"$id\"]}}, pageSize: 300) { items { id } } }",
            [],
            ['X-BradSearch-Api-Key' => self::PRIVATE_API_KEY]
        );
        $this->assertNoGraphQlErrors($response);

        $this->assertNotNull(json_decode((string)$this->flag('bradsearch_catalog_check_read_1'), true)['read_at']);
    }

    /**
     * BradSearch accepted the push and then did not read it: without this its products would never be sent again.
     */
    public function testABatchThatIsNeverReadIsSentAgainAfterARest(): void
    {
        $id = $this->productId('BRAD-IT-BETA');
        $send = function (): void {
            $this->runCronJob(self::GROUP, 'bradsearch_send_checked_products');
        };
        $this->changeNameWithoutTriggers('BRAD-IT-BETA');
        $this->checkAndSend();
        $this->assertSame([[$id]], $this->pushedIds());
        $this->assertSame([], $this->queuedIds());

        $this->changeFlag('bradsearch_catalog_check_batch', static function (array $batch): array {
            return ['sent_at' => $batch['sent_at'] - 1800] + $batch;
        });
        $send();
        $this->assertSame([[$id]], $this->pushedIds(), 'It rests first');
        $this->assertSame([(string)$id], $this->queuedIds());

        $this->changeFlag('bradsearch_catalog_check_order', static function (array $order): array {
            $order['failed'][1]['until'] = 0;
            return $order;
        });
        $send();
        $this->assertSame([[$id], [$id]], $this->pushedIds());

        $this->readAsBradSearch($id);
        sleep(2);
        $send();
        $this->assertSame([[$id], [$id]], $this->pushedIds());
        $this->assertSame([], $this->queuedIds());
        $this->assertArrayNotHasKey(
            1,
            json_decode((string)$this->flag('bradsearch_catalog_check_order'), true)['failed']
        );
    }

    public function testADeletedProductIsSentOnce(): void
    {
        $this->db()->exec("INSERT INTO catalog_product_entity (attribute_set_id, type_id, sku) VALUES (4, 'simple', 'CHECK-GONE')");
        $id = $this->productId('CHECK-GONE');
        $this->runCli('bradsearch:catalog-check:baseline');
        $this->withoutTriggers('catalog_product_entity', static function (\PDO $db) use ($id): void {
            $db->exec("DELETE FROM catalog_product_entity WHERE entity_id = $id");
        });

        $this->checkAndSend();
        $this->assertSame([[$id]], $this->pushedIds());

        $this->openGate();
        $this->checkAndSend();
        $this->assertCount(1, $this->pushedIds());
    }

    public function testReportModeSendsAndStoresNothing(): void
    {
        $this->setMode('report');
        $this->changeNameWithoutTriggers('BRAD-IT-BETA');
        $before = $this->storedState();

        $this->checkAndSend();

        $this->assertSame([], $this->pushedIds());
        $this->assertSame($before, $this->storedState());
        $this->assertSame('0', (string)$this->db()->query('SELECT COUNT(*) FROM bradsearch_catalog_check_queue')->fetchColumn());
        $this->assertSame(
            "store_id,reason,product_id\n1,different,{$this->productId('BRAD-IT-BETA')}\n",
            file_get_contents('/var/www/html/var/log/bradsearch_catalog_check.csv')
        );
        $log = array_slice(file('/var/www/html/var/log/bradsearch.log') ?: [], -1);
        $this->assertStringContainsString('"mode":"report"', $log[0]);
        $this->assertStringContainsString('"different":1', $log[0]);
    }

    public function testAStoreWideSettingChangeSendsEveryProductOnce(): void
    {
        $this->taxRate('US', 21);

        $this->checkAndSend();
        $this->assertSame([$this->catalog()], $this->pushedIds());

        $this->openGate();
        $this->checkAndSend();
        $this->assertCount(1, $this->pushedIds());
    }

    /**
     * Each of these sent the whole catalog before.
     */
    public function testATaxOrCurrencyRateTheStoreViewDoesNotUseSendsNothing(): void
    {
        $this->taxRate('LT', 21);
        $this->db()->exec("INSERT INTO directory_currency_rate VALUES ('JPY', 'THB', 0.23)");

        $this->checkAndSend();

        $this->assertSame([], $this->pushedIds());
    }

    /**
     * Settings that decide which tax rate is used, with a rate that then applies
     *
     * @return array<string, array{0: string, 1: string}> change SQL, undo SQL
     */
    public static function taxInputs(): array
    {
        $config = static function (string $path, string $value): array {
            return [
                "REPLACE INTO core_config_data (scope, scope_id, path, value) VALUES ('default', 0, '$path', '$value')",
                "DELETE FROM core_config_data WHERE path = '$path'",
            ];
        };

        return [
            'guest group tax class' => [
                'UPDATE customer_group SET tax_class_id = 2 WHERE customer_group_id = 0',
                'UPDATE customer_group SET tax_class_id = 3 WHERE customer_group_id = 0',
            ],
            'default customer group' => $config('customer/create_account/default_group', '0'),
            'shipping origin country' => $config('shipping/origin/country_id', 'LT'),
            'shipping origin postcode' => $config('shipping/origin/postcode', '11111'),
            'weee display in lists' => $config('tax/weee/display_list', '2'),
            'weee display' => $config('tax/weee/display', '2'),
            'weee tax' => $config('tax/weee/apply_vat', '1'),
        ];
    }

    /**
     * @dataProvider taxInputs
     */
    public function testEveryInputOfTheTaxSendsTheStoreView(string $change, string $undo): void
    {
        $this->taxRate('US', 10);
        $this->taxRate('US', 5, 'catalog-check-test-post', '11111');
        $this->taxRate('LT', 21, 'catalog-check-test-lt');
        // Guests and the default group pay different rates, so using the other group's shows.
        $this->db()->exec('UPDATE customer_group SET tax_class_id = 4 WHERE customer_group_id = 1');
        $this->db()->exec("INSERT IGNORE INTO tax_class VALUES (4, 'check', 'CUSTOMER')");
        $this->db()->exec("INSERT INTO tax_calculation (tax_calculation_rate_id, tax_calculation_rule_id,
                customer_tax_class_id, product_tax_class_id)
            SELECT tax_calculation_rate_id, tax_calculation_rule_id, 4, product_tax_class_id FROM tax_calculation
            WHERE tax_calculation_rate_id IN (SELECT tax_calculation_rate_id FROM tax_calculation_rate
                WHERE code <> 'catalog-check-test')");
        $this->runCli('cache:clean config');
        $this->runCli('bradsearch:catalog-check:baseline');
        $this->checkAndSend();
        $this->assertSame([], $this->pushedIds());

        try {
            $this->db()->exec($change);
            $this->runCli('cache:clean config');
            $this->checkAndSend();
            $this->assertSame([$this->catalog()], $this->pushedIds());
        } finally {
            $this->db()->exec($undo);
            $this->db()->exec('UPDATE customer_group SET tax_class_id = 3 WHERE customer_group_id = 1');
            $this->db()->exec("DELETE FROM tax_class WHERE class_name = 'check'");
            $this->runCli('cache:clean config');
        }
    }

    /**
     * Data a product shows from another table. Each is written with no changelog row for the product.
     *
     * @return array<string, array{0: string, 1: string}> setup SQL, change SQL; {id} is BRAD-IT-BETA
     */
    public static function relatedChanges(): array
    {
        $attribute = static function (string $code): string {
            return "(SELECT attribute_id FROM eav_attribute WHERE attribute_code = '$code' AND entity_type_id = 4)";
        };
        $categoryName = "(SELECT attribute_id FROM eav_attribute WHERE attribute_code = 'name' AND entity_type_id = 3)";
        // Not the root category: bradProducts does not show it, see testRenamingTheRootCategorySendsNothing
        $category = "SET @category = (SELECT entity_id FROM catalog_category_entity_varchar
            WHERE value = 'Contract Category' AND store_id = 0 LIMIT 1)";

        return [
            'category renamed' => [
                "$category;
                INSERT INTO catalog_category_product_index_store1 (category_id, product_id, position, is_parent, store_id,
                    visibility) VALUES (@category, {id}, 0, 1, 1, 4) ON DUPLICATE KEY UPDATE position = 0",
                "$category;
                UPDATE catalog_category_entity_varchar SET value = CONCAT(value, ' check-new')
                    WHERE entity_id = @category AND attribute_id = $categoryName",
            ],
            'category renamed in the store view' => [
                "$category;
                INSERT INTO catalog_category_product_index_store1 (category_id, product_id, position, is_parent, store_id,
                    visibility) VALUES (@category, {id}, 0, 1, 1, 4) ON DUPLICATE KEY UPDATE position = 0;
                REPLACE INTO catalog_category_entity_varchar (attribute_id, store_id, entity_id, value)
                    VALUES ($categoryName, 1, @category, 'check-category')",
                "UPDATE catalog_category_entity_varchar SET value = 'check-category renamed' WHERE value = 'check-category'",
            ],
            'option renamed' => [
                "INSERT INTO eav_attribute_option (attribute_id, sort_order) VALUES ({$attribute('manufacturer')}, 0);
                SET @option = LAST_INSERT_ID();
                INSERT INTO eav_attribute_option_value (option_id, store_id, value) VALUES (@option, 0, 'check-brand');
                REPLACE INTO catalog_product_entity_int (attribute_id, store_id, entity_id, value)
                    VALUES ({$attribute('manufacturer')}, 0, {id}, @option)",
                "UPDATE eav_attribute_option_value SET value = 'check-brand renamed' WHERE value = 'check-brand'",
            ],
            'option renamed in the store view' => [
                "INSERT INTO eav_attribute_option (attribute_id, sort_order) VALUES ({$attribute('manufacturer')}, 0);
                SET @option = LAST_INSERT_ID();
                INSERT INTO eav_attribute_option_value (option_id, store_id, value) VALUES (@option, 0, 'check-all'),
                    (@option, 1, 'check-view');
                REPLACE INTO catalog_product_entity_int (attribute_id, store_id, entity_id, value)
                    VALUES ({$attribute('manufacturer')}, 0, {id}, @option)",
                "UPDATE eav_attribute_option_value SET value = 'check-view renamed' WHERE value = 'check-view'",
            ],
            'multiselect option renamed' => [
                "UPDATE eav_attribute SET frontend_input = 'multiselect' WHERE attribute_id = {$attribute('meta_title')};
                INSERT INTO eav_attribute_option (attribute_id, sort_order) VALUES ({$attribute('meta_title')}, 0);
                SET @option = LAST_INSERT_ID();
                INSERT INTO eav_attribute_option_value (option_id, store_id, value) VALUES (@option, 0, 'check-multi');
                REPLACE INTO catalog_product_entity_varchar (attribute_id, store_id, entity_id, value)
                    VALUES ({$attribute('meta_title')}, 0, {id}, CONCAT('999999,', @option))",
                "UPDATE eav_attribute_option_value SET value = 'check-multi renamed' WHERE value = 'check-multi'",
            ],
            'option deleted' => [
                "INSERT INTO eav_attribute_option (attribute_id, sort_order) VALUES ({$attribute('manufacturer')}, 99);
                SET @option = LAST_INSERT_ID();
                INSERT INTO eav_attribute_option_value (option_id, store_id, value) VALUES (@option, 0, 'check-gone');
                REPLACE INTO catalog_product_entity_int (attribute_id, store_id, entity_id, value)
                    VALUES ({$attribute('manufacturer')}, 0, {id}, @option)",
                'DELETE FROM eav_attribute_option WHERE sort_order = 99',
            ],
            'attribute renamed' => [
                "REPLACE INTO catalog_product_entity_int (attribute_id, store_id, entity_id, value)
                    VALUES ({$attribute('manufacturer')}, 0, {id}, 1)",
                "UPDATE eav_attribute SET frontend_label = CONCAT(frontend_label, 'x')
                    WHERE attribute_code = 'manufacturer' AND entity_type_id = 4",
            ],
            'URL rewrite changed' => [
                'SELECT 1',
                "UPDATE url_rewrite SET request_path = CONCAT('check-', request_path)
                    WHERE entity_type = 'product' AND entity_id = {id} AND store_id = 1",
            ],
            'tier price added' => [
                'DELETE FROM catalog_product_entity_tier_price WHERE entity_id = {id}',
                'INSERT INTO catalog_product_entity_tier_price (entity_id, all_groups, customer_group_id, qty, value,
                    website_id) VALUES ({id}, 1, 0, 1, 5, 0)',
            ],
        ];
    }

    /**
     * @dataProvider relatedChanges
     */
    public function testDataFromAnotherTableIsSentOnce(string $setup, string $change): void
    {
        $id = $this->productId('BRAD-IT-BETA');
        $this->execAll(str_replace('{id}', (string)$id, $setup));
        $this->runCli('bradsearch:catalog-check:baseline');
        $this->checkAndSend();
        $this->assertSame([], $this->pushedIds());

        $this->execAll(str_replace('{id}', (string)$id, $change));
        $this->checkAndSend();
        $this->assertCount(1, $this->pushedIds());
        $this->assertContains($id, $this->pushedIds()[0]);

        $this->openGate();
        $this->checkAndSend();
        $this->assertCount(1, $this->pushedIds());
    }

    /**
     * Every product is in the root category's index rows, but bradProducts leaves the root out (CatalogGraphQl
     * ProductCategories)
     */
    public function testRenamingTheRootCategorySendsNothing(): void
    {
        $root = (int)$this->db()->query('SELECT g.root_category_id FROM store s
            JOIN store_group g ON g.group_id = s.group_id WHERE s.store_id = 1')->fetchColumn();
        $this->assertGreaterThan(0, (int)$this->db()->query(
            "SELECT COUNT(*) FROM catalog_category_product_index_store1 WHERE category_id = $root"
        )->fetchColumn());
        $this->runCli('bradsearch:catalog-check:baseline');
        $this->checkAndSend();
        $this->assertSame([], $this->pushedIds());

        $this->execAll("UPDATE catalog_category_entity_varchar SET value = CONCAT(value, ' check-new') WHERE entity_id = $root
            AND attribute_id = (SELECT attribute_id FROM eav_attribute WHERE attribute_code = 'name' AND entity_type_id = 3)");
        $this->checkAndSend();

        $this->assertSame([], $this->pushedIds());
    }

    /**
     * Found end to end: visibility, status and the tax class are numbers that are often an option's id, too. A rename
     * of one option used by 20 products sent 3,443 of 3,463 per store view.
     */
    public function testRenamingAnOptionSendsOnlyTheProductsThatShowIt(): void
    {
        $beta = $this->productId('BRAD-IT-BETA');
        $visibility = (int)$this->db()->query(
            "SELECT value FROM catalog_product_entity_int WHERE store_id = 0 AND entity_id = {$this->productId('BRAD-IT-ALPHA')}
             AND attribute_id = (SELECT attribute_id FROM eav_attribute WHERE attribute_code = 'visibility' AND entity_type_id = 4)"
        )->fetchColumn();
        $manufacturer = "(SELECT attribute_id FROM eav_attribute WHERE attribute_code = 'manufacturer' AND entity_type_id = 4)";
        $this->execAll("DELETE FROM eav_attribute_option WHERE option_id = $visibility;
            INSERT INTO eav_attribute_option (option_id, attribute_id, sort_order) VALUES ($visibility, $manufacturer, 0);
            INSERT INTO eav_attribute_option_value (option_id, store_id, value) VALUES ($visibility, 0, 'check-same-id');
            REPLACE INTO catalog_product_entity_int (attribute_id, store_id, entity_id, value)
                VALUES ($manufacturer, 0, $beta, $visibility)");
        $this->runCli('bradsearch:catalog-check:baseline');
        $this->checkAndSend();
        $this->assertSame([], $this->pushedIds());

        $this->execAll("UPDATE eav_attribute_option_value SET value = 'check-same-id renamed' WHERE value = 'check-same-id'");
        $this->checkAndSend();

        $this->assertSame([[$beta]], $this->pushedIds());
    }

    public function testARedirectOrAnotherStoreViewsUrlSendsNothing(): void
    {
        $id = $this->productId('BRAD-IT-BETA');
        $this->db()->exec("INSERT INTO url_rewrite (entity_type, entity_id, request_path, target_path, redirect_type, store_id)
            VALUES ('product', $id, 'check-old', 'check-new', 301, 1), ('product', $id, 'check-other', 'check', 0, 99)");

        $this->checkAndSend();

        $this->assertSame([], $this->pushedIds());
    }

    public function testTheFirstCheckWithNothingStoredSendsProductsButOnlyRemembersNames(): void
    {
        $this->db()->exec('DELETE FROM bradsearch_related_fingerprint');
        $this->db()->exec("DELETE FROM flag WHERE flag_code LIKE 'bradsearch%'
            AND flag_code NOT LIKE 'bradsearch\\_catalog\\_check\\_baseline%'");
        $id = $this->productId('BRAD-IT-BETA');
        $this->db()->exec("DELETE FROM bradsearch_product_state WHERE product_id = $id");

        $this->checkAndSend();

        $this->assertSame([[$id]], $this->pushedIds());
        $this->assertNotSame('0', (string)$this->db()->query('SELECT COUNT(*) FROM bradsearch_related_fingerprint')->fetchColumn());
    }

    /**
     * The run stops after it has queued the product and before the new fingerprint is saved
     */
    public function testARunThatStopsBeforeTheFingerprintIsSavedFindsTheChangeAgain(): void
    {
        $id = $this->productId('BRAD-IT-BETA');
        $this->db()->exec("UPDATE url_rewrite SET request_path = CONCAT('crash-', request_path)
            WHERE entity_type = 'product' AND entity_id = $id AND store_id = 1");
        $this->db()->exec("CREATE TRIGGER check_crash BEFORE INSERT ON bradsearch_related_fingerprint
            FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'crash'");
        try {
            $this->runCronJob(self::GROUP, 'bradsearch_check_catalog');
        } finally {
            $this->db()->exec('DROP TRIGGER check_crash');
        }
        $this->assertSame([(string)$id], $this->queuedIds());
        $this->db()->exec('DELETE FROM bradsearch_catalog_check_queue');

        $this->checkAndSend();

        $this->assertSame([[$id]], $this->pushedIds());
    }

    public function testARefusedPushIsSentAgain(): void
    {
        $id = $this->productId('BRAD-IT-BETA');
        $this->changeNameWithoutTriggers('BRAD-IT-BETA');
        $this->resetBradSearch();
        $this->answer(503);
        $this->checkAndSend();
        $this->assertSame([(string)$id], $this->queuedIds());
        $this->assertStringStartsWith('sending:', $this->storedHash($id));

        $this->resetBradSearch();
        $this->answer(200);
        $this->openGate();
        $this->runCronJob(self::GROUP, 'bradsearch_send_checked_products');

        $this->assertSame([[$id]], $this->pushedIds());
        $this->assertSame([], $this->queuedIds());
    }

    /**
     * BradSearch limits how often a store is told of changes. It says when to come back; the generic rest after a
     * failure is ten minutes. The next push waits 12 seconds as well, so the catalog check leaves BradSearch's
     * limit to real-time pushes.
     */
    public function testAPushRefusedForComingTooOftenIsSentWhenBradSearchSays(): void
    {
        $id = $this->productId('BRAD-IT-BETA');
        $this->changeNameWithoutTriggers('BRAD-IT-BETA');
        $this->resetBradSearch();
        $this->answer(429, 0, ['Retry-After' => '2']);
        $this->checkAndSend();
        $this->assertSame([(string)$id], $this->queuedIds());
        $order = json_decode((string)$this->flag('bradsearch_catalog_check_order'), true);
        $this->assertSame([0], array_column($order['failed'], 'times'), 'not counted as a failure');

        sleep(3);
        $this->resetBradSearch();
        $this->answer(200);
        $start = time();
        $this->runCronJob(self::GROUP, 'bradsearch_send_checked_products');

        $this->assertSame([[$id]], $this->pushedIds());
        $this->assertSame([], $this->queuedIds());
        $this->assertGreaterThanOrEqual(12 - 4, time() - $start, '12 seconds after the refused push');
    }

    public function testAProductChangedAgainAfterThePushIsSentAgain(): void
    {
        $id = $this->productId('BRAD-IT-BETA');
        $this->changeNameWithoutTriggers('BRAD-IT-BETA');
        $this->checkAndSend();
        $this->changeNameWithoutTriggers('BRAD-IT-BETA');

        $this->openGate();
        $this->checkAndSend();

        $this->assertSame([[$id], [$id]], $this->pushedIds());
    }

    /**
     * FetchRecorder forgets the hash of a product that could not be built
     */
    public function testAProductThatCouldNotBeBuiltIsSentAgainTheNextNight(): void
    {
        $id = $this->productId('BRAD-IT-BETA');
        $this->changeNameWithoutTriggers('BRAD-IT-BETA');
        $this->checkAndSend();
        $this->forget($id);

        $this->openGate();
        $this->checkAndSend();

        $this->assertSame([[$id], [$id]], $this->pushedIds());
    }

    public function testAProductRealTimeSyncSendsInBetweenIsNotSentTwice(): void
    {
        $id = $this->productId('BRAD-IT-BETA');
        $this->runCronJob('default', 'bradsearch_sync_changed_products');
        $this->db()->exec("UPDATE catalog_product_entity_varchar SET value = CONCAT(value, ' " . uniqid() . "')
            WHERE entity_id = $id AND store_id = 0 AND attribute_id = (SELECT attribute_id FROM eav_attribute
                WHERE attribute_code = 'name' AND entity_type_id = 4)");
        $this->runCronJob(self::GROUP, 'bradsearch_check_catalog');
        $this->assertSame([(string)$id], $this->queuedIds());
        $this->runCronJob('default', 'bradsearch_sync_changed_products');
        $this->runCronJob(self::GROUP, 'bradsearch_send_checked_products');

        $this->assertSame([[$id]], $this->pushedIds());
        $this->assertSame([], $this->queuedIds());
    }

    public function testDisabledRemovedFromTheWebsiteAndRecreatedProductsAreSentEachTime(): void
    {
        $this->db()->exec("INSERT INTO catalog_product_entity (attribute_set_id, type_id, sku) VALUES (4, 'simple', 'CHECK-STEPS')");
        $id = $this->productId('CHECK-STEPS');
        $status = '(SELECT attribute_id FROM eav_attribute WHERE attribute_code = "status" AND entity_type_id = 4)';
        $create = "INSERT INTO catalog_product_entity (entity_id, attribute_set_id, type_id, sku)
            VALUES ($id, 4, 'simple', 'CHECK-STEPS')";
        $this->execAll("INSERT INTO catalog_product_entity_int (attribute_id, store_id, entity_id, value)
            VALUES ($status, 0, $id, 1); INSERT INTO catalog_product_website VALUES ($id, 1)");
        $this->runCli('bradsearch:catalog-check:baseline');

        $steps = [
            "UPDATE catalog_product_entity_int SET value = 2 WHERE entity_id = $id AND attribute_id = $status",
            "UPDATE catalog_product_entity_int SET value = 1 WHERE entity_id = $id AND attribute_id = $status",
            "DELETE FROM catalog_product_website WHERE product_id = $id",
            "DELETE FROM catalog_product_entity WHERE entity_id = $id",
            $create,
        ];
        foreach ($steps as $n => $step) {
            $this->db()->exec($step);
            $this->openGate();
            $this->checkAndSend();
            $this->assertSame(array_fill(0, $n + 1, [$id]), $this->pushedIds(), $step);
        }
        $this->db()->exec("DELETE FROM catalog_product_entity WHERE entity_id = $id");
    }

    public function testADatabaseErrorSendsNothingAndTheNextCheckFindsTheChange(): void
    {
        $this->changeNameWithoutTriggers('BRAD-IT-BETA');
        $this->db()->exec('RENAME TABLE catalog_product_entity_varchar TO check_hidden');
        try {
            $this->checkAndSend();
        } finally {
            $this->db()->exec('RENAME TABLE check_hidden TO catalog_product_entity_varchar');
        }
        $this->assertSame([], $this->pushedIds());

        $this->checkAndSend();
        $this->assertSame([[$this->productId('BRAD-IT-BETA')]], $this->pushedIds());
    }

    /**
     * The check queued the child for something else; then it changed, and real-time sync found the new
     * hash already stored and told nobody about the parent.
     */
    public function testTheParentOfAChildThatIsSentFromTheQueueIsSentToo(): void
    {
        $child = $this->productId('BRAD-IT-BETA');
        $parent = $this->productId('BRAD-IT-ALPHA');
        $this->db()->exec("INSERT INTO catalog_product_relation VALUES ($parent, $child)");
        // A name does not reach the parent.
        $this->queue($child);
        $this->rename($child, 201);
        $this->runCronJob(self::GROUP, 'bradsearch_send_checked_products');
        $this->openGate();
        $this->runCronJob(self::GROUP, 'bradsearch_send_checked_products');
        $this->assertSame([[$child]], $this->pushedIds());

        $this->clearBradSearchJournal();
        $this->queue($child);
        $this->setStatusWithoutTriggers($child, 2);
        try {
            $this->runCronJob(self::GROUP, 'bradsearch_send_checked_products');
            $this->runCronJob('default', 'bradsearch_sync_changed_products');
            $this->openGate();
            $this->runCronJob(self::GROUP, 'bradsearch_send_checked_products');
        } finally {
            $this->setStatusWithoutTriggers($child, 1);
        }

        $this->assertSame([[$child], [$parent]], $this->pushedIds());
    }

    /**
     * The check's push of name 101 is still open while real-time sync sends 102: the older hash must not win,
     * or the change back to 101 is taken for already sent.
     */
    public function testAChangeBackAfterBothJobsSentTheProductAtOnceIsSent(): void
    {
        $id = $this->productId('BRAD-IT-BETA');
        $this->rename($id, 101);
        $this->queue($id);
        $this->whileAPushIsOpen(function () use ($id): void {
            $this->answer(200);
            $this->rename($id, 102);
            $this->runCronJob('default', 'bradsearch_sync_changed_products');
        });
        $this->assertSame([[$id], [$id]], $this->pushedIds());

        $this->rename($id, 101);
        $this->runCronJob('default', 'bradsearch_sync_changed_products');

        $this->assertSame([[$id], [$id], [$id]], $this->pushedIds());
    }

    /**
     * Disabled by a direct database edit, read as gone by BradSearch, then enabled again the same way: its hash is
     * the stored one, though BradSearch no longer has it.
     */
    public function testADirectEditReadByBradSearchAndUndoneBeforeTheNextCheckIsSent(): void
    {
        $id = $this->productId('BRAD-IT-BETA');
        $this->setStatusWithoutTriggers($id, 2);
        $this->readAsBradSearch($id);
        $this->setStatusWithoutTriggers($id, 1);

        $this->checkAndSend();

        $this->assertSame([[$id]], $this->pushedIds());
    }

    /**
     * @return array<string, array{0: string, 1: string, 2: string}> setup, change and undo SQL; {id} is BRAD-IT-BETA
     */
    public static function undoneChanges(): array
    {
        [$category, $rename] = self::relatedChanges()['category renamed in the store view'];
        [$option, $renameOption] = self::relatedChanges()['option renamed'];
        [$noTierPrice, $tierPrice] = self::relatedChanges()['tier price added'];

        return [
            'category' => [
                $category,
                $rename,
                "UPDATE catalog_category_entity_varchar SET value = 'check-category' WHERE value = 'check-category renamed'",
            ],
            'option' => [
                $option,
                $renameOption,
                "UPDATE eav_attribute_option_value SET value = 'check-brand' WHERE value = 'check-brand renamed'",
            ],
            'tier price' => [$noTierPrice, $tierPrice, $noTierPrice],
            'setting' => [
                "REPLACE INTO core_config_data (scope, scope_id, path, value) VALUES ('default', 0, 'catalog/seo/product_url_suffix', '.a')",
                "UPDATE core_config_data SET value = '.b' WHERE path = 'catalog/seo/product_url_suffix'",
                "UPDATE core_config_data SET value = '.a' WHERE path = 'catalog/seo/product_url_suffix'",
            ],
        ];
    }

    /**
     * Undone before the next check, the change itself leaves nothing to find.
     *
     * @dataProvider undoneChanges
     */
    public function testANameARowOrASettingReadByBradSearchAndThenUndoneIsSent(
        string $setup,
        string $change,
        string $undo
    ): void {
        $id = $this->productId('BRAD-IT-BETA');
        $run = function (string $sql) use ($id): void {
            $this->execAll(str_replace('{id}', (string)$id, $sql));
            $this->runCli('cache:clean config');
        };
        $run($setup);
        $this->runCli('bradsearch:catalog-check:baseline');
        $this->readAsBradSearch($id);
        $this->checkAndSend();
        $this->assertSame([], $this->pushedIds(), 'A normal read marks nothing');

        $run($change);
        $this->readAsBradSearch($id);
        $run($undo);
        $this->checkAndSend();
        $this->assertSame([[$id]], $this->pushedIds());

        $this->readAsBradSearch($id);
        $this->openGate();
        $this->checkAndSend();
        $this->assertSame([[$id]], $this->pushedIds());
    }

    public function testADirectEditReadWhileThePushIsOpenAndThenUndoneIsSent(): void
    {
        $id = $this->productId('BRAD-IT-BETA');
        $this->queue($id);
        $this->whileAPushIsOpen(function () use ($id): void {
            $this->setStatusWithoutTriggers($id, 2);
            $this->readAsBradSearch($id);
            $this->setStatusWithoutTriggers($id, 1);
        });
        $this->assertSame([[$id]], $this->pushedIds());
        $this->openGate();

        $this->checkAndSend();

        $this->assertSame([[$id], [$id]], $this->pushedIds());
    }

    public function testAProductThatCouldNotBeBuiltWhileThePushWasOpenIsSentAgain(): void
    {
        $id = $this->productId('BRAD-IT-BETA');
        $this->rename($id, 103);
        $this->queue($id);
        $this->whileAPushIsOpen(function () use ($id): void {
            $this->forget($id);
        });
        $this->resetBradSearch();
        $this->answer(200);

        $this->openGate();
        $this->checkAndSend();

        $this->assertSame([[$id]], $this->pushedIds());
    }

    public function testARunKilledWhileItPushesSendsTheProductAgain(): void
    {
        $id = $this->productId('BRAD-IT-BETA');
        $this->rename($id, 104);
        $this->queue($id);
        $this->whileAPushIsOpen(static function () use ($id): void {
        }, true);
        $this->resetBradSearch();
        $this->answer(200);

        $this->openGate();
        $this->runCronJob(self::GROUP, 'bradsearch_send_checked_products');

        $this->assertSame([[$id]], $this->pushedIds());
    }

    public function testManyDeletionsWaitUntilTheyAreAcceptedAndALaterOneDoesNot(): void
    {
        for ($i = 0; $i < 102; $i++) {
            $this->db()->exec("INSERT INTO catalog_product_entity (attribute_set_id, type_id, sku)
                VALUES (4, 'simple', 'CHECK-GONE-$i')");
        }
        $last = $this->productId('CHECK-GONE-101');
        $this->runCli('bradsearch:catalog-check:baseline');
        $this->withoutTriggers('catalog_product_entity', static function (\PDO $db) use ($last): void {
            $db->exec("DELETE FROM catalog_product_entity WHERE sku LIKE 'CHECK-GONE-%' AND entity_id <> $last");
        });
        $this->checkAndSend();
        $this->assertSame([], $this->pushedIds());
        $this->assertSame(['held' => [1]], json_decode((string)$this->flag('bradsearch_catalog_check_notices'), true));

        $this->changeNameWithoutTriggers('BRAD-IT-BETA');
        $this->withoutTriggers('catalog_product_entity', static function (\PDO $db) use ($last): void {
            $db->exec("DELETE FROM catalog_product_entity WHERE entity_id = $last");
        });
        $this->checkAndSend();
        $this->assertSame([[$this->productId('BRAD-IT-BETA'), $last]], $this->pushedIds());

        $this->runCli('bradsearch:catalog-check:accept --no-interaction');
        $this->openGate();
        $this->runCronJob(self::GROUP, 'bradsearch_send_checked_products');
        $this->openGate();
        $this->runCronJob(self::GROUP, 'bradsearch_send_checked_products');
        $this->assertSame(103, count(array_merge(...$this->pushedIds())));
        $this->assertSame([], json_decode((string)$this->flag('bradsearch_catalog_check_notices'), true));
    }

    public function testManyCategoriesGoneAreHeldAndOtherChangesAreStillSent(): void
    {
        $name = "(SELECT attribute_id FROM eav_attribute WHERE attribute_code = 'name' AND entity_type_id = 3)";
        for ($i = 0; $i < 110; $i++) {
            $this->execAll("INSERT INTO catalog_category_entity (attribute_set_id, parent_id, path, position, level,
                    children_count) VALUES (3, 2, 'check', 0, 2, 0);
                INSERT INTO catalog_category_entity_varchar (attribute_id, store_id, entity_id, value)
                    VALUES ($name, 0, LAST_INSERT_ID(), 'check')");
        }
        $this->runCli('bradsearch:catalog-check:baseline');
        $this->db()->exec("DELETE FROM catalog_category_entity WHERE path = 'check'");
        $this->changeNameWithoutTriggers('BRAD-IT-BETA');

        $this->checkAndSend();

        $this->assertSame([[$this->productId('BRAD-IT-BETA')]], $this->pushedIds());
        $held = "SELECT COUNT(*) FROM bradsearch_related_fingerprint WHERE hash = 'held'";
        $this->assertSame('110', (string)$this->db()->query($held)->fetchColumn());

        $this->runCli('bradsearch:catalog-check:accept --no-interaction');
        $this->checkAndSend();
        $gone = "SELECT COUNT(*) FROM bradsearch_related_fingerprint WHERE hash IN ('held', 'accepted')";
        $this->assertSame('0', (string)$this->db()->query($gone)->fetchColumn());
        $this->assertSame([], json_decode((string)$this->flag('bradsearch_catalog_check_notices'), true));
    }

    public function testSendModeWithoutABaselineOnlyReports(): void
    {
        $this->db()->exec("DELETE FROM flag WHERE flag_code LIKE 'bradsearch%'");
        $this->db()->exec('DELETE FROM bradsearch_product_state');
        $this->queue($this->productId('BRAD-IT-ALPHA'));

        $this->checkAndSend();

        $this->assertSame([], $this->pushedIds());
        $this->assertSame(
            ['baseline' => [1]],
            json_decode((string)$this->flag('bradsearch_catalog_check_notices'), true)
        );

        // It also takes what was queued: the full sync after it covers that.
        $this->runCli('bradsearch:catalog-check:baseline');
        $this->checkAndSend();
        $this->assertSame([], $this->queuedIds());
        $this->assertSame([], $this->pushedIds());
    }

    public function testNothingIsSentWhileBradSearchReadsTheWholeCatalog(): void
    {
        $this->queue($this->productId('BRAD-IT-BETA'));
        $page = '{ bradProducts(pageSize: %d) { total_count } }';
        $headers = ['X-BradSearch-Api-Key' => self::PRIVATE_API_KEY];
        $this->assertNoGraphQlErrors($this->graphQl(sprintf($page, 1), [], $headers));
        $this->assertFalse($this->flag('bradsearch_catalog_check_full_sync'), 'only the product count was read');

        $this->assertNoGraphQlErrors($this->graphQl(sprintf($page, 2), [], $headers));
        $this->runCronJob(self::GROUP, 'bradsearch_send_checked_products');
        $this->assertSame([], $this->pushedIds());

        $this->db()->exec("UPDATE flag SET flag_data = flag_data - 300
            WHERE flag_code = 'bradsearch_catalog_check_full_sync'");
        $this->runCronJob(self::GROUP, 'bradsearch_send_checked_products');
        $this->assertSame([[$this->productId('BRAD-IT-BETA')]], $this->pushedIds());
    }

    public function testRowsOfADeletedProductAreRemovedAndOneCreatedAgainIsStillFound(): void
    {
        $create = "INSERT INTO catalog_product_entity (%sattribute_set_id, type_id, sku) VALUES (%s4, 'simple', 'CHECK-AGAIN')";
        $this->db()->exec(sprintf($create, '', ''));
        $id = $this->productId('CHECK-AGAIN');
        $this->runCli('bradsearch:catalog-check:baseline');
        $this->db()->exec("DELETE FROM catalog_product_entity WHERE entity_id = $id");
        $this->checkAndSend();
        $this->assertSame([[$id]], $this->pushedIds());
        $this->assertNotNull($this->storedHash($id));

        $this->openGate();
        $this->checkAndSend();
        $this->assertNull($this->storedHash($id));
        $rows = "SELECT COUNT(*) FROM bradsearch_related_fingerprint WHERE type = 'product' AND entity_id = $id";
        $this->assertSame('0', (string)$this->db()->query($rows)->fetchColumn());

        $this->db()->exec(sprintf($create, 'entity_id, ', "$id, "));
        $this->openGate();
        $this->checkAndSend();
        $this->assertSame([[$id], [$id]], $this->pushedIds());
    }

    public function testNothingRunsWithTheModeOrTheSyncOff(): void
    {
        $this->queue($this->productId('BRAD-IT-BETA'));
        $this->changeNameWithoutTriggers('BRAD-IT-ALPHA');
        $before = [$this->storedState(), $this->queuedIds()];
        $this->setMode('off');
        $this->checkAndSend();
        $this->assertSame($before, [$this->storedState(), $this->queuedIds()]);

        $this->setMode('send');
        $this->runCli('config:set bradsearch_search/sync/enabled 0');
        try {
            $this->checkAndSend();
        } finally {
            $this->runCli('config:set bradsearch_search/sync/enabled 1');
        }
        $this->assertSame($before, [$this->storedState(), $this->queuedIds()]);
        $this->assertSame([], $this->pushedIds());
    }

    private function queue(int $productId): void
    {
        $this->db()->exec("INSERT INTO bradsearch_catalog_check_queue (store_id, product_id, forced, token)
            VALUES (1, $productId, 1, 'test')");
    }

    /**
     * Run something after the send job has sent its push and before BradSearch answers
     */
    private function whileAPushIsOpen(callable $then, bool $kill = false): void
    {
        $this->resetBradSearch();
        $this->answer(200, 5000);
        $command = 'exec php ' . dirname(__DIR__) . '/bin/run-cron-job.php ' . self::GROUP . ' bradsearch_send_checked_products';
        $process = proc_open($command, [], $pipes, '/var/www/html');
        $this->assertIsResource($process);
        $deadline = microtime(true) + 20;
        $claimed = "SELECT COUNT(*) FROM bradsearch_product_state WHERE hash LIKE 'sending:%'";
        while ((int)$this->db()->query($claimed)->fetchColumn() === 0 && microtime(true) < $deadline) {
            usleep(50000);
        }
        usleep(500000);
        $then();
        if ($kill) {
            proc_terminate($process, 9);
        }
        $exitCode = proc_close($process);
        $this->assertSame(!$kill, $exitCode === 0);
    }

    /**
     * As FetchRecorder does for a product BradSearch asked for and could not be built
     */
    private function forget(int $productId): void
    {
        $this->db()->exec("UPDATE bradsearch_product_state SET hash = 'unknown:" . bin2hex(random_bytes(16)) . "'
            WHERE product_id = $productId AND store_id = 1");
    }

    /**
     * A change real-time sync sends at once: a price waits for its index
     */
    private function rename(int $productId, int $number): void
    {
        $this->db()->exec("UPDATE catalog_product_entity_varchar SET value = 'Name $number'
            WHERE entity_id = $productId AND store_id = 0 AND attribute_id = (SELECT attribute_id FROM eav_attribute
                WHERE attribute_code = 'name' AND entity_type_id = 4)");
    }

    private function storedHash(int $productId): ?string
    {
        $hash = $this->db()->query("SELECT hash FROM bradsearch_product_state
            WHERE product_id = $productId AND store_id = 1")->fetchColumn();

        return $hash === false ? null : (string)$hash;
    }

    /**
     * @return int[]
     */
    private function catalog(): array
    {
        return array_map('intval', $this->db()->query('SELECT entity_id FROM catalog_product_entity ORDER BY entity_id')
            ->fetchAll(\PDO::FETCH_COLUMN));
    }

    /**
     * For customer tax class 3 (Retail Customer) and product tax class 2 (Taxable Goods)
     */
    private function taxRate(string $country, int $percent, string $code = 'catalog-check-test', string $postcode = '*'): void
    {
        $this->execAll("INSERT INTO tax_calculation_rate (tax_country_id, tax_region_id, tax_postcode, code, rate)
                VALUES ('$country', 0, '$postcode', '$code', $percent);
            SET @rate = LAST_INSERT_ID();
            INSERT INTO tax_calculation_rule (code, priority, position, calculate_subtotal) VALUES ('$code', 0, 0, 0);
            INSERT INTO tax_calculation (tax_calculation_rate_id, tax_calculation_rule_id, customer_tax_class_id,
                product_tax_class_id) VALUES (@rate, LAST_INSERT_ID(), 3, 2)");
    }

    /**
     * @param array<string, string> $headers
     */
    private function answer(int $status, int $delay = 0, array $headers = []): void
    {
        $this->stubBradSearch([
            'request' => ['method' => 'POST', 'urlPath' => self::WEBHOOK_PATH],
            'response' => array_filter([
                'status' => $status,
                'jsonBody' => ['status' => 'ok'],
                'fixedDelayMilliseconds' => $delay,
                'headers' => $headers,
            ], static function ($value): bool {
                return $value !== [];
            }),
        ]);
    }

    /**
     * @return string|false
     */
    private function flag(string $code)
    {
        return $this->db()->query("SELECT flag_data FROM flag WHERE flag_code = '$code'")->fetchColumn();
    }

    private function changeFlag(string $code, callable $change): void
    {
        $data = json_encode($change(json_decode((string)$this->flag($code), true)), JSON_THROW_ON_ERROR);
        $this->db()->prepare('UPDATE flag SET flag_data = ? WHERE flag_code = ?')->execute([$data, $code]);
    }

    /**
     * @return string[]
     */
    private function queuedIds(): array
    {
        return array_map('strval', $this->db()->query('SELECT product_id FROM bradsearch_catalog_check_queue ORDER BY 1')
            ->fetchAll(\PDO::FETCH_COLUMN));
    }

    private function execAll(string $sql): void
    {
        foreach (array_filter(array_map('trim', explode(';', $sql))) as $statement) {
            $this->db()->query($statement)->closeCursor();
        }
    }

    private function checkAndSend(): void
    {
        $this->runCronJob(self::GROUP, 'bradsearch_check_catalog');
        $this->runCronJob(self::GROUP, 'bradsearch_send_checked_products');
    }

    /**
     * As if BradSearch had read the last batch long ago, and a failed push had waited for its retry
     */
    private function openGate(): void
    {
        $this->db()->exec("DELETE FROM flag
            WHERE flag_code IN ('bradsearch_catalog_check_batch', 'bradsearch_catalog_check_order')");
    }

    private function readAsBradSearch(int $productId): void
    {
        $this->assertNoGraphQlErrors($this->graphQl(
            "{ bradProducts(filter: {entity_id: {in: [\"$productId\"]}}, pageSize: 300) { items { id } } }",
            [],
            ['X-BradSearch-Api-Key' => self::PRIVATE_API_KEY]
        ));
    }

    private function setStatusWithoutTriggers(int $productId, int $status): void
    {
        $this->withoutTriggers('catalog_product_entity_int', static function (\PDO $db) use ($productId, $status): void {
            $db->exec("UPDATE catalog_product_entity_int SET value = $status WHERE entity_id = $productId AND attribute_id =
                (SELECT attribute_id FROM eav_attribute WHERE attribute_code = 'status' AND entity_type_id = 4)");
        });
    }

    private function changeNameWithoutTriggers(string $sku): void
    {
        $id = $this->productId($sku);
        $this->withoutTriggers('catalog_product_entity_varchar', function (\PDO $db) use ($id): void {
            $changed = $db->exec(
                "UPDATE catalog_product_entity_varchar v
                 JOIN eav_attribute a ON a.attribute_id = v.attribute_id AND a.attribute_code = 'name'
                     AND a.entity_type_id = 4
                 SET v.value = CONCAT(SUBSTRING_INDEX(v.value, ' #', 1), ' #" . uniqid() . "')
                 WHERE v.entity_id = $id AND v.store_id = 0"
            );
            $this->assertSame(1, $changed);
        });
    }

    /**
     * Run a write, then take its rows out of the changelogs: a direct database edit made with triggers off
     */
    private function withoutTriggers(string $table, callable $write): void
    {
        $db = $this->db();
        $logs = $db->query("SELECT table_name FROM information_schema.tables
            WHERE table_schema = DATABASE() AND table_name LIKE '%\\_cl'")->fetchAll(\PDO::FETCH_COLUMN);
        $last = [];
        foreach ($logs as $log) {
            $last[$log] = (int)$db->query("SELECT COALESCE(MAX(version_id), 0) FROM `$log`")->fetchColumn();
        }
        $write($db);
        foreach ($last as $log => $version) {
            $db->exec("DELETE FROM `$log` WHERE version_id > $version");
        }
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function storedState(): array
    {
        return $this->db()->query('SELECT store_id, product_id, hash FROM bradsearch_product_state ORDER BY 1, 2')->fetchAll();
    }

    /**
     * @return array<int, int[]> Product ids of each push, sorted
     */
    private function pushedIds(): array
    {
        return array_map(static function (array $request): array {
            $ids = json_decode($request['body'], true)['product_ids'];
            sort($ids);
            return $ids;
        }, $this->bradSearchRequests(['method' => 'POST', 'urlPath' => self::WEBHOOK_PATH]));
    }

    private function setMode(string $mode): void
    {
        $this->runCli("config:set bradsearch_search/sync/catalog_check $mode");
    }

    private function runCli(string $command): void
    {
        exec("cd /var/www/html && bin/magento $command 2>&1", $output, $exitCode);
        $this->assertSame(0, $exitCode, "bin/magento $command failed:\n" . implode("\n", $output));
    }
}
