<?php
/**
 * Copyright (c) BradSearch. All rights reserved.
 */
declare(strict_types=1);

namespace BradSearch\SearchGraphQl\Test\Unit;

use PHPUnit\Framework\TestCase;

/**
 * Every field BradSearch receives must say in SYNC_COVERAGE.md what detects a change to it.
 */
class SyncCoverageTest extends TestCase
{
    private const ROOT = __DIR__ . '/../../..';

    private const DETECTORS = ['hash', 'names', 'rows', 'settings', 'parents', 'NOTHING'];

    public function testEveryFieldOfTheProductsQueryIsCovered(): void
    {
        $test = (string)file_get_contents(self::ROOT . '/Test/Integration/tests/BradProductsContractTest.php');
        $this->assertSame(1, preg_match("/BRAD_APP_PRODUCTS_QUERY = <<<'GRAPHQL'\n(.*?)\nGRAPHQL;/s", $test, $query));

        $fields = $this->leaves($query[1]);

        $this->assertContains('categories.url_path', $fields);
        $this->assertSame([], array_values(array_diff($fields, array_keys($this->coverage()))));
    }

    /**
     * Fields the modules add to a product, whether or not brad-app asks for them yet
     */
    public function testEveryProductFieldOfTheSchemasIsCovered(): void
    {
        $schema = file_get_contents(self::ROOT . '/SearchGraphQl/etc/schema.graphqls')
            . file_get_contents(self::ROOT . '/ProductFeatures/etc/schema.graphqls');
        $fields = [];
        foreach (['interface ProductInterface' => '', 'type ProductAttribute' => 'attributes.',
                     'type BradSearchCalculatedPriceRange' => 'calculated_price.'] as $type => $prefix) {
            preg_match_all('/' . $type . '\b[^{]*\{(.*?)\n\}/s', $schema, $bodies);
            $this->assertNotEmpty($bodies[1], $type);
            preg_match_all('/^    (\w+)[(:]/m', implode("\n", $bodies[1]), $names);
            foreach ($names[1] as $name) {
                $fields[] = $prefix . $name;
            }
        }

        $this->assertContains('attributes.unit', $fields);
        $this->assertSame([], array_values(array_filter($fields, function (string $field): bool {
            foreach (array_keys($this->coverage()) as $covered) {
                if ($covered === $field || strpos($covered, $field . '.') === 0) {
                    return false;
                }
            }
            return true;
        })));
    }

    public function testEveryCoveredFieldNamesKnownDetectors(): void
    {
        foreach ($this->coverage() as $field => $detectors) {
            $this->assertSame([], array_diff($detectors, self::DETECTORS), $field);
        }
    }

    /**
     * @return array<string, string[]> field => what detects a change to it
     */
    private function coverage(): array
    {
        preg_match_all(
            '/^\| `([\w.]+)` \|[^|]+\| ([^|]+) \|$/m',
            (string)file_get_contents(self::ROOT . '/SearchGraphQl/SYNC_COVERAGE.md'),
            $rows
        );

        return array_combine($rows[1], array_map(static function (string $detectors): array {
            return explode(', ', $detectors);
        }, $rows[2]));
    }

    /**
     * @param string $query
     * @return string[] Dotted paths under items. A Money value counts as one field.
     */
    private function leaves(string $query): array
    {
        $query = preg_replace('/\{\s*value\s+currency\s*\}/', '', $query);
        preg_match_all('/\w+|[{}]/', (string)substr($query, (int)strpos($query, 'items {') + 5), $tokens);
        $path = [];
        $leaves = [];
        $last = null;
        foreach ($tokens[0] as $token) {
            if ($token === '{') {
                if ($last !== null) {
                    $path[] = $last;
                    $last = null;
                }
                continue;
            }
            if ($last !== null) {
                $leaves[] = implode('.', array_merge($path, [$last]));
                $last = null;
            }
            if ($token !== '}') {
                $last = $token;
            } elseif (array_pop($path) === null) {
                break;
            }
        }

        return $leaves;
    }
}
