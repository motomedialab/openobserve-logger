<?php

declare(strict_types=1);

use Monolog\Level;
use Monolog\LogRecord;
use Motomedialab\OpenObserveLogger\Formatters\OpenObserveFormatter;

function logRecord(string $message = 'hello', array $context = [], array $extra = []): LogRecord
{
    return new LogRecord(new DateTimeImmutable('2026-01-02 03:04:05.123456'), 'audit', Level::Warning, $message, $context, $extra);
}

it('formats a record as an openobserve document', function (): void {
    $document = (new OpenObserveFormatter())->format(logRecord(context: ['order_id' => 5], extra: ['uid' => 'abc']));

    expect($document)->toBe([
        'order_id' => 5,
        '_timestamp' => (int) (new DateTimeImmutable('2026-01-02 03:04:05.123456'))->format('Uu'),
        'level' => 'WARNING',
        'message' => 'hello',
        'extra' => ['uid' => 'abc'],
        'channel' => 'audit',
    ]);
});

it('adds the configured fields and lets the context override them', function (): void {
    $document = (new OpenObserveFormatter(['team' => 'payments', 'region' => 'eu']))->format(logRecord(context: ['region' => 'us']));

    expect($document)->toMatchArray(['team' => 'payments', 'region' => 'us']);
});

it('never lets the fields or context override the fixed fields', function (): void {
    $fixed = ['_timestamp' => 1, 'level' => 'x', 'message' => 'fake', 'extra' => 'x', 'channel' => 'fake'];

    $document = (new OpenObserveFormatter($fixed))->format(logRecord(context: $fixed));

    expect($document)->toMatchArray(['level' => 'WARNING', 'message' => 'hello', 'extra' => [], 'channel' => 'audit'])
        ->and($document['_timestamp'])->toBeGreaterThan(1_000_000_000_000_000);
});

it('nests the context under the context key', function (): void {
    $document = (new OpenObserveFormatter(['team' => 'payments'], 'context'))->format(logRecord(context: ['order_id' => 5, 'team' => 'other']));

    expect($document)->toMatchArray(['team' => 'payments', 'context' => ['order_id' => 5, 'team' => 'other']])
        ->and($document)->not->toHaveKey('order_id');
});

it('leaves out the context key when there is no context', function (): void {
    expect((new OpenObserveFormatter(contextKey: 'context'))->format(logRecord()))->not->toHaveKey('context');
});

it('spreads the context when the context key is empty', function (): void {
    expect((new OpenObserveFormatter(contextKey: ''))->format(logRecord(context: ['order_id' => 5])))->toHaveKey('order_id', 5);
});

it('formats a batch of records', function (): void {
    $documents = (new OpenObserveFormatter())->formatBatch([logRecord('a'), logRecord('b')]);

    expect(array_column($documents, 'message'))->toBe(['a', 'b']);
});
