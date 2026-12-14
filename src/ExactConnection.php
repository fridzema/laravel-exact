<?php

declare(strict_types=1);

namespace Fridzema\Exact;

use Fridzema\Exact\Errors\ErrorTranslator;
use Fridzema\Exact\Events\ExactDisconnected;
use Fridzema\Exact\Events\ExactRateLimited;
use Fridzema\Exact\Exceptions\ExactConfigurationException;
use Fridzema\Exact\Exceptions\ExactException;
use Fridzema\Exact\Exceptions\ExactNotConnectedException;
use Fridzema\Exact\Exceptions\ExactRateLimitedException;
use Fridzema\Exact\Exceptions\ExactTransportException;
use Fridzema\Exact\Http\PicqerClientFactory;
use Fridzema\Exact\Http\RequestContext;
use Fridzema\Exact\RateLimits\RateLimits;
use Fridzema\Exact\RateLimits\RateLimitStore;
use Fridzema\Exact\Tokens\CredentialLock;
use Fridzema\Exact\Tokens\TokenRefresher;
use Fridzema\Exact\Tokens\TokenRepository;
use Generator;
use InvalidArgumentException;
use Picqer\Financials\Exact\Connection;
use Picqer\Financials\Exact\Model;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Throwable;

/**
 * One Exact connection pointed at one division. The division of the connection, absolute
 * URLs and next-page links are checked up front, and every request is checked again just
 * before it leaves (guard()), whoever built it: this class, a picqer model or the raw
 * picqer connection.
 */
final class ExactConnection
{
    private ?Connection $client = null;

    private ?TokenRefresher $refresher = null;

    private readonly RequestContext $context;

    public function __construct(
        private readonly ConnectionConfig $config,
        private readonly ?int $division,
        private readonly PicqerClientFactory $clients,
        private readonly TokenRepository $tokens,
        private readonly ErrorTranslator $errors,
        private readonly RateLimitStore $rateLimits,
    ) {
        if ($division !== null && ! $config->allows($division)) {
            throw new ExactConfigurationException($config->refusal($division));
        }

        $this->context = new RequestContext;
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
     * The page of a sales invoice or credit note in Exact's web app, for an "Open in Exact"
     * link. Exact opens it for a person who is signed in and has access to the division.
     *
     * @param  string  $invoiceId  the InvoiceID (a GUID) of salesinvoice/SalesInvoices
     *
     * @throws ExactConfigurationException without a division
     */
    public function salesInvoiceUrl(string $invoiceId): string
    {
        if (preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $invoiceId) !== 1) {
            throw new InvalidArgumentException('An Exact InvoiceID is a GUID.');
        }

        return $this->webUrl('SlsEntrySalesInvoice.aspx', ['EntryID' => $invoiceId]);
    }

