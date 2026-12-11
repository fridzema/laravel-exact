<?php

declare(strict_types=1);

namespace Fridzema\Exact;

use Fridzema\Exact\Errors\ErrorTranslator;
use Fridzema\Exact\Events\ExactDisconnected;
use Fridzema\Exact\Events\ExactRateLimited;
use Fridzema\Exact\Exceptions\ExactConfigurationException;
use Fridzema\Exact\Exceptions\ExactException;
use Fridzema\Exact\Exceptions\ExactRateLimitedException;
use Fridzema\Exact\Http\PicqerClientFactory;
use Fridzema\Exact\RateLimits\RateLimits;
use Fridzema\Exact\RateLimits\RateLimitStore;
use Fridzema\Exact\Tokens\TokenRefresher;
use Fridzema\Exact\Tokens\TokenRepository;
use Generator;
use Picqer\Financials\Exact\Connection;
use Picqer\Financials\Exact\Model;
use Psr\Http\Message\ResponseInterface;
use Throwable;

/**
 * One Exact connection pointed at one division. Every call is checked against the
 * connection's allowed divisions before it is sent.
 */
final class ExactConnection
{
    private ?Connection $client = null;

    private ?TokenRefresher $refresher = null;

    public function __construct(
        private readonly ConnectionConfig $config,
        private readonly ?int $division,
        private readonly PicqerClientFactory $clients,
        private readonly TokenRepository $tokens,
        private readonly ErrorTranslator $errors,
        private readonly RateLimitStore $rateLimits,
    ) {
        if ($division !== null && ! $config->allows($division)) {
            throw new ExactConfigurationException("Exact division {$division} is not allowed for connection \"{$config->name}\".");
        }
    }

    /**
     * The same connection, pointed at another division.
     */
    public function division(int $division): self
    {
        return new self($this->config, $division, $this->clients, $this->tokens, $this->errors, $this->rateLimits);
    }

    public function name(): string
    {
        return $this->config->name;
    }

    public function config(): ConnectionConfig
    {
        return $this->config;
    }

    public function divisionNumber(): int
    {
        return $this->division ?? throw new ExactConfigurationException(
            "Exact connection \"{$this->config->name}\" has no division; pass one with ->division()."
        );
    }

    /**
     * One page of a collection as a list of rows, or one entity as a row.
     *
     * @param  array<string, scalar>  $query  OData options such as $select and $filter
     * @return array<mixed>
     *
     * @throws ExactException
     */
    public function get(string $path, array $query = []): array
    {
        $url = $this->url($path);

        return $this->call(fn (Connection $picqer): array => self::rows($picqer->get($url, $query)));
    }

    /**
     * Every row of a collection, following Exact's __next links page by page.
     *
     * @param  array<string, scalar>  $query
     * @return Generator<int, mixed>
     *
     * @throws ExactException
     */
    public function lazy(string $path, array $query = []): Generator
    {
        $url = $this->url($path);

        while ($url !== null) {
            [$rows, $url] = $this->call(fn (Connection $picqer): array => [
                self::rows($picqer->get($url, $query)),
                $picqer->nextUrl,
            ]);
            $query = [];

            yield from $rows;
        }
    }

    /**
     * @param  array<string, mixed>  $body
     * @return array<mixed> the created row
     *
     * @throws ExactException
     */
    public function post(string $path, array $body): array
    {
        $url = $this->writePath($path);

        return $this->call(fn (Connection $picqer): array => self::rows($picqer->post($url, self::json($body))));
    }

    /**
     * @param  array<string, mixed>  $body
     * @return array<mixed> Exact answers an update with 204, so usually empty
     *
     * @throws ExactException
     */
    public function put(string $path, array $body): array
    {
        $url = $this->writePath($path);

        return $this->call(fn (Connection $picqer): array => self::rows($picqer->put($url, self::json($body))));
    }

    /**
     * @throws ExactException
     */
    public function delete(string $path): void
    {
        $url = $this->writePath($path);

        $this->call(fn (Connection $picqer): mixed => $picqer->delete($url));
    }

    /**
     * A picqer model bound to this connection and division. Calls made through the model
     * are not translated; wrap them in call() to get this package's exceptions.
     *
     * @template T of Model
     *
     * @param  class-string<T>  $class
     * @return T
     */
    public function model(string $class): Model
    {
        return new $class($this->picqer());
    }

    /**
     * The picqer connection behind this one, for anything this package does not wrap.
     */
    public function picqer(): Connection
    {
        $this->divisionNumber();

        return $this->client();
    }

