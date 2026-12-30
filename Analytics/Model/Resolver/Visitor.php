<?php
/**
 * Copyright © BradSearch. All rights reserved.
 */
declare(strict_types=1);

namespace BradSearch\Analytics\Model\Resolver;

use BradSearch\Analytics\Model\VisitorCookie;
use Magento\Framework\App\Request\Http as HttpRequest;
use Magento\Framework\App\Response\Http as HttpResponse;
use Magento\Framework\GraphQl\Config\Element\Field;
use Magento\Framework\GraphQl\Exception\GraphQlAuthorizationException;
use Magento\Framework\GraphQl\Exception\GraphQlInputException;
use Magento\Framework\GraphQl\Query\ResolverInterface;
use Magento\Framework\GraphQl\Schema\Type\ResolveInfo;

class Visitor implements ResolverInterface
{
    /**
     * @var HttpRequest
     */
    private HttpRequest $request;

    /**
     * @var HttpResponse
     */
    private HttpResponse $response;

    /**
     * @var VisitorCookie
     */
    private VisitorCookie $visitorCookie;

    /**
     * @param HttpRequest $request
     * @param HttpResponse $response
     * @param VisitorCookie $visitorCookie
     */
    public function __construct(HttpRequest $request, HttpResponse $response, VisitorCookie $visitorCookie)
    {
        $this->request = $request;
        $this->response = $response;
        $this->visitorCookie = $visitorCookie;
    }

    /**
     * @inheritdoc
     */
    public function resolve(
        Field $field,
        $context,
        ResolveInfo $info,
        ?array $value = null,
        ?array $args = null
    ) {
        if ($this->visitorCookie->isCrossSite($this->request->getHeader('Sec-Fetch-Site'))) {
            throw new GraphQlAuthorizationException(__('Cross-site requests are not allowed.'));
        }

        $id = $args['vid'] ?? null;
        if (!$this->visitorCookie->isValidId($id)) {
            throw new GraphQlInputException(__('"vid" is not a valid visitor ID.'));
        }

        // Appended as a raw header: the cookie manager would add Expires.
        $this->response->setHeader('Set-Cookie', $this->visitorCookie->header($id, (bool) $this->request->isSecure()));
        $this->response->setNoCacheHeaders();

        return true;
    }
}
