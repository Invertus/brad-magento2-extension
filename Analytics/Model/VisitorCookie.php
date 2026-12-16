<?php
/**
 * Copyright © BradSearch. All rights reserved.
 */
declare(strict_types=1);

namespace BradSearch\Analytics\Model;

class VisitorCookie
{
    public const NAME = 'bradsearch_vid';
    public const MAX_AGE = 34560000;

    private const ID_PATTERN = '/\A[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}\z/';

    /**
     * Only a lowercase UUID v4 is a visitor ID.
     *
     * @param mixed $value
     * @return bool
     */
    public function isValidId($value): bool
    {
        return is_string($value) && preg_match(self::ID_PATTERN, $value) === 1;
    }

    /**
     * Whether the Sec-Fetch-Site header says the call came from another site.
     *
     * @param mixed $secFetchSite
     * @return bool
     */
    public function isCrossSite($secFetchSite): bool
    {
        return is_string($secFetchSite) && strtolower(trim($secFetchSite)) === 'cross-site';
    }

    /**
     * The Set-Cookie value: same attributes as the cookie the storefront script writes.
     *
     * @param string $id
     * @param bool $secure
     * @return string
     */
    public function header(string $id, bool $secure): string
    {
        $attributes = [self::NAME . '=' . $id, 'Path=/', 'Max-Age=' . self::MAX_AGE, 'SameSite=Lax'];
        if ($secure) {
            $attributes[] = 'Secure';
        }

        return implode('; ', $attributes);
    }
}
