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
use Picqer\Financials\Exact\Connection;
use Psr\Http\Message\ResponseInterface;
use Throwable;

/**
 * One Exact connection pointed at one division. Every call made through it is checked
 * against the connection's allowed divisions first.
 */
final class ExactConnection
{
    private ?Connection $picqer = null;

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
     * The picqer connection behind this one, for anything this package does not wrap.
     */
    public function picqer(): Connection
    {
        if ($this->picqer instanceof Connection) {
            return $this->picqer;
        }

        $picqer = new Connection;
        $picqer->setBaseUrl($this->config->baseUrl);
        $picqer->setExactClientId($this->config->clientId);
        $picqer->setExactClientSecret($this->config->clientSecret);
        $picqer->setRedirectUrl($this->config->redirectUri);
        $division = $this->divisionNumber();
        $picqer->setDivision($division);
        $picqer->setClient($this->clients->make(function (ResponseInterface $response) use ($division): void {
            $this->rateLimits->record($this->config->name, $division, $response);
        }));
        $this->refresher()->attach($picqer);

        $stored = $this->tokens->get($this->config->name);
        if ($stored !== null) {
            $picqer->setAccessToken($stored->accessToken);
            $picqer->setRefreshToken($stored->refreshToken);
            $picqer->setTokenExpires($stored->expiresAt->getTimestamp());
        }

        return $this->picqer = $picqer;
    }

    /**
     * Run a callback against the picqer connection with fresh tokens, and translate
     * whatever it throws into one of this package's exceptions.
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
            $picqer = $this->picqer();
            $this->refresher()->load($picqer);

            return $callback($picqer);
        } catch (Throwable $exception) {
            if ($this->errors->isInvalidGrant($exception)) {
                $this->tokens->markDisconnected($this->config->name, 'invalid_grant: '.$exception->getMessage());
                ExactDisconnected::dispatch($this->config->name, 'invalid_grant');
            }

            $translated = $this->errors->translate($exception, $this->config->name);

            if ($translated instanceof ExactRateLimitedException) {
                ExactRateLimited::dispatch($this->config->name, $this->divisionNumber(), $translated->retryAt, $translated->limit);
            }

            throw $translated;
        }
    }

    /**
     * The last known rate limits of this division.
     */
    public function rateLimits(): RateLimits
    {
        return $this->rateLimits->get($this->config->name, $this->divisionNumber());
    }

    private function refresher(): TokenRefresher
    {
        return new TokenRefresher($this->config->name, $this->tokens);
    }
}
