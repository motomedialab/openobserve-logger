<?php

declare(strict_types=1);

use Motomedialab\OpenObserveLogger\Services\Redactor;

it('redacts listed headers case-insensitively', function (): void {
    $headers = resolve(Redactor::class)->headers(['Authorization' => ['Basic abc'], 'X-Api-Key' => ['k'], 'Accept' => ['application/json']]);

    expect($headers)->toBe(['Authorization' => ['[REDACTED]'], 'X-Api-Key' => ['[REDACTED]'], 'Accept' => ['application/json']]);
});

it('redacts secrets in the query string', function (): void {
    expect(resolve(Redactor::class)->uri('https://www.google-analytics.com/mp/collect?measurement_id=G-1&api_secret=s3cret'))
        ->toBe('https://www.google-analytics.com/mp/collect?measurement_id=G-1&api_secret=%5BREDACTED%5D');
});

it('redacts nested json keys at any depth and case', function (): void {
    $body = resolve(Redactor::class)->body('{"auth":{"Client_Secret":"x","user":"chris"},"items":[{"token":"t"}]}', 'application/json; charset=utf-8');

    expect(json_decode($body, true))->toBe(['auth' => ['Client_Secret' => '[REDACTED]', 'user' => 'chris'], 'items' => [['token' => '[REDACTED]']]]);
});

it('redacts form encoded bodies', function (): void {
    expect(resolve(Redactor::class)->body('grant_type=client_credentials&client_secret=abc', 'application/x-www-form-urlencoded'))
        ->toBe('grant_type=client_credentials&client_secret=%5BREDACTED%5D');
});

it('redacts bracketed form keys and uri credentials', function (): void {
    $redactor = resolve(Redactor::class);

    expect($redactor->body('auth%5Bclient_secret%5D=abc&a=1', 'application/x-www-form-urlencoded'))->toBe('auth%5Bclient_secret%5D=%5BREDACTED%5D&a=1')
        ->and($redactor->uri('https://user:pass@api.example.test/x'))->toBe('https://api.example.test/x');
});

it('returns invalid json unchanged', function (): void {
    expect(resolve(Redactor::class)->body('{not json', 'application/json'))->toBe('{not json');
});

it('sniffs plain text bodies for form data', function (): void {
    expect(resolve(Redactor::class)->body('token=abc', 'text/plain'))->toBe('token=%5BREDACTED%5D');
});

it('redacts list-style form keys', function (): void {
    expect(resolve(Redactor::class)->body('password[]=x&token%5B%5D=y&a=1', 'application/x-www-form-urlencoded'))
        ->toBe('password[]=%5BREDACTED%5D&token%5B%5D=%5BREDACTED%5D&a=1');
});

it('keeps json shape when redacting', function (): void {
    expect(resolve(Redactor::class)->body('{"a":{},"b":1.0,"token":"x"}', 'application/json'))
        ->toBe('{"a":{},"b":1.0,"token":"[REDACTED]"}');
});

it('matches configured redaction entries case-insensitively', function (): void {
    config()->set('openobserve-logger.http.redact', [
        'headers' => ['X-My-Token'],
        'query' => ['Session_Id'],
        'body' => ['Card_Number'],
    ]);

    $redactor = resolve(Redactor::class);

    expect($redactor->headers(['x-my-token' => ['a']]))->toBe(['x-my-token' => ['[REDACTED]']])
        ->and($redactor->uri('https://api.example.test/x?session_id=abc'))->toBe('https://api.example.test/x?session_id=%5BREDACTED%5D')
        ->and(json_decode($redactor->body('{"card_number":"4242"}', 'application/json'), true))->toBe(['card_number' => '[REDACTED]']);
});

it('redacts urls inside messages and drops appended response bodies', function (): void {
    $message = "Client error: `GET https://api.example.test/x?api_secret=abc&x=1` resulted in a `401 Unauthorized` response:\n{\"access_token\":\"leak\"";

    expect(resolve(Redactor::class)->message($message))
        ->toBe('Client error: `GET https://api.example.test/x?api_secret=%5BREDACTED%5D&x=1` resulted in a `401 Unauthorized` response:');
});

it('redacts every url in a message', function (): void {
    $message = 'cURL error 7: Failed (see https://curl.haxx.se/libcurl/c/libcurl-errors.html) for https://user:pass@www.google-analytics.com/mp/collect?api_secret=abc&x=1';

    expect(resolve(Redactor::class)->message($message))
        ->toBe('cURL error 7: Failed (see https://curl.haxx.se/libcurl/c/libcurl-errors.html) for https://www.google-analytics.com/mp/collect?api_secret=%5BREDACTED%5D&x=1');
});

it('redacts json bodies without a content type', function (): void {
    expect(resolve(Redactor::class)->body('{"token":"abc","a":1}', ''))->toBe('{"token":"[REDACTED]","a":1}');
});

