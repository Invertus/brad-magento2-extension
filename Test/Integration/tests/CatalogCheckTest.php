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
        $this->resetBradSearch();
        $this->stubBradSearch([
            'request' => ['method' => 'POST', 'urlPath' => self::WEBHOOK_PATH],
            'response' => ['status' => 200, 'jsonBody' => ['status' => 'ok']],
        ]);
        $this->db()->exec('DELETE FROM bradsearch_catalog_check_queue');
        $this->db()->exec("DELETE FROM flag WHERE flag_code LIKE 'bradsearch%'");
        $this->db()->exec('DELETE FROM bradsearch_related_fingerprint');
        $this->setMode('send');
        $this->runCli('bradsearch:catalog-check:baseline');
    }

    protected function tearDown(): void
    {
        $this->setMode('off');
        $this->db()->exec("DELETE FROM tax_calculation_rate WHERE code = 'catalog-check-test'");
        $this->db()->exec('DELETE FROM catalog_product_entity_tier_price');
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
        $this->assertNull($this->batchReadAt());

        $response = $this->graphQl(
            "{ bradProducts(filter: {entity_id: {in: [\"$id\"]}}, pageSize: 300) { items { id } } }",
            [],
            ['X-BradSearch-Api-Key' => self::PRIVATE_API_KEY]
        );
        $this->assertNoGraphQlErrors($response);

        $this->assertNotNull($this->batchReadAt());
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
        $log = array_slice(file('/var/www/html/var/log/bradsearch.log') ?: [], -2);
        $this->assertStringContainsString(
            '"reason":"different","product_ids":"' . $this->productId('BRAD-IT-BETA') . '"',
            $log[0]
        );
        $this->assertStringContainsString('"mode":"report"', $log[1]);
        $this->assertStringContainsString('"different":1', $log[1]);
    }

    public function testAStoreWideSettingChangeSendsEveryProductOnce(): void
    {
        $this->db()->exec("INSERT INTO tax_calculation_rate (tax_country_id, tax_region_id, tax_postcode, code, rate)
            VALUES ('LT', 0, '*', 'catalog-check-test', 21)");

        $this->checkAndSend();
        $all = array_map('intval', $this->db()->query('SELECT entity_id FROM catalog_product_entity ORDER BY entity_id')
            ->fetchAll(\PDO::FETCH_COLUMN));
        $this->assertSame([$all], $this->pushedIds());

        $this->openGate();
        $this->checkAndSend();
        $this->assertCount(1, $this->pushedIds());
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

        return [
            'category renamed' => [
                'INSERT INTO catalog_category_product_index_store1 (category_id, product_id, position, is_parent, store_id,
                    visibility) VALUES (2, {id}, 0, 1, 1, 4) ON DUPLICATE KEY UPDATE position = 0',
                "UPDATE catalog_category_entity_varchar SET value = CONCAT(value, ' new')
                    WHERE entity_id = 2 AND attribute_id = $categoryName",
            ],
            'option renamed' => [
                "INSERT INTO eav_attribute_option (attribute_id, sort_order) VALUES ({$attribute('manufacturer')}, 0);
                SET @option = LAST_INSERT_ID();
                INSERT INTO eav_attribute_option_value (option_id, store_id, value) VALUES (@option, 0, 'check-brand');
                REPLACE INTO catalog_product_entity_int (attribute_id, store_id, entity_id, value)
                    VALUES ({$attribute('manufacturer')}, 0, {id}, @option)",
                "UPDATE eav_attribute_option_value SET value = 'check-brand renamed' WHERE value = 'check-brand'",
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

    public function testTheFirstCheckWithNothingStoredSendsProductsButOnlyRemembersNames(): void
    {
        $this->db()->exec('DELETE FROM bradsearch_related_fingerprint');
        $this->db()->exec("DELETE FROM flag WHERE flag_code LIKE 'bradsearch%'");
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
        $before = $this->storedState();
        $this->resetBradSearch();
        $this->stubBradSearch([
            'request' => ['method' => 'POST', 'urlPath' => self::WEBHOOK_PATH],
            'response' => ['status' => 503],
        ]);
        $this->checkAndSend();
        $this->assertSame([(string)$id], $this->queuedIds());
        $this->assertSame($before, $this->storedState());

        $this->resetBradSearch();
        $this->stubBradSearch([
            'request' => ['method' => 'POST', 'urlPath' => self::WEBHOOK_PATH],
            'response' => ['status' => 200, 'jsonBody' => ['status' => 'ok']],
        ]);
        $this->openGate();
        $this->runCronJob(self::GROUP, 'bradsearch_send_checked_products');

        $this->assertSame([[$id]], $this->pushedIds());
        $this->assertSame([], $this->queuedIds());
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
        $this->db()->exec("DELETE FROM bradsearch_product_state WHERE product_id = $id");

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
     * As if BradSearch had read the last batch long ago
     */
    private function openGate(): void
    {
        $this->db()->exec("DELETE FROM flag WHERE flag_code = 'bradsearch_catalog_check_batch'");
    }

    private function batchReadAt(): ?int
    {
        $data = $this->db()->query("SELECT flag_data FROM flag WHERE flag_code = 'bradsearch_catalog_check_batch'")
            ->fetchColumn();
        $this->assertIsString($data);

        return json_decode($data, true)['read_at'];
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
