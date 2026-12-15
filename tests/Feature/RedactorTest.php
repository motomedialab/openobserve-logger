<?php

declare(strict_types=1);

use Motomedialab\OpenObserveLogger\Http\Redactor;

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

it('returns other content types unchanged', function (): void {
    expect(resolve(Redactor::class)->body('token=abc', 'text/plain'))->toBe('token=abc');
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
