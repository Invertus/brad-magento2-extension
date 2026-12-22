<?php
/**
 * Copyright © BradSearch. All rights reserved.
 */
declare(strict_types=1);

namespace BradSearch\Test\Integration;

use PDO;

/**
 * bradProducts is the sync's product listing: open with the private API key, closed without it.
 */
class BradProductsTest extends IntegrationTestCase
{
    // Pages count from 0, as the sync asks for them (the schema's default of 1 is the second page).
    private const QUERY = 'query { bradProducts(pageSize: 50, currentPage: 0) { total_count items { sku name } } }';

    protected function setUp(): void
    {
        // A run stopped inside the test that disables Beta would leave it disabled for every later run.
        $this->setStatus($this->productId('BRAD-IT-BETA'), 1);
    }

    protected function tearDown(): void
    {
        $this->restoreNames();
        $this->forgetResendMarks();
    }

    public function testReturnsTheSeededProductsWithAValidApiKey(): void
    {
        $response = $this->graphQl(self::QUERY, [], ['X-BradSearch-Api-Key' => self::PRIVATE_API_KEY]);

        $this->assertNoGraphQlErrors($response);
        $skus = array_column($response['data']['bradProducts']['items'], 'sku');
        sort($skus);
        $this->assertSame(self::SEEDED_SKUS, $skus);
        $this->assertSame(count(self::SEEDED_SKUS), $response['data']['bradProducts']['total_count']);
    }

    public function testLaterPagesWithLiveSyncOnReturnEachProductOnce(): void
    {
        $this->startLiveSync();

        $this->assertSame(['BRAD-IT-ALPHA'], $this->pageSkus(1, 0));
        $this->assertSame(['BRAD-IT-BETA'], $this->pageSkus(1, 1));
        $this->assertSame(['BRAD-IT-GAMMA'], $this->pageSkus(1, 2));
        $this->assertSame([], $this->pageSkus(1, 3), 'the page right after the last product');
        $this->assertSame([], $this->pageSkus(1, 9), 'a page past the end');
        $this->assertSame(['BRAD-IT-GAMMA'], $this->pageSkus(2, 1), 'the last, partial page');
    }

    public function testAChangedProductMissingBetweenTwoPagesIsMarkedToBeSentAgain(): void
    {
        $this->startLiveSync();
        $beta = $this->productId('BRAD-IT-BETA');
        $this->forgetResendMarks();

        // Disabled after page 0 would have been read: Beta is on no page now, and its change is not sent yet.
        $this->setStatus($beta, 2);
        try {
            $skus = $this->pageSkus(1, 1, 2);
        } finally {
            $this->setStatus($beta, 1);
        }

        $this->assertSame(['BRAD-IT-GAMMA'], $skus);
        $this->assertSame([$beta], $this->resendMarks(), 'the page stands for the ids from Alpha to Gamma');
    }

    public function testAPageDoesNotStandForProductsBeforeThePreviousPagesLastOne(): void
    {
        $this->startLiveSync();
        $this->forgetResendMarks();
        $this->rename('BRAD-IT-ALPHA');
        $this->rename('BRAD-IT-GAMMA');

        $this->assertSame(['BRAD-IT-GAMMA'], $this->pageSkus(1, 2));

        // The range starts at Beta, the previous page's last product, so Alpha's change is not this page's.
        $this->assertSame([$this->productId('BRAD-IT-GAMMA')], $this->resendMarks());
    }

    public function testAPagePastTheEndStandsForTheIdsFromTheLastProductOn(): void
    {
        $this->startLiveSync();
        $this->forgetResendMarks();
        $this->rename('BRAD-IT-ALPHA');
        $this->rename('BRAD-IT-GAMMA');

        $this->assertSame([], $this->pageSkus(1, 9));

        $this->assertSame([$this->productId('BRAD-IT-GAMMA')], $this->resendMarks());
    }

