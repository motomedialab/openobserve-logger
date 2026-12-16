<?php

declare(strict_types=1);

namespace Motomedialab\OpenObserveLogger\Support;

final class RedactionDefaults
{
    /**
     * @var list<string>
     */
    public const HEADERS = [
        'authorization',
        'proxy-authorization',
        'cookie',
        'set-cookie',
        'api-key',
        'x-api-key',
        'x-algolia-api-key',
        'accesskey',
        'x-goog-api-key',
        'x-auth-token',
        'x-access-token',
        'x-csrf-token',
        'x-xsrf-token',
        'x-amz-security-token',
    ];

    /**
     * @var list<string>
     */
    public const QUERY = [
        'api_secret',
        'access_token',
        'id_token',
        'key',
        'api_key',
        'apikey',
        'token',
        'client_secret',
        'password',
        'signature',
        'sig',
        'x-amz-signature',
        'x-amz-credential',
        'x-amz-security-token',
    ];

    /**
     * @var list<string>
     */
    public const BODY = [
        'password',
        'client_secret',
        'access_token',
        'refresh_token',
        'id_token',
        'api_key',
        'apikey',
        'api_secret',
        'secret',
        'secret_key',
        'private_key',
        'token',
        'client_assertion',
    ];
}
