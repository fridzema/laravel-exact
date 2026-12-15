<?php

declare(strict_types=1);

namespace Fridzema\Exact\Http\Controllers;

use Fridzema\Exact\ConnectionConfig;
use Fridzema\Exact\Events\ExactConnected;
use Fridzema\Exact\Exceptions\ExactException;
use Fridzema\Exact\OAuth\Authorizer;
use Fridzema\Exact\OAuth\OAuthState;
use Fridzema\Exact\Tokens\CredentialLock;
use Fridzema\Exact\Tokens\TokenRecovery;
use Fridzema\Exact\Tokens\TokenRepository;
use Fridzema\Exact\Tokens\TokenWriter;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Throwable;

/**
 * Where Exact sends the user back after approving the app. Accepts only a valid one-time
 * state issued for this connection.
 */
final class CallbackController
{
    public function __invoke(
        Request $request,
        string $connection,
        OAuthState $states,
        Authorizer $authorizer,
        TokenRepository $tokens,
    ): Response|RedirectResponse {
        $owner = $request->hasSession() ? OAuthState::sessionOwner($request->session()->getId()) : null;

        try {
            $valid = $states->pull($request->string('state')->toString(), $connection, $owner);
        } catch (ExactException $exception) {
            // Unverifiable is refused, never accepted.
            return self::text($exception->getMessage().' Start the connection again.', 502);
        }

        if (! $valid) {
            return self::text('This Exact connection link is unknown or expired. Start the connection again.', 403);
        }

        if ($request->filled('error') || ! $request->filled('code')) {
            return self::text('Exact did not connect: '.$request->string('error', 'no code')->toString(), 400);
        }

        $config = ConnectionConfig::fromConfig($connection);
        $code = $request->string('code')->toString();

        // Exact invalidates the previous refresh token as soon as it issues the new pair, so
        // an arrangement that could lose that pair is refused before the code is exchanged.
        (new TokenRecovery($tokens))->preflight(initial: true);

        try {
            // Under the credential lock, so a refresh that started from the previous pair
            // cannot overwrite or disconnect this new one.
            $stored = CredentialLock::run($connection, static function () use ($tokens, $connection, $authorizer, $config, $code): bool {
                $pair = $authorizer->exchange($config, $code);

                try {
                    TokenWriter::store($tokens, $connection, $pair);
                } catch (Throwable $exception) {
                    report($exception);

                    return false;
                }

                return true;
            });
        } catch (ExactException $exception) {
            return self::text($exception->getMessage(), 502);
        }

        if (! $stored) {
            return self::text('Exact connected, but the new tokens could not be stored. Start the connection again.', 502);
        }

        ExactConnected::dispatch($connection);

        $redirect = config('exact.routes.after_connect_redirect');

        return is_string($redirect) && $redirect !== ''
            ? new RedirectResponse($redirect)
            : self::text('Connected to Exact. You can close this page.', 200);
    }

    private static function text(string $message, int $status): Response
    {
        return new Response($message, $status, ['Content-Type' => 'text/plain; charset=utf-8']);
    }
}