it('redacts form encoded bodies without a content type', function (): void {
    expect(resolve(Redactor::class)->body('grant_type=client_credentials&client_secret=abc', ''))
        ->toBe('grant_type=client_credentials&client_secret=%5BREDACTED%5D');
});

it('leaves plain bodies without a content type unchanged', function (): void {
    expect(resolve(Redactor::class)->body('token is abc', ''))->toBe('token is abc');
});

it('redacts every content type ending in json', function (): void {
    $redactor = resolve(Redactor::class);

    expect($redactor->body('{"token":"a"}', 'text/json'))->toBe('{"token":"[REDACTED]"}')
        ->and($redactor->body('{"data":{"password":"p"}}', 'application/vnd.api+json'))->toBe('{"data":{"password":"[REDACTED]"}}');
});

it('redacts each line of newline delimited json', function (string $contentType): void {
    $body = "{\"token\":\"a\"}\n\n{\"id\":1,\"secret\":\"b\"}\nclient_secret=c\nnot json\n";

    expect(resolve(Redactor::class)->body($body, $contentType))
        ->toBe("{\"token\":\"[REDACTED]\"}\n\n{\"id\":1,\"secret\":\"[REDACTED]\"}\nclient_secret=%5BREDACTED%5D\nnot json\n");
})->with(['application/x-ndjson', 'application/jsonl', 'application/json-seq']);

it('keeps record separators in json text sequences', function (): void {
    expect(resolve(Redactor::class)->body("\x1E{\"token\":\"a\"}\n\x1E{\"a\":1}\n", 'application/json-seq'))
        ->toBe("\x1E{\"token\":\"[REDACTED]\"}\n\x1E{\"a\":1}\n");
});

it('redacts xml elements and attributes by local name', function (): void {
    $body = '<?xml version="1.0"?><ns:Auth token="abc" id="1"><ns:Password attr="x">secret</ns:Password><user>chris</user><Token/><api_key><![CDATA[k]]></api_key><secret><nested>x</nested></secret></ns:Auth>';

    expect(resolve(Redactor::class)->body($body, 'application/soap+xml; charset=utf-8'))
        ->toBe('<?xml version="1.0"?><ns:Auth token="[REDACTED]" id="1"><ns:Password attr="x">[REDACTED]</ns:Password><user>chris</user><Token/><api_key>[REDACTED]</api_key><secret><nested>x</nested></secret></ns:Auth>');
});

it('redacts xml attributes in single quotes', function (): void {
    expect(resolve(Redactor::class)->body("<auth x:Secret='abc' a='1'/>", 'text/xml'))
        ->toBe("<auth x:Secret='[REDACTED]' a='1'/>");
});

it('fails closed when an xml body is too complex to redact', function (): void {
    $jit = ini_get('pcre.jit');
    $limit = ini_get('pcre.backtrack_limit');
    ini_set('pcre.jit', '0');
    ini_set('pcre.backtrack_limit', '1');

    try {
        $body = resolve(Redactor::class)->body('<auth><password>' . str_repeat('a', 1000) . '</password></auth>', 'application/xml');
    } finally {
        ini_set('pcre.jit', (string) $jit);
        ini_set('pcre.backtrack_limit', (string) $limit);
    }

    expect($body)->toBe('[body not redacted: too complex]');
});

it('sniffs untyped and text bodies', function (string $body, string $contentType, string $expected): void {
    expect(resolve(Redactor::class)->body($body, $contentType))->toBe($expected);
})->with([
    'json as text' => ['{"token":"a"}', 'text/plain', '{"token":"[REDACTED]"}'],
    'xml as text' => ['  <password>p</password>', 'text/plain', '  <password>[REDACTED]</password>'],
    'untyped xml' => ['<password>p</password>', '', '<password>[REDACTED]</password>'],
    'html' => ['<input name="x" token="abc">', 'text/html', '<input name="x" token="[REDACTED]">'],
    'javascript' => ['var token = "abc";', 'application/javascript', 'var token = "abc";'],
    'invalid json' => ['{not json', 'application/json', '{not json'],
]);

it('redacts a large untyped form body', function (): void {
    $body = str_repeat('field=value&', 17000) . 'password=secret';

    expect(resolve(Redactor::class)->body($body, ''))
        ->toEndWith('&password=%5BREDACTED%5D')
        ->not->toContain('secret');
});

it('redacts form keys when any bracket segment is listed', function (): void {
    $body = 'password[new]=a&token%5B0%5D=b&auth[client_secret][value]=c&user[password]=d&user[name]=chris';

    expect(resolve(Redactor::class)->body($body, 'application/x-www-form-urlencoded'))
        ->toBe('password[new]=%5BREDACTED%5D&token%5B0%5D=%5BREDACTED%5D&auth[client_secret][value]=%5BREDACTED%5D&user[password]=%5BREDACTED%5D&user[name]=chris');
});

