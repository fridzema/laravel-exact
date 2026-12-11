<?php

declare(strict_types=1);

namespace Fridzema\Exact;

use Fridzema\Exact\Exceptions\ExactConfigurationException;

/**
 * One validated entry of exact.connections.
 */
final readonly class ConnectionConfig
{
    /**
     * @param  list<int>  $allowedDivisions
     */
    public function __construct(
        public string $name,
        public string $baseUrl,
        public string $clientId,
        public string $clientSecret,
        public string $redirectUri,
        public ?int $division,
        public array $allowedDivisions,
    ) {}

    public static function fromConfig(string $name): self
    {
        $config = config("exact.connections.{$name}");

        if (! is_array($config)) {
            throw new ExactConfigurationException("Exact connection \"{$name}\" is not configured.");
        }

        $clientId = self::string($config['client_id'] ?? null);
        $clientSecret = self::string($config['client_secret'] ?? null);
        $redirectUri = self::string($config['redirect_uri'] ?? null);

        if ($clientId === '' || $clientSecret === '' || $redirectUri === '') {
            throw new ExactConfigurationException("Exact connection \"{$name}\" needs client_id, client_secret and redirect_uri.");
        }

        $baseUrl = self::string($config['base_url'] ?? null);
        $division = self::string($config['division'] ?? null);
        $allowed = is_array($config['allowed_divisions'] ?? null) ? $config['allowed_divisions'] : [];

        return new self(
            name: $name,
            baseUrl: rtrim($baseUrl === '' ? 'https://start.exactonline.nl' : $baseUrl, '/'),
            clientId: $clientId,
            clientSecret: $clientSecret,
            redirectUri: $redirectUri,
            division: $division === '' ? null : (int) $division,
            allowedDivisions: array_values(array_map(static fn (mixed $value): int => (int) self::string($value), $allowed)),
        );
    }

    public function allows(int $division): bool
    {
        return $this->allowedDivisions === [] || in_array($division, $this->allowedDivisions, true);
    }

    private static function string(mixed $value): string
    {
        return is_string($value) || is_int($value) ? trim((string) $value) : '';
    }
}
