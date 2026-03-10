<?php

declare(strict_types=1);

namespace Karnoweb\LaravelNotification\Contracts;

/**
 * Resolves per-user channel overrides for a given event.
 * Returns an array of channel => enabled (bool).
 * The notifiable is the model whose preferences should be read
 * (e.g. the User being notified) — no separate profile object needed.
 */
interface UserChannelOverridesResolver
{
    /** @return array<string, bool> */
    public function get(?object $notifiable, string $event): array;
}
