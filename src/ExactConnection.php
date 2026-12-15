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
use Fridzema\Exact\Http\Endpoint;
use Fridzema\Exact\Http\EndpointKind;
use Fridzema\Exact\Http\PicqerClientFactory;
use Fridzema\Exact\Http\RequestContext;
use Fridzema\Exact\RateLimits\RateLimits;
use Fridzema\Exact\RateLimits\RateLimitStore;
use Fridzema\Exact\Tokens\CredentialLock;
use Fridzema\Exact\Tokens\TokenRefresher;
use Fridzema\Exact\Tokens\TokenRepository;
use Generator;
use GuzzleHttp\Psr7\Uri;
use InvalidArgumentException;
use LogicException;
use Picqer\Financials\Exact\Connection;
use Picqer\Financials\Exact\Model;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\UriInterface;
use Throwable;

/**
 * One Exact connection pointed at one division. The division of the connection, absolute
 * URLs and next-page links are checked up front, and every request is checked again just
 * before it leaves (guard()), whoever built it: this class, a picqer model or the raw
 * picqer connection.
 */
final class ExactConnection
{
    /** The client consumers get from picqer(), call() and model(). */
    private ?Connection $exposed = null;

    private ?TokenRefresher $exposedRefresher = null;

    /** The client of this class's own operations; consumers never receive it. */
    private ?Connection $wrapper = null;

