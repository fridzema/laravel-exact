<?php

declare(strict_types=1);

namespace Fridzema\Exact;

use Fridzema\Exact\Exceptions\ExactConfigurationException;
use Fridzema\Exact\Http\PicqerClientFactory;
use Picqer\Financials\Exact\Connection;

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
        return new self($this->config, $division, $this->clients);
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
        $picqer->setDivision($this->divisionNumber());
        $picqer->setClient($this->clients->make(static function (): void {}));

        return $this->picqer = $picqer;
    }
}
