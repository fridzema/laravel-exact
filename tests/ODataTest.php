<?php

declare(strict_types=1);

use Fridzema\Exact\Support\OData;

it('quotes a string and doubles single quotes', function (string $value, string $expected) {
    expect(OData::string($value))->toBe($expected);
})->with([
    'plain' => ['1001', "'1001'"],
    'apostrophe' => ["O'Brien", "'O''Brien'"],
    'empty' => ['', "''"],
    'several quotes' => ["a'b'c''d", "'a''b''c''''d'"],
]);

it('wraps a valid guid', function (string $value) {
    expect(OData::guid($value))->toBe("guid'{$value}'");
})->with([
    'lowercase' => ['2f0c1a9e-3b4d-4e5f-8a6b-7c8d9e0f1a2b'],
    'uppercase' => ['2F0C1A9E-3B4D-4E5F-8A6B-7C8D9E0F1A2B'],
]);

it('rejects anything that is not a canonical guid', function (string $value) {
    expect(fn () => OData::guid($value))->toThrow(InvalidArgumentException::class);
})->with([
    'injection' => ["x' or 1 eq 1"],
    'empty' => [''],
    'braces' => ['{2f0c1a9e-3b4d-4e5f-8a6b-7c8d9e0f1a2b}'],
    'trailing newline' => ["2f0c1a9e-3b4d-4e5f-8a6b-7c8d9e0f1a2b\n"],
    'surrounding spaces' => [' 2f0c1a9e-3b4d-4e5f-8a6b-7c8d9e0f1a2b '],
]);
