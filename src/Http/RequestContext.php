<?php

declare(strict_types=1);

namespace Fridzema\Exact\Http;

/**
 * Whether one operation is acquiring credentials: a token refresh, which comes before the
 * business request. ErrorTranslator asks isRefreshing() to recognise a failed refresh
 * whose exception names no request: such a refresh sent no business request.
 *
 * Each wrapper call begins its own frame and ends it in finally, so a nested call leaves
 * the outer frame as it found it. Within a frame, every credential acquisition and every
 * business request starts over: the state never describes an earlier request.
 *
 * @internal
 */
final class RequestContext
{
    private bool $refreshing = false;

    /** @var list<bool> */
    private array $outer = [];

    /**
     * Begin a fresh frame for one operation. end() restores the current one.
     */
    public function begin(): void
    {
        $this->outer[] = $this->refreshing;
        $this->refreshing = false;
    }

    /**
     * Restore the frame that was current when the matching begin() ran.
     */
    public function end(): void
    {
        $this->refreshing = array_pop($this->outer) ?? false;
    }

    /**
     * A credential acquisition starts, before it takes the credential lock.
     */
    public function refreshing(): void
    {
        $this->refreshing = true;
    }

    /**
     * A business request starts, before its guard runs.
     */
    public function requesting(): void
    {
        $this->refreshing = false;
    }

    /**
     * Whether a credential acquisition started and no business request since.
     */
    public function isRefreshing(): bool
    {
        return $this->refreshing;
    }
}