it('redacts the extended default lists', function (): void {
    $redactor = resolve(Redactor::class);

    expect($redactor->headers(['X-Auth-Token' => ['a'], 'X-Amz-Security-Token' => ['b'], 'X-Csrf-Token' => ['c']]))
        ->toBe(['X-Auth-Token' => ['[REDACTED]'], 'X-Amz-Security-Token' => ['[REDACTED]'], 'X-Csrf-Token' => ['[REDACTED]']])
        ->and($redactor->uri('https://s3.test/f?X-Amz-Signature=a&X-Amz-Credential=b&sig=c&signature=d&x=1'))
        ->toBe('https://s3.test/f?X-Amz-Signature=%5BREDACTED%5D&X-Amz-Credential=%5BREDACTED%5D&sig=%5BREDACTED%5D&signature=%5BREDACTED%5D&x=1')
        ->and($redactor->body('{"api_secret":"a","private_key":"b","secret_key":"c"}', 'application/json'))
        ->toBe('{"api_secret":"[REDACTED]","private_key":"[REDACTED]","secret_key":"[REDACTED]"}');
});

it('adds configured entries to the default lists', function (): void {
    config()->set('openobserve-logger.http.redact.headers', ['x-internal-secret']);
    config()->set('openobserve-logger.http.redact.body', ['card_number']);

    $redactor = resolve(Redactor::class);

    expect($redactor->headers(['Authorization' => ['a'], 'X-Internal-Secret' => ['b']]))
        ->toBe(['Authorization' => ['[REDACTED]'], 'X-Internal-Secret' => ['[REDACTED]']])
        ->and($redactor->body('{"password":"p","card_number":"4242"}', 'application/json'))
        ->toBe('{"password":"[REDACTED]","card_number":"[REDACTED]"}');
});

it('removes entries listed in redact_except case-insensitively', function (): void {
    config()->set('openobserve-logger.http.redact_except', ['headers' => ['Cookie'], 'query' => ['KEY'], 'body' => ['token']]);

    $redactor = resolve(Redactor::class);

    expect($redactor->headers(['Cookie' => ['a'], 'Authorization' => ['b']]))->toBe(['Cookie' => ['a'], 'Authorization' => ['[REDACTED]']])
        ->and($redactor->uri('https://maps.test/x?key=abc&api_key=def'))->toBe('https://maps.test/x?key=abc&api_key=%5BREDACTED%5D')
        ->and($redactor->body('{"token":"t","password":"p"}', 'application/json'))->toBe('{"token":"t","password":"[REDACTED]"}');
});

it('applies config changes made at runtime', function (): void {
    $redactor = resolve(Redactor::class);
    $before = $redactor->headers(['X-Later' => ['a']]);

    config()->set('openobserve-logger.http.redact.headers', ['x-later']);

    expect($before)->toBe(['X-Later' => ['a']])
        ->and($redactor->headers(['X-Later' => ['a']]))->toBe(['X-Later' => ['[REDACTED]']]);
});

it('redacts urls in location, content-location, referer and link headers', function (): void {
    $headers = resolve(Redactor::class)->headers([
        'Location' => ['https://user:pass@api.test/cb?code=1&access_token=abc'],
        'Content-Location' => ['/files/1?token=abc'],
        'Referer' => ['https://shop.test/a?key=k&b=2'],
        'Link' => ['<https://api.test/p?page=2&token=abc>; rel="next", <https://api.test/p?page=1&token=abc>; rel="prev"'],
        'X-Other' => ['https://api.test/p?token=abc'],
    ]);

    expect($headers)->toBe([
        'Location' => ['https://api.test/cb?code=1&access_token=%5BREDACTED%5D'],
        'Content-Location' => ['/files/1?token=%5BREDACTED%5D'],
        'Referer' => ['https://shop.test/a?key=%5BREDACTED%5D&b=2'],
        'Link' => ['<https://api.test/p?page=2&token=%5BREDACTED%5D>; rel="next", <https://api.test/p?page=1&token=%5BREDACTED%5D>; rel="prev"'],
        'X-Other' => ['https://api.test/p?token=abc'],
    ]);
});

it('keeps trailing punctuation outside redacted urls in messages', function (): void {
    expect(resolve(Redactor::class)->message('Failed (https://x.test/a?token=abc), retry https://x.test/b?key=k. Or https://x.test/c?sig=s!'))
        ->toBe('Failed (https://x.test/a?token=%5BREDACTED%5D), retry https://x.test/b?key=%5BREDACTED%5D. Or https://x.test/c?sig=%5BREDACTED%5D!');
});

