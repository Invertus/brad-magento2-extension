<?php
/**
 * Copyright © BradSearch. All rights reserved.
 */
declare(strict_types=1);

namespace BradSearch\Test\Integration;

/**
 * bradProducts is the sync's product listing: open with the private API key, closed without it.
 */
class BradProductsTest extends IntegrationTestCase
{
    // Pages count from 0, as the sync asks for them (the schema's default of 1 is the second page).
    private const QUERY = 'query { bradProducts(pageSize: 50, currentPage: 0) { total_count items { sku name } } }';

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
        $this->db()->prepare('DELETE FROM bradsearch_resend_product WHERE product_id = ?')->execute([$beta]);

        // Disabled after page 0 would have been read: Beta is on no page now, and its change is not sent yet.
        $this->setStatus($beta, 2);
        try {
            $skus = $this->pageSkus(1, 1, 2);
        } finally {
            $this->setStatus($beta, 1);
        }

        $this->assertSame(['BRAD-IT-GAMMA'], $skus);
        $marked = $this->db()->prepare(
            'SELECT COUNT(*) FROM bradsearch_resend_product WHERE store_id = ? AND product_id = ?'
        );
        $marked->execute([self::DEFAULT_STORE_ID, $beta]);
        $this->assertSame(1, (int)$marked->fetchColumn(), 'the page stands for every id after Alpha, so for Beta');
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
        $this->assertSame(1, $statement->rowCount(), "Status of product $productId not changed");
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