    /**
     * A page of Exact's web app in this division: {base_url}/docs/{page}?_Division_={division}.
     *
     * @param  string  $page  a page name such as SlsEntrySalesInvoice.aspx, without a path
     * @param  array<string, scalar>  $query
     *
     * @throws ExactConfigurationException without a division
     */
    public function webUrl(string $page, array $query = []): string
    {
        if (preg_match('/^[A-Za-z0-9_]+\.aspx$/', $page) !== 1) {
            throw new InvalidArgumentException("\"{$page}\" is not a page name of Exact's web app.");
        }

        $query = ['_Division_' => $this->divisionNumber(), ...$query];

        return $this->config->baseUrl.'/docs/'.$page.'?'.http_build_query($query, '', '&', PHP_QUERY_RFC3986);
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

        return $this->call(fn (Connection $picqer): array => $this->rows($picqer->get($url, $query)));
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
        $seen = [];

        while ($url !== null) {
            $seen[$url] = true;

            [$rows, $next] = $this->call(static function (Connection $picqer) use ($url, $query): array {
                self::forgetNextLink($picqer);
                $rows = $picqer->get($url, $query);

                return [$rows, $picqer->nextUrl];
            });
            $query = [];

            if (! is_array($rows) || ! array_is_list($rows)) {
                throw new ExactTransportException('Exact answered a page request with something other than a collection.');
            }

            if (is_string($next) && isset($seen[$next])) {
                throw new ExactTransportException('Exact sent the same next-page link twice.');
            }

            $url = is_string($next) ? $this->checkedAbsoluteUrl($next, $this->config->baseUrl.'/api/v1/') : null;

            // One yield per row, so keys keep counting up across pages.
            foreach ($rows as $row) {
                yield is_array($row) ? $this->trimCodes($row) : $row;
            }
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

        return $this->call(fn (Connection $picqer): array => $this->rows($picqer->post($url, self::json($body))));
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

        return $this->call(fn (Connection $picqer): array => $this->rows($picqer->put($url, self::json($body))));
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
     *
     * @throws ExactConfigurationException when the connection has no division
     * @throws ExactNotConnectedException when the connection has no usable tokens
     */
    public function picqer(): Connection
    {
        $this->divisionNumber();

        $picqer = $this->client();
        $this->refresher()->load($picqer);

        return $picqer;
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
        $picqer = null;
        // A frame of its own, so a nested call cannot change what this one reports.
        $this->context->begin();

        try {
            $picqer = $this->client();
            $this->refresher()->load($picqer);

            return $callback($picqer);
        } catch (Throwable $exception) {
            if ($this->errors->isInvalidGrant($exception) && $picqer instanceof Connection) {
                $this->markRefusedTokenDisconnected($picqer->getRefreshToken());
            }

            $translated = $this->errors->translate($exception, $this->config->name, $this->context);

            if ($translated instanceof ExactRateLimitedException) {
                ExactRateLimited::dispatch($this->config->name, $this->division, $translated->retryAt, $translated->limit);
            }

            throw $translated;
        } finally {
            $this->context->end();
        }
    }

    /**
     * Mark the connection disconnected after Exact refused $refused, unless the stored pair
     * has changed since: a reconnect or another worker's refresh must not be marked lost.
     */
    private function markRefusedTokenDisconnected(mixed $refused): void
    {
        $name = $this->config->name;

        $marked = rescue(fn (): bool => CredentialLock::run($name, function () use ($name, $refused): bool {
            $stored = $this->tokens->get($name);

            if ($stored === null || $stored->isDisconnected() || $stored->refreshToken !== $refused) {
                return false;
            }

            $this->tokens->markDisconnected($name, 'invalid_grant: Exact no longer accepts the refresh token.');

            return true;
        }), false);

        if ($marked === true) {
            ExactDisconnected::dispatch($name, 'invalid_grant');
        }
    }

    /**
     * Refresh the token pair when the access token has expired, or always with $force.
     * Without $force, a pair another worker refreshed a moment ago is used as it is.
     *
     * @return bool whether this call stored a new token pair
     *
     * @throws ExactException
     */
    public function refresh(bool $force = false): bool
    {
        return $this->call(function (Connection $picqer) use ($force): bool {
            $before = $this->refresher()->refreshes();

            if ($force) {
                $this->refresher()->forceNextRefresh();
                $picqer->setTokenExpires(0);
            }

            $picqer->checkOrAcquireAccessToken();

            return $this->refresher()->refreshes() > $before;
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

        $client->setClient($this->clients->make(
            function (ResponseInterface $response, RequestInterface $request): void {
                $division = $this->requestDivision($request) ?? $this->division;

                if (is_int($division)) {
                    // Best effort: a cache outage must not turn a successful call into an error.
                    rescue(fn () => $this->rateLimits->record($this->config->name, $division, $response));
                }
            },
            function (RequestInterface $request): void {
                // Token requests belong to the credential acquisition that started them.
                if (! self::isTokenRequest($request)) {
                    $this->context->requesting();
                }

                $this->guard($request);
            },
            config('exact.sequential_requests', true) === false ? null : $this->config->sequenceKey(),
            function (RequestInterface $request): void {
                if (! self::isTokenRequest($request)) {
                    $this->context->dispatched();
                }
            },
        ));
        $this->refresher()->attach($client);

        // Tokens are loaded by call() and picqer() before every use.
        return $this->client = $client;
    }

    /**
     * The last check before a request leaves, whoever built it: this package, a picqer
     * model, or code holding the raw picqer connection. Only this connection's Exact
     * host is called, and only allowed divisions.
     *
     * @throws ExactConfigurationException
     */
    private function guard(RequestInterface $request): void
    {
        $uri = $request->getUri();
        $base = parse_url($this->config->baseUrl);
        $scheme = is_array($base) ? ($base['scheme'] ?? '') : '';
        $host = is_array($base) ? ($base['host'] ?? '') : '';
        $port = is_array($base) ? ($base['port'] ?? null) : null;

        if (strcasecmp($uri->getScheme(), $scheme) !== 0 || strcasecmp($uri->getHost(), $host) !== 0 || $uri->getPort() !== $port) {
            throw new ExactConfigurationException("Exact connection \"{$this->config->name}\" only calls {$this->config->baseUrl}.");
        }

        if (self::isTokenRequest($request) || self::namesNoDivision($uri->getPath())) {
            return;
        }

        $division = $this->requestDivision($request);

        if ($division === null) {
            if ($this->config->restrictsDivisions()) {
                throw new ExactConfigurationException("Exact connection \"{$this->config->name}\" restricts divisions and refuses {$uri->getPath()}, which names no division.");
            }

            return;
        }

        if (! $this->config->allows($division)) {
            throw new ExactConfigurationException($this->config->refusal($division));
        }
    }

    /**
     * The division a request is for: in the REST path (beta paths included), or in the
     * _Division_ parameter of picqer's XML and file addresses.
     */
    private function requestDivision(RequestInterface $request): ?int
    {
        $uri = $request->getUri();

        if (preg_match('#^/api/v1/(?:beta/)?(\d+)(?:/|$)#', $uri->getPath(), $match) === 1) {
            return (int) $match[1];
        }

        parse_str($uri->getQuery(), $query);

        foreach ($query as $key => $value) {
            if (strcasecmp((string) $key, '_Division_') === 0 && is_string($value) && ctype_digit($value)) {
                return (int) $value;
            }
        }

        return null;
    }

    private static function isTokenRequest(RequestInterface $request): bool
    {
        return $request->getUri()->getPath() === '/api/oauth2/token';
    }

    /**
     * REST endpoints that belong to the user rather than to a division.
     */
    private static function namesNoDivision(string $path): bool
    {
        return preg_match('#^/api/v1/(?:current/|system/Users(?:$|[(/?]))#', $path) === 1;
    }

    private function refresher(): TokenRefresher
    {
        return $this->refresher ??= new TokenRefresher($this->config->name, $this->tokens, $this->context);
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
            throw new ExactConfigurationException($this->config->refusal((int) $segment));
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
     * picqer keeps the next-page link of an earlier answer when a later answer has none,
     * such as a 204.
     */
    private static function forgetNextLink(Connection $picqer): void
    {
        $picqer->nextUrl = null;
    }

    /**
     * @return array<mixed>
     */
    private function rows(mixed $result): array
    {
        return is_array($result) ? $this->trimCodes($result) : [];
    }

    /**
     * Exact pads some codes with spaces up to their field width ("20 " for VAT code 20). With
     * exact.trim_codes on (the default) the trailing spaces of every string in a field named
     * Code or ending in Code are removed, in expanded rows too. Other text stays as it is.
     *
     * @param  array<mixed>  $row
     * @return array<mixed>
     */
    private function trimCodes(array $row): array
    {
        if (config('exact.trim_codes', true) === false) {
            return $row;
        }

        foreach ($row as $key => $value) {
            if (is_array($value)) {
                $row[$key] = $this->trimCodes($value);
            } elseif (is_string($value) && is_string($key) && str_ends_with($key, 'Code')) {
                $row[$key] = rtrim($value, ' ');
            }
        }

        return $row;
    }

    /**
     * @param  array<string, mixed>  $body
     */
    private static function json(array $body): string
    {
        return json_encode($body, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }
}