it('redacts listed query pairs in urls that cannot be parsed', function (): void {
    expect(resolve(Redactor::class)->message('Failed https://u:p@x.test:99999/a?token=abc&b=1&api_key=k'))
        ->toBe('Failed https://x.test:99999/a?token=%5BREDACTED%5D&b=1&api_key=%5BREDACTED%5D');
});

it('redacts json bodies containing invalid utf-8', function (): void {
    $body = resolve(Redactor::class)->body("{\"password\":\"hunter2\",\"name\":\"Jos\xE9\"}", 'application/json');

    expect($body)->toBe("{\"password\":\"[REDACTED]\",\"name\":\"Jos\u{FFFD}\"}");
});

it('masks listed keys in json typed bodies that cannot be decoded', function (string $body, string $expected): void {
    expect(resolve(Redactor::class)->body($body, 'application/json'))->toBe($expected);
})->with([
    'truncated' => ['{"password":"hunter2"', '{"password":"[REDACTED]"'],
    'unterminated string' => ['{"Token": "abc', '{"Token": "[REDACTED]"'],
    'bare value' => ['{"api_key": 12345, "a":', '{"api_key": "[REDACTED]", "a":'],
    'escaped quotes' => ['{"secret":"a\"b","x":1,', '{"secret":"[REDACTED]","x":1,'],
    'too deep' => [str_repeat('[', 600) . '{"password":"hunter2"}' . str_repeat(']', 600), str_repeat('[', 600) . '{"password":"[REDACTED]"}' . str_repeat(']', 600)],
]);

it('keeps big integers exact when redacting json', function (): void {
    $json = '{"id":12345678901234567890,"ids":[-98765432109876543210,9223372036854775807],"label":"12345678901234567890","token":99999999999999999999,"f":1.5}';

    expect(resolve(Redactor::class)->body($json, 'application/json'))
        ->toBe('{"id":12345678901234567890,"ids":[-98765432109876543210,9223372036854775807],"label":"12345678901234567890","token":"[REDACTED]","f":1.5}');
});

it('stores a placeholder when the fallback mask cannot run', function (): void {
    $jit = ini_get('pcre.jit');
    $backtrackLimit = ini_get('pcre.backtrack_limit');
    ini_set('pcre.jit', '0');
    ini_set('pcre.backtrack_limit', '1');

    try {
        $body = resolve(Redactor::class)->body('{"password":"hunter2","a":"' . str_repeat('x', 100) . '"', 'application/json');
    } finally {
        ini_set('pcre.jit', (string) $jit);
        ini_set('pcre.backtrack_limit', (string) $backtrackLimit);
    }

    expect($body)->toBe('[body not redacted: too complex]');
});

it('masks listed keys in untyped text that is not json, form data or xml', function (string $body, string $expected): void {
    expect(resolve(Redactor::class)->body($body, 'text/plain'))->toBe($expected);
})->with([
    'truncated json' => ['{"password":"hunter2"', '{"password":"[REDACTED]"'],
    'key=value in a sentence' => ['sent Password=hunter2 and token=abc&x=1 ok', 'sent Password=[REDACTED] and token=[REDACTED]&x=1 ok'],
    'unlisted keys' => ['note: name=chris', 'note: name=chris'],
]);

it('redacts secrets in url fragments', function (): void {
    $redactor = resolve(Redactor::class);

    expect($redactor->uri('https://app.example.test/cb#access_token=xyz&id_token=abc&state=1'))
        ->toBe('https://app.example.test/cb#access_token=%5BREDACTED%5D&id_token=%5BREDACTED%5D&state=1')
        ->and($redactor->uri('https://app.example.test/docs#section-2'))->toBe('https://app.example.test/docs#section-2')
        ->and($redactor->message('Redirected to https://app.example.test/cb#access_token=xyz'))->toBe('Redirected to https://app.example.test/cb#access_token=%5BREDACTED%5D');
});

it('redacts secrets in the fragment of urls that cannot be parsed', function (): void {
    expect(resolve(Redactor::class)->uri('https:///cb#access_token=xyz&state=1'))->toBe('https:///cb#access_token=%5BREDACTED%5D&state=1');
});

it('sniffs untyped form bodies with bare keys in any position', function (): void {
    $redactor = resolve(Redactor::class);

    expect($redactor->body('flag&password=hunter2', 'text/plain'))->toBe('flag&password=%5BREDACTED%5D')
        ->and($redactor->body('a=1&flag&token=t', ''))->toBe('a=1&flag&token=%5BREDACTED%5D');
});

it('masks xml elements whose text is split by a comment', function (): void {
    expect(resolve(Redactor::class)->body('<login><password>hun<!-- c -->ter2</password><user>chris</user></login>', 'application/xml'))
        ->toBe('<login><password>[REDACTED]</password><user>chris</user></login>');
});
