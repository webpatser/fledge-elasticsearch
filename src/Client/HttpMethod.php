<?php

declare(strict_types=1);

namespace Fledge\Elasticsearch\Client;

enum HttpMethod: string
{
    case Get = 'GET';
    case Post = 'POST';
    case Put = 'PUT';
    case Delete = 'DELETE';
    case Head = 'HEAD';

    /**
     * GET without a body, POST with one: the rule elasticsearch-php uses for
     * endpoints that accept both (search, count, msearch, ...).
     */
    public static function forBody(mixed $body): self
    {
        return empty($body) ? self::Get : self::Post;
    }
}