    /**
     * Run a callback against the picqer connection with fresh tokens, and translate what
     * it throws into this package's exceptions.
     *
     * @template T
     *
     * @param  callable(Connection): T  $callback
     * @return T
     *
     * @throws ExactException
     */
    public function call(callable $callback): mixed
    {
        try {
            $picqer = $this->client();
            $this->refresher()->load($picqer);

            return $callback($picqer);
        } catch (Throwable $exception) {
            if ($this->errors->isInvalidGrant($exception)) {
                $this->tokens->markDisconnected($this->config->name, 'invalid_grant: '.$exception->getMessage());
                ExactDisconnected::dispatch($this->config->name, 'invalid_grant');
            }

            $translated = $this->errors->translate($exception, $this->config->name);

            if ($translated instanceof ExactRateLimitedException && $this->division !== null) {
                ExactRateLimited::dispatch($this->config->name, $this->division, $translated->retryAt, $translated->limit);
            }

            throw $translated;
        }
    }

    /**
     * Refresh the token pair now, even when it has not expired.
     *
     * @throws ExactException
     */
    public function refresh(): void
    {
        $this->call(function (Connection $picqer): void {
            $this->refresher()->forceNextRefresh();
            $picqer->setTokenExpires(0);
            $picqer->checkOrAcquireAccessToken();
        });
    }

    /**
     * The last known rate limits of this division.
     */
    public function rateLimits(): RateLimits
    {
        return $this->rateLimits->get($this->config->name, $this->divisionNumber());
    }

    private function client(): Connection
    {
        if ($this->client instanceof Connection) {
            return $this->client;
        }

        $client = new Connection;
        $client->setBaseUrl($this->config->baseUrl);
        $client->setExactClientId($this->config->clientId);
        $client->setExactClientSecret($this->config->clientSecret);
        $client->setRedirectUrl($this->config->redirectUri);
        $client->setWaitOnMinutelyRateLimitHit(false);

        if ($this->division !== null) {
            $client->setDivision($this->division);
        }

        $division = $this->division;
        $client->setClient($this->clients->make(function (ResponseInterface $response) use ($division): void {
            if ($division !== null) {
                // Best effort: a cache outage must not turn a successful call into an error.
                rescue(fn () => $this->rateLimits->record($this->config->name, $division, $response));
            }
        }));
        $this->refresher()->attach($client);

        $stored = $this->tokens->get($this->config->name);

        if ($stored !== null) {
            $client->setAccessToken($stored->accessToken);
            $client->setRefreshToken($stored->refreshToken);
            $client->setTokenExpires($stored->expiresAt->getTimestamp());
        }

        return $this->client = $client;
    }

    private function refresher(): TokenRefresher
    {
        return $this->refresher ??= new TokenRefresher($this->config->name, $this->tokens);
    }

    /**
     * The absolute URL of an API path. Absolute URLs also stop picqer from returning a
     * one-row collection as a bare row.
     */
    private function url(string $path): string
    {
        $path = ltrim($path, '/');

        $api = $this->config->baseUrl.'/api/v1/';

        if (preg_match('#^https?://#i', $path) === 1) {
            return $this->checkedAbsoluteUrl($path, $api);
        }

        if (str_starts_with($path, 'current/')) {
            return $api.$path;
        }

        if (str_contains($path, '{division}')) {
            return $api.str_replace('{division}', (string) $this->divisionNumber(), $path);
        }

        return $api.$this->divisionNumber().'/'.$path;
    }

    /**
     * An absolute URL is only sent when it points at this connection's Exact API and at
     * an allowed division, so neither the token nor a request can leave that boundary.
     */
    private function checkedAbsoluteUrl(string $url, string $api): string
    {
        if (strncasecmp($url, $api, strlen($api)) !== 0) {
            throw new ExactConfigurationException("Exact connection \"{$this->config->name}\" only calls URLs under {$api}.");
        }

        $segment = explode('/', substr($url, strlen($api)), 2)[0];

        if ($segment === 'current') {
            return $url;
        }

        if (! ctype_digit($segment)) {
            throw new ExactConfigurationException("The Exact URL {$url} names no division.");
        }

        if (! $this->config->allows((int) $segment)) {
            throw new ExactConfigurationException("Exact division {$segment} is not allowed for connection \"{$this->config->name}\".");
        }

        return $url;
    }

    /**
     * picqer prefixes write paths with the API URL and the division itself; check the
     * division against the allow-list first.
     */
    private function writePath(string $path): string
    {
        $this->divisionNumber();

        return ltrim($path, '/');
    }

    /**
     * @return array<mixed>
     */
    private static function rows(mixed $result): array
    {
        return is_array($result) ? $result : [];
    }

    /**
     * @param  array<string, mixed>  $body
     */
    private static function json(array $body): string
    {
        return json_encode($body, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }
}
