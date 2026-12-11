<?php

declare(strict_types=1);

namespace Fridzema\Exact\Http\Controllers;

use Fridzema\Exact\ConnectionConfig;
use Fridzema\Exact\Events\ExactConnected;
use Fridzema\Exact\Exceptions\ExactRejectedException;
use Fridzema\Exact\Exceptions\ExactTransportException;
use Fridzema\Exact\OAuth\Authorizer;
use Fridzema\Exact\OAuth\OAuthState;
use Fridzema\Exact\Tokens\CredentialLock;
use Fridzema\Exact\Tokens\TokenRepository;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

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

        if (! $states->pull($request->string('state')->toString(), $connection, $owner)) {
            return self::text('This Exact connection link is unknown or expired. Start the connection again.', 403);
        }

        if ($request->filled('error') || ! $request->filled('code')) {
            return self::text('Exact did not connect: '.$request->string('error', 'no code')->toString(), 400);
        }

        $config = ConnectionConfig::fromConfig($connection);

        try {
            // Under the credential lock, so a refresh that started from the previous pair
            // cannot overwrite or disconnect this new one.
            CredentialLock::run($connection, static fn () => $tokens->store($connection, $authorizer->exchange($config, $request->string('code')->toString())));
        } catch (ExactRejectedException|ExactTransportException $exception) {
            return self::text($exception->getMessage(), 502);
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
