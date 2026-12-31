<?php

declare(strict_types=1);

namespace OCI\Identity\Service;

use Psr\Http\Message\ResponseInterface;

/**
 * A Google sign-in that a module started for its own purpose, and finishes
 * itself, through the one registered redirect address /auth/google/callback.
 *
 * The module starts the sign-in with a `state` it can recognise, and bound to
 * the browser's session. GoogleCallbackHandler hands such a callback to the
 * module, with the Google profile (or null when Google refused or failed),
 * instead of signing anyone in. A callback with any other state, or none,
 * is the normal Google login, unchanged.
 *
 * Used by the Shopify module's "Create your Conzent login" page (design note
 * #996, section 2.4). Without a module, nothing is registered and the
 * callback is the login only.
 */
interface GoogleSignInContinuation
{
    /** Is this callback's `state` one this continuation started? */
    public function handles(string $state): bool;

    /**
     * @param array<string, mixed>|null $profile GoogleAuthService::getUserProfile, or null
     */
    public function complete(string $state, ?array $profile, string $ip, string $userAgent): ResponseInterface;
}
