<?php

declare(strict_types=1);

namespace Fridzema\Exact\Testing;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Support\Facades\Http;

/**
 * Fake Exact answers for Http::fake(), in Exact's JSON envelope.
 *
 *     Http::fake(['*crm/Accounts*' => ExactResponse::results([['ID' => '...']])]);
 */
final class ExactResponse
{
    /**
     * A page of a collection. Pass $next to make lazy() ask for another page.
     *
     * @param  list<array<string, mixed>>  $rows
     */
    public static function results(array $rows, ?string $next = null): PromiseInterface
    {
        return Http::response(...self::page($rows, $next));
    }

    /**
     * The same page as arguments for Http::fakeSequence()->push(...).
     *
     * @param  list<array<string, mixed>>  $rows
     * @return array{0: array<string, mixed>, 1: int, 2: array<string, string>}
     */
    public static function page(array $rows, ?string $next = null): array
    {
        $d = ['results' => $rows];

        if ($next !== null) {
            $d['__next'] = $next;
        }

        return [['d' => $d], 200, []];
    }

    /**
     * One entity, as Exact returns it for a GET by key or a POST.
     *
     * @param  array<string, mixed>  $row
     */
    public static function single(array $row, int $status = 200): PromiseInterface
    {
        return Http::response(['d' => $row], $status);
    }

    /**
     * An error with Exact's message envelope. Exact sends validation errors as 400 or 500.
     */
    public static function error(string $message, int $status = 400): PromiseInterface
    {
        return Http::response(['error' => ['code' => '', 'message' => ['lang' => '', 'value' => $message]]], $status);
    }

    /**
     * A 429 for the minute limit. Like Exact, it sends only the minute headers.
     */
    public static function rateLimited(?CarbonInterface $resetAt = null): PromiseInterface
    {
        $resetAt ??= CarbonImmutable::now()->addMinute()->startOfMinute();

        return Http::response('', 429, [
            'X-RateLimit-Minutely-Limit' => '60',
            'X-RateLimit-Minutely-Remaining' => '0',
            'X-RateLimit-Minutely-Reset' => (string) $resetAt->getTimestampMs(),
        ]);
    }
}