    /**
     * The store has a sync cursor only after its first sync run; without one bradProducts records nothing.
     */
    private function startLiveSync(): void
    {
        $this->resetBradSearch();
        $this->stubBradSearch([
            'request' => ['method' => 'POST', 'urlPath' => '/webhook/products'],
            'response' => ['status' => 200, 'jsonBody' => ['status' => 'ok']],
        ]);
        // Magento's index job first: the sync holds a changed product until Magento has indexed it, and a
        // fetched product that is held is marked whatever the page's range.
        $this->runCronJob('index', 'indexer_update_all_views');
        $this->runCronJob('default', 'bradsearch_sync_changed_products');

        $cursor = $this->db()->prepare('SELECT last_version_id FROM bradsearch_sync_state WHERE store_id = ?');
        $cursor->execute([self::DEFAULT_STORE_ID]);
        $this->assertNotFalse($cursor->fetchColumn(), 'the store has no sync cursor');
    }

    /**
     * @return string[] The page's SKUs, in the order returned
     */
    private function pageSkus(int $pageSize, int $currentPage, int $expectedTotal = 3): array
    {
        $response = $this->graphQl(
            "query { bradProducts(pageSize: $pageSize, currentPage: $currentPage) {
                total_count skipped_count items { sku } page_info { total_pages }
            } }",
            [],
            ['X-BradSearch-Api-Key' => self::PRIVATE_API_KEY]
        );

        $this->assertNoGraphQlErrors($response);
        $page = $response['data']['bradProducts'];
        $this->assertSame($expectedTotal, $page['total_count'], "total of page $currentPage");
        $this->assertSame((int)ceil($expectedTotal / $pageSize), $page['page_info']['total_pages']);
        $this->assertSame(0, $page['skipped_count']);

        return array_column($page['items'], 'sku');
    }

    /**
     * Enable (1) or disable (2) a product in the database. Magento's triggers log the change, as for a save.
     */
    private function setStatus(int $productId, int $status): void
    {
        $statement = $this->db()->prepare(
            "UPDATE catalog_product_entity_int v
             JOIN eav_attribute a ON a.attribute_id = v.attribute_id AND a.attribute_code = 'status'
                 AND a.entity_type_id = 4
             SET v.value = ?
             WHERE v.entity_id = ? AND v.store_id = 0"
        );
        $statement->execute([$status, $productId]);
    }

    /**
     * Change a product's name in the database, keeping its words. Magento's triggers log the change.
     */
    private function rename(string $sku): void
    {
        $statement = $this->db()->prepare(
            "UPDATE catalog_product_entity_varchar v
             JOIN eav_attribute a ON a.attribute_id = v.attribute_id AND a.attribute_code = 'name'
                 AND a.entity_type_id = 4
             SET v.value = CONCAT(SUBSTRING_INDEX(v.value, ' #', 1), ?)
             WHERE v.entity_id = ? AND v.store_id = 0"
        );
        $statement->execute([' #' . uniqid(), $this->productId($sku)]);
        $this->assertSame(1, $statement->rowCount(), "Name of $sku not changed");
    }

    private function restoreNames(): void
    {
        $this->db()->exec(
            "UPDATE catalog_product_entity_varchar v
             JOIN eav_attribute a ON a.attribute_id = v.attribute_id AND a.attribute_code = 'name'
                 AND a.entity_type_id = 4
             SET v.value = SUBSTRING_INDEX(v.value, ' #', 1)
             WHERE v.store_id = 0 AND v.value LIKE '% #%'"
        );
    }

    private function forgetResendMarks(): void
    {
        $this->db()->exec('DELETE FROM bradsearch_resend_product');
    }

    /**
     * @return int[] The products marked to be sent again, in id order
     */
    private function resendMarks(): array
    {
        $statement = $this->db()->prepare(
            'SELECT product_id FROM bradsearch_resend_product WHERE store_id = ? ORDER BY product_id'
        );
        $statement->execute([self::DEFAULT_STORE_ID]);

        return array_map('intval', $statement->fetchAll(PDO::FETCH_COLUMN));
    }

    public function testRejectsARequestWithoutApiKey(): void
    {
        $response = $this->graphQl(self::QUERY, [], [], 403);

        $this->assertAuthorizationError($response);
        $this->assertNull($response['data']['bradProducts'] ?? null);
    }

    public function testRejectsAWrongApiKey(): void
    {
        $response = $this->graphQl(self::QUERY, [], ['X-BradSearch-Api-Key' => 'not-the-key'], 403);

        $this->assertAuthorizationError($response);
        $this->assertNull($response['data']['bradProducts'] ?? null);
    }
}
