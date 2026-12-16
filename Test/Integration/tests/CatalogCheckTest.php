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
        $this->setMode('send');
        $this->runCli('bradsearch:catalog-check:baseline');
    }

    protected function tearDown(): void
    {
        $this->setMode('off');
        $this->db()->exec("DELETE FROM tax_calculation_rate WHERE code = 'catalog-check-test'");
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
        $log = file('/var/www/html/var/log/bradsearch.log') ?: [];
        $this->assertStringContainsString('"mode":"report"', (string)end($log));
        $this->assertStringContainsString('"different":1', (string)end($log));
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
