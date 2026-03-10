<?php

declare(strict_types=1);

namespace Karnoweb\LaravelNotification\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Karnoweb\LaravelNotification\NotificationService;

class SendDirectNotificationJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    /**
     * @param array<string, array<string, mixed>> $payloadByChannel
     * @param array<string, mixed>                $context
     */
    public function __construct(
        protected string $notifiableType,
        protected string|int $notifiableId,
        protected string $event,
        protected array $payloadByChannel,
        protected array $context = [],
    ) {}

    public static function for(
        object $notifiable,
        string $event,
        array $payloadByChannel,
        array $context = []
    ): self {
        return new self(
            $notifiable->getMorphClass(),
            $notifiable->getKey(),
            $event,
            $payloadByChannel,
            $context
        );
    }

    public function handle(NotificationService $service): void
    {
        $notifiable = $this->resolveNotifiable();

        if ($notifiable === null) {
            return;
        }

        $service->sendDirect($notifiable, $this->event, $this->payloadByChannel, $this->context);
    }

    private function resolveNotifiable(): ?object
    {
        if ( ! is_subclass_of($this->notifiableType, Model::class)) {
            return null;
        }

        /** @var class-string<Model> $model */
        $model = $this->notifiableType;

        return $model::query()->find($this->notifiableId);
    }
}
