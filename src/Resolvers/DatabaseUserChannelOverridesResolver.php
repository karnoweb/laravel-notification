<?php

declare(strict_types=1);

namespace Karnoweb\LaravelNotification\Resolvers;

use Karnoweb\LaravelNotification\Contracts\UserChannelOverridesResolver;
use Karnoweb\LaravelNotification\Models\NotificationPreference;

class DatabaseUserChannelOverridesResolver implements UserChannelOverridesResolver
{
    /** @return array<string, bool> */
    public function get(?object $notifiable, string $event): array
    {
        if ($notifiable === null) {
            return [];
        }

        if ( ! method_exists($notifiable, 'getMorphClass') || ! method_exists($notifiable, 'getKey')) {
            return [];
        }

        return NotificationPreference::getChannels($notifiable, $event);
    }
}