    private ?TokenRefresher $wrapperRefresher = null;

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
        if (preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/i', $invoiceId) !== 1) {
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
        if (preg_match('/^[A-Za-z0-9_]+\.aspx\z/', $page) !== 1) {
            throw new InvalidArgumentException("\"{$page}\" is not a page name of Exact's web app.");
        }

        foreach (array_keys($query) as $key) {
            if (strcasecmp($key, '_Division_') === 0) {
                throw new InvalidArgumentException('The division of a web link is the connection\'s own.');
            }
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

        return $this->run($this->wrapperClient(), fn (Connection $picqer): array => $this->rows($picqer->get($url, $query)));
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

            [$rows, $next] = $this->run($this->wrapperClient(), static function (Connection $picqer) use ($url, $query): array {
                self::forgetNextLink($picqer);
                $rows = $picqer->get($url, $query);

                return [$rows, $picqer->nextUrl];
            });
            $query = [];

            if (! is_array($rows) || ! array_is_list($rows)) {
                throw new ExactTransportException('Exact answered a page request with something other than a collection.');
            }

            // One yield per row, so keys keep counting up across pages. The rows go out
            // before the next link is judged, so a refusal never costs the page in hand.
            foreach ($rows as $row) {
                yield is_array($row) ? $this->trimCodes($row) : $row;
            }

            if (is_string($next) && isset($seen[$next])) {
                throw new ExactTransportException('Exact sent the same next-page link twice.');
            }

            $url = is_string($next) ? $this->checkedAbsolute($next) : null;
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

        return $this->run($this->wrapperClient(), function (Connection $picqer) use ($url, $body): array {
            $picqer->setDivision($this->divisionNumber());

            return $this->rows($picqer->post($url, self::json($body)));
        });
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

        return $this->run($this->wrapperClient(), function (Connection $picqer) use ($url, $body): array {
            $picqer->setDivision($this->divisionNumber());

            return $this->rows($picqer->put($url, self::json($body)));
        });
    }

    /**
     * @throws ExactException
     */
    public function delete(string $path): void
    {
        $url = $this->writePath($path);

        $this->run($this->wrapperClient(), function (Connection $picqer) use ($url): mixed {
            $picqer->setDivision($this->divisionNumber());

            return $picqer->delete($url);
        });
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

        $picqer = $this->exposedClient();
        $this->refresherOf($picqer)->load($picqer);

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
        return $this->run($this->exposedClient(), $callback);
    }

    /**
     * @template T
     *
     * @param  callable(Connection): T  $callback
     * @return T
     *
     * @throws ExactException
     */
    private function run(Connection $picqer, callable $callback): mixed
    {
        // A frame of its own, so a nested call cannot change what this one reports.
        $this->context->begin();

        try {
            $this->refresherOf($picqer)->load($picqer);

            return $callback($picqer);
        } catch (Throwable $exception) {
            if ($this->errors->isInvalidGrant($exception)) {
                $this->markRefusedTokenDisconnected($picqer->getRefreshToken());
            }

            $translated = $this->errors->translate($exception, $this->config->name, $this->context);

            // A nested run() already reported the exception it hands back through translate().
            if ($translated instanceof ExactRateLimitedException && ! self::inChain($exception, $translated)) {
                $request = $this->errors->failedRequest($exception);
                $division = $request instanceof RequestInterface ? Endpoint::tryParse($request->getUri())?->division : null;

                ExactRateLimited::dispatch($this->config->name, $division, $translated->retryAt, $translated->limit);
            }

            throw $translated;
        } finally {
            $this->context->end();
        }
    }

    /**
     * Whether $exception is $needle or wraps it.
     */
    private static function inChain(Throwable $exception, Throwable $needle): bool
    {
        for ($current = $exception; $current !== null; $current = $current->getPrevious()) {
            if ($current === $needle) {
                return true;
            }
        }

        return false;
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
     * Refresh the token pair when the access token has expired. $force also replaces a
     * pair that has not expired, but only once Exact accepts a new one for it: from 570
     * seconds after it was issued (TokenRefresher::MIN_SECONDS_BETWEEN_PAIRS). A younger
     * pair, such as one another worker refreshed a moment ago, is used as it is.
     *
     * @return bool whether this call stored a new token pair
     *
     * @throws ExactException
     */
    public function refresh(bool $force = false): bool
    {
        return $this->run($this->wrapperClient(), function (Connection $picqer) use ($force): bool {
            $refresher = $this->refresherOf($picqer);
            $before = $refresher->refreshes();

            if ($force) {
                // Makes picqer enter its refresh path, where the refresher decides whether
                // the stored pair may be replaced yet.
                $refresher->forceNextRefresh();
                $picqer->setTokenExpires(0);
            }

            $picqer->checkOrAcquireAccessToken();

            return $refresher->refreshes() > $before;
        });
    }

    /**
     * The last known rate limits of this division.
     */
    public function rateLimits(): RateLimits
    {
        return $this->rateLimits->get($this->config->name, $this->divisionNumber());
    }

    private function exposedClient(): Connection
    {
        if ($this->exposed instanceof Connection) {
            return $this->exposed;
        }

        $this->exposedRefresher = $this->newRefresher();

        return $this->exposed = $this->makeClient($this->exposedRefresher);
    }

    /**
     * Each client has a refresher of its own, so the state of one credential acquisition
     * (lock, the token it replaces) cannot leak into the other. They coordinate through
     * the credential lock and the token store, like two workers.
     */
    private function wrapperClient(): Connection
    {
        if ($this->wrapper instanceof Connection) {
            return $this->wrapper;
        }

        $this->wrapperRefresher = $this->newRefresher();

        return $this->wrapper = $this->makeClient($this->wrapperRefresher);
    }

    private function refresherOf(Connection $picqer): TokenRefresher
    {
        $refresher = $picqer === $this->wrapper ? $this->wrapperRefresher : $this->exposedRefresher;

        return $refresher ?? throw new LogicException('An Exact client has no token refresher.');
    }

    private function newRefresher(): TokenRefresher
    {
        return new TokenRefresher($this->config->name, $this->tokens, $this->context);
    }

    private function makeClient(TokenRefresher $refresher): Connection
    {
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
                // Only the division the request was sent to: a request without one has no counters.
                $division = Endpoint::tryParse($request->getUri())?->division;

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
        $refresher->attach($client);

        // Tokens are loaded by run() and picqer() before every use.
        return $client;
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

        if (! $this->isOwnHost($uri)) {
            throw new ExactConfigurationException("Exact connection \"{$this->config->name}\" only calls its own Exact host.");
        }

        $endpoint = Endpoint::parse($uri);

        if ($endpoint->kind === EndpointKind::Token || $endpoint->kind === EndpointKind::User) {
            return;
        }

        if ($endpoint->division === null) {
            if ($this->config->restrictsDivisions()) {
                throw new ExactConfigurationException("Exact connection \"{$this->config->name}\" restricts divisions and refuses a request that names no division.");
            }

            return;
        }

        if (! $this->config->allows($endpoint->division)) {
            throw new ExactConfigurationException($this->config->refusal($endpoint->division));
        }
    }

    /**
     * Whether an address is on this connection's Exact host: same scheme, host and port,
     * and nobody's credentials in front of the host.
     */
    private function isOwnHost(UriInterface $uri): bool
    {
        $base = new Uri($this->config->baseUrl);

        return $uri->getUserInfo() === ''
            && strcasecmp($uri->getScheme(), $base->getScheme()) === 0
            && strcasecmp($uri->getHost(), $base->getHost()) === 0
            && $uri->getPort() === $base->getPort();
    }

    private static function isTokenRequest(RequestInterface $request): bool
    {
        return Endpoint::tryParse($request->getUri())?->kind === EndpointKind::Token;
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
            return $this->checkedAbsolute($path);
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
     * The refusal says why, never where.
     */
    private function checkedAbsolute(string $url): string
    {
        try {
            $uri = new Uri($url);
        } catch (InvalidArgumentException) {
            throw new ExactConfigurationException("Exact connection \"{$this->config->name}\" only calls URLs under its own Exact API.");
        }

        $endpoint = $this->isOwnHost($uri) ? Endpoint::parse($uri) : null;

        if ($endpoint === null || ! in_array($endpoint->kind, [EndpointKind::Rest, EndpointKind::Beta, EndpointKind::User], true)) {
            throw new ExactConfigurationException("Exact connection \"{$this->config->name}\" only calls URLs under its own Exact API.");
        }

        if ($endpoint->division !== null && ! $this->config->allows($endpoint->division)) {
            throw new ExactConfigurationException($this->config->refusal($endpoint->division));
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
