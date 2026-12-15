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
        public bool $requireAllowedDivisions = false,
    ) {}

    /**
     * Whether exact.connections has an entry with this name. The name is a key, never a
     * dotted path into the configuration.
     */
    public static function exists(string $name): bool
    {
        return self::raw($name) !== null;
    }

    public static function fromConfig(string $name): self
    {
        $config = self::raw($name);

        if ($config === null) {
            throw new ExactConfigurationException("Exact connection \"{$name}\" is not configured.");
        }

        $clientId = self::string($config['client_id'] ?? null);
        $clientSecret = self::string($config['client_secret'] ?? null);
        $redirectUri = self::string($config['redirect_uri'] ?? null);

        if ($clientId === '' || $clientSecret === '' || $redirectUri === '') {
            throw new ExactConfigurationException("Exact connection \"{$name}\" needs client_id, client_secret and redirect_uri.");
        }

        $baseUrl = self::baseUrl($name, self::string($config['base_url'] ?? null));

        return new self(
            name: $name,
            baseUrl: $baseUrl,
            clientId: $clientId,
            clientSecret: $clientSecret,
            redirectUri: $redirectUri,
            division: self::division($name, $config['division'] ?? null),
            allowedDivisions: self::allowedDivisions($name, $config['allowed_divisions'] ?? null),
            requireAllowedDivisions: self::flag($name, 'require_allowed_divisions', $config['require_allowed_divisions'] ?? null),
        );
    }

    /**
     * https://host[:port] with nothing after it. Plain http is for a local test server only.
     */
    private static function baseUrl(string $name, string $baseUrl): string
    {
        if ($baseUrl === '') {
            return 'https://start.exactonline.nl';
        }

        $refusal = "Exact connection \"{$name}\" needs an https base_url without a path.";
        $parts = parse_url($baseUrl);

        if (! is_array($parts)) {
            throw new ExactConfigurationException($refusal);
        }

        $scheme = strtolower($parts['scheme'] ?? '');
        $host = strtolower($parts['host'] ?? '');
        $local = in_array($host, ['127.0.0.1', 'localhost', '[::1]'], true);
        $secure = $scheme === 'https' || ($scheme === 'http' && $local);
        $originOnly = in_array($parts['path'] ?? '', ['', '/'], true)
            && ! isset($parts['query']) && ! isset($parts['fragment']) && ! isset($parts['user']) && ! isset($parts['pass'])
            && preg_match('/[?#@\\\\]/', $baseUrl) !== 1;

        if ($host === '' || ! $secure || ! $originOnly) {
            throw new ExactConfigurationException($refusal);
        }

        return rtrim($baseUrl, '/');
    }

    /**
     * An empty allowed_divisions allows every division, unless require_allowed_divisions
     * is on: then it allows none.
     */
    public function allows(int $division): bool
    {
        if ($this->allowedDivisions === []) {
            return ! $this->requireAllowedDivisions;
        }

        return in_array($division, $this->allowedDivisions, true);
    }

    /**
     * Whether some divisions are refused.
     */
    public function restrictsDivisions(): bool
    {
        return $this->allowedDivisions !== [] || $this->requireAllowedDivisions;
    }

    /**
     * The key that makes requests of one Exact app registration run one at a time: Exact
     * forbids parallel calls, and its limits are per app and company.
     */
    public function sequenceKey(): string
    {
        return hash('sha256', strtolower($this->baseUrl).'|'.$this->clientId);
    }

    /**
     * Why a division is refused, for the exception message.
     */
    public function refusal(int $division): string
    {
        $message = "Exact division {$division} is not allowed for connection \"{$this->name}\".";

        if ($this->allowedDivisions === [] && $this->requireAllowedDivisions) {
            $message .= ' require_allowed_divisions is on and allowed_divisions is empty.';
        }

        return $message;
    }

    /**
     * @return array<mixed>|null
     */
    private static function raw(string $name): ?array
    {
        $connections = config('exact.connections');
        $config = is_array($connections) ? ($connections[$name] ?? null) : null;

        return is_array($config) ? $config : null;
    }

    private static function division(string $name, mixed $value): ?int
    {
        if ($value === null || $value === '') {
            return null;
        }

        return self::divisionNumber($name, $value);
    }

    /**
     * @return list<int>
     */
    private static function allowedDivisions(string $name, mixed $value): array
    {
        if ($value === null) {
            return [];
        }

        if (! is_array($value)) {
            throw new ExactConfigurationException("Exact connection \"{$name}\": allowed_divisions must be a list of division numbers.");
        }

        return array_values(array_map(static fn (mixed $division): int => self::divisionNumber($name, $division), $value));
    }

    private static function divisionNumber(string $name, mixed $value): int
    {
        $number = is_int($value) ? $value : (is_string($value) && ctype_digit(trim($value)) ? (int) trim($value) : 0);

        if ($number < 1) {
            $shown = is_scalar($value) ? (string) $value : get_debug_type($value);

            throw new ExactConfigurationException("Exact connection \"{$name}\": \"{$shown}\" is not a division number.");
        }

        return $number;
    }

    private static function flag(string $name, string $key, mixed $value): bool
    {
        if ($value === null) {
            return false;
        }

        $flag = filter_var($value, FILTER_VALIDATE_BOOL, FILTER_NULL_ON_FAILURE);

        if (! is_bool($flag)) {
            throw new ExactConfigurationException("Exact connection \"{$name}\": {$key} must be true or false.");
        }

        return $flag;
    }

    private static function string(mixed $value): string
    {
        return is_string($value) || is_int($value) ? trim((string) $value) : '';
    }
}
