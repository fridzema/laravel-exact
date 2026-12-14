<?php

declare(strict_types=1);

namespace Fridzema\Exact\Http;

/**
 * How far one operation got with the request it is making: whether it is acquiring
 * credentials (a token refresh, which comes before the business request) and whether the
 * business request was handed to the HTTP handler. ErrorTranslator asks isRefreshing()
 * only, to recognise a failed refresh whose exception names no request: such a refresh
 * sent no business request. No outcome is derived from sent().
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

    private bool $dispatched = false;

    /** @var list<array{bool, bool}> */
    private array $outer = [];

    /**
     * Begin a fresh frame for one operation. end() restores the current one.
     */
    public function begin(): void
    {
        $this->outer[] = [$this->refreshing, $this->dispatched];
        $this->refreshing = false;
        $this->dispatched = false;
    }

    /**
     * Restore the frame that was current when the matching begin() ran.
     */
    public function end(): void
    {
        [$this->refreshing, $this->dispatched] = array_pop($this->outer) ?? [false, false];
    }

    /**
     * A credential acquisition starts, before it takes the credential lock.
     */
    public function refreshing(): void
    {
        $this->refreshing = true;
        $this->dispatched = false;
    }

    /**
     * A business request starts, before its guard runs.
     */
    public function requesting(): void
    {
        $this->refreshing = false;
        $this->dispatched = false;
    }

    /**
     * The business request is handed to the HTTP handler.
     */
    public function dispatched(): void
    {
        $this->dispatched = true;
    }

    /**
     * Whether the current business request was handed to the HTTP handler.
     */
    public function sent(): bool
    {
        return $this->dispatched;
    }

    /**
     * Whether a credential acquisition started and no business request since.
     */
    public function isRefreshing(): bool
    {
        return $this->refreshing && ! $this->dispatched;
    }
}
