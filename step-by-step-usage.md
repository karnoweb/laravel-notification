# مستندات فنی پکیج `karnoweb/laravel-notification`

این مستند برای توسعه‌دهندگانی نوشته شده که می‌خواهند پکیج را از صفر بفهمند، داده را قدم به قدم دنبال کنند، و کانال‌های سفارشی اضافه کنند.

---

## فهرست مطالب

1. [نصب و راه‌اندازی اولیه](#1-نصب-و-راه‌اندازی-اولیه)
2. [معماری کلی پکیج](#2-معماری-کلی-پکیج)
3. [قدم به قدم: از فراخوانی تا ارسال](#3-قدم-به-قدم-از-فراخوانی-تا-ارسال)
4. [ساخت قالب‌ها با Seeder](#4-ساخت-قالب‌ها-با-seeder)
5. [ساخت نوتیفیکیشن با BaseNotification](#5-ساخت-نوتیفیکیشن-با-basenotification)
6. [صف‌بندی (Queue) — چطور کار می‌کند؟](#6-صف‌بندی-queue--چطور-کار-می‌کند)
7. [اضافه کردن کانال سفارشی (SMS)](#7-اضافه-کردن-کانال-سفارشی-sms)
8. [اضافه کردن کانال سفارشی (Telegram)](#8-اضافه-کردن-کانال-سفارشی-telegram)
9. [تنظیم ترجیحات کاربر](#9-تنظیم-ترجیحات-کاربر)
10. [جداول دیتابیس](#10-جداول-دیتابیس)

---

## 1. نصب و راه‌اندازی اولیه

### 1.1 — تعریف path repository در `composer.json`

```json
"repositories": [
    {
        "type": "path",
        "url": "./packages/karnoweb/laravel-notification"
    }
],
"require": {
    "karnoweb/laravel-notification": "*"
}
```

```bash
composer require karnoweb/laravel-notification
```

### 1.2 — پابلیش کانفیگ

```bash
php artisan vendor:publish \
  --provider="Karnoweb\LaravelNotification\LaravelNotificationServiceProvider" \
  --tag="karnoweb-notification-config"
```

فایل `config/karnoweb-notification.php` ساخته می‌شود. مهم‌ترین کلیدهای آن:

```php
return [
    'table_prefix'    => 'karnoweb_',          // پیشوند جداول
    'queued_channels' => ['email', 'sms'],      // کانال‌هایی که باید در صف بروند
    'queue_jobs'      => [
        'email' => \App\Jobs\Notifications\SendEmailNotificationJob::class,
        'sms'   => \App\Jobs\Notifications\SendSmsNotificationJob::class,
    ],
    'mailable'        => \App\Mail\NotificationMail::class, // Mailable برای ایمیل
    'log_model'       => NotificationLog::class,
    'template_model'  => NotificationTemplate::class,
    'channels'        => [
        'defaults' => [
            'channels' => [
                'database' => ['enabled' => true,  'togglable' => false],
                'email'    => ['enabled' => true,  'togglable' => true],
                'sms'      => ['enabled' => false, 'togglable' => true],
            ],
        ],
        'events' => [
            // override برای ایونت خاص:
            // 'system_alert' => ['channels' => ['sms' => ['enabled' => false, 'togglable' => false]]],
        ],
    ],
];
```

### 1.3 — اجرای مایگریشن‌ها

پکیج سه جدول می‌سازد:

```bash
php artisan migrate
```

| جدول | کاربرد |
|---|---|
| `karnoweb_notification_templates` | قالب‌های هر ایونت / کانال / زبان |
| `karnoweb_notification_logs` | لاگ کامل هر نوتیفیکیشن ارسال‌شده |
| `karnoweb_notification_preferences` | تنظیمات شخصی هر کاربر برای هر کانال |

---

## 2. معماری کلی پکیج

```
┌─────────────────────────────────────────────────────┐
│                   App (شما)                         │
│  OrderPaidNotification extends BaseNotification     │
│    - event()   → NotificationEventEnum::ORDER_PAID  │
│    - context() → ['user_name' => '...', ...]        │
└──────────────────────┬──────────────────────────────┘
                       │ deliver($user)
                       ▼
┌─────────────────────────────────────────────────────┐
│              BaseNotification                       │
│  1. context() را جمع می‌کند                         │
│  2. buildMessage() → NotificationMessage می‌سازد    │
│     برای هر کانال: resolveTemplate() + buildPayload │
│  3. NotificationDispatcher::dispatch() را صدا می‌زند│
└──────────────────────┬──────────────────────────────┘
                       │ dispatch(notifiable, message, profile)
                       ▼
┌─────────────────────────────────────────────────────┐
│           NotificationDispatcher                    │
│  1. NotificationPreferenceResolver → کانال‌های فعال │
│  2. برای هر کانال فعال:                             │
│     a. NotificationLog (status=queued) می‌سازد      │
│     b. shouldQueue؟                                 │
│        بله  → job را dispatch می‌کند               │
│        خیر  → driver.send() را مستقیم صدا می‌زند   │
└──────────────────────┬──────────────────────────────┘
                       │
          ┌────────────┴────────────┐
          ▼                         ▼
   (sync - database)         (queued - email/sms)
   DatabaseChannelDriver      SendChannelNotificationJob
   → DatabaseNotification         │
     در جدول notifications         ▼
     ذخیره می‌شود            در صف Worker اجرا می‌شود
                              → driver.send()
                              → NotificationLog آپدیت
```

---

## 3. قدم به قدم: از فراخوانی تا ارسال

این بخش مهم‌ترین بخش مستند است. داده را لحظه به لحظه دنبال می‌کنیم.

### مرحله A — شما کد را فراخوانی می‌کنید

```php
$notification = new OrderPaidNotification($order);
$notification->deliver($user);
```

### مرحله B — `BaseNotification::deliver()`

```php
// app/Notifications/BaseNotification.php

public function deliver(object $notifiable, ?Profile $profile = null, array $context = []): void
{
    $message = $this->buildMessage($notifiable);  // ← قدم بعدی
    $dispatcher = app(NotificationDispatcher::class);
    $dispatcher->dispatch($notifiable, $message, $profile, ...);
}
```

### مرحله C — `buildMessage()` → ساخت `NotificationMessage`

```php
public function buildMessage(object $notifiable): NotificationMessage
{
    $context = $this->context($notifiable);
    // context برای order_paid مثلاً:
    // ['user_name' => 'علی', 'order_number' => '1234', 'action_url' => 'https://...', ...]

    $message = NotificationMessage::make('order_paid')->withContext($context);

    // برای هر کانال (database, email, sms):
    foreach ($this->supportedChannels() as $channel) {
        $payload = $this->buildPayload($channel, $context);  // ← قدم بعدی
        if (!empty($payload)) {
            $message = $message->withChannel($channel, $payload);
        }
    }
    return $message;
    // message الان شامل سه payload جداگانه برای سه کانال است
}
```

### مرحله D — `buildPayload()` → resolve قالب + جایگزینی placeholder

```php
protected function buildPayload(NotificationChannelEnum $channel, array $context): array
{
    // 1. قالب را از جدول notification_templates پیدا می‌کند
    //    بر اساس: event='order_paid' + channel='email' + locale='fa'
    $template = $this->resolveTemplate($channel, $context);

    // 2. placeholder های قالب: ['user_name', 'order_number', 'action_url', ...]

    // 3. جایگزینی:
    //    'سلام {{user_name}} عزیز' → 'سلام علی عزیز'
    //    '{{action_url}}' در cta.url → 'https://example.com/orders/1234'

    return [
        'subject'  => $this->replace($template->subject, $placeholders, $context),
        'title'    => $this->replace($template->title, $placeholders, $context),
        'body'     => $this->replace($template->body, $placeholders, $context),
        'cta'      => $this->replaceArray($template->cta, $placeholders, $context),
        // ...
    ];
}
```

### مرحله E — `NotificationDispatcher::dispatch()`

```php
public function dispatch(object $notifiable, NotificationMessage $message, ...): void
{
    // 1. تعیین کانال‌های فعال با PreferenceResolver
    //    مثلاً: [DATABASE, EMAIL] (sms غیرفعال است)
    $channels = $this->preferenceResolver->enabledChannels($profile, 'order_paid');

    foreach ($channels as $channel) {
        $payload = $message->channelPayload($channel);  // payload آماده‌شده در مرحله D

        // 2. ساخت NotificationLog با status='queued'
        $log = $this->createLog($channel, $notifiable, 'order_paid', $payload, $context);

        // 3. باید صف برود؟
        if ($this->shouldQueue($channel)) {
            // email و sms → داخل Job می‌روند
            $this->queueChannel($channel, $log, ...);
        } else {
            // database → همین‌جا سینک اجرا می‌شود
            $driver->send($notifiable, 'order_paid', $payload, $context);
            $log->update(['status' => 'sent', 'sent_at' => now()]);
        }
    }
}
```

### مرحله F — `NotificationPreferenceResolver::enabledChannels()`

این کلاس سه لایه چک می‌کند (به ترتیب اولویت):

```
لایه ۱: config پیش‌فرض
    (از karnoweb-notification.channels یا notification_channels.php)
        ↓ override می‌شود توسط
لایه ۲: GlobalChannelOverridesResolver (اگر bind شده باشد)
    (مثلاً تنظیمات ادمین در دیتابیس)
        ↓ override می‌شود توسط
لایه ۳: UserChannelOverridesResolver
    notifiable ($user) مستقیم پاس می‌شود — پکیج خودش از جدول
    karnoweb_notification_preferences ترجیحات را می‌خواند
```

> **نکته:** اگر یک کانال `togglable: false` باشد (مثل database)،  
> حتی اگر کاربر آن را غیرفعال کرده باشد، override کاربر **نادیده گرفته** می‌شود.

### مرحله G — `shouldQueue()` تعیین می‌کند

```php
private function shouldQueue(NotificationChannelEnum $channel): bool
{
    $queuedChannels = config('karnoweb-notification.queued_channels', ['email', 'sms']);
    return in_array($channel->value, $queuedChannels, true);
}
```

- **`database`** → سینک، همین‌جا اجرا می‌شود
- **`email`** → Job در صف قرار می‌گیرد
- **`sms`** → Job در صف قرار می‌گیرد

### مرحله H — `queueChannel()` → Job را dispatch می‌کند

```php
private function queueChannel(...): void
{
    // jobClass از config می‌خواند:
    // 'queue_jobs' => ['email' => SendEmailNotificationJob::class]
    $jobClass = config('karnoweb-notification.queue_jobs')[$channel->value];

    $job = new $jobClass(
        $log->id,          // برای آپدیت لاگ بعد از اجرا
        $event,
        $notifiableType,   // مثل 'App\Models\User'
        $notifiableId,     // ID کاربر
        $payload,          // محتوای آماده
        $context
    );

    dispatch($job);  // ← به صف می‌رود
}
```

### مرحله I — Job در Worker اجرا می‌شود

```php
// Job extends SendChannelNotificationJob

public function handle(NotificationChannelRegistry $registry): void
{
    $log = NotificationLog::find($this->logId);
    $log->update(['status' => 'processing']);

    // notifiable را از دیتابیس بازیابی می‌کند
    $notifiable = User::find($this->notifiableId);

    // driver مناسب را پیدا می‌کند و صدا می‌زند
    $driver = $registry->resolveDriver($this->channel());
    $response = $driver->send($notifiable, $this->eventValue, $this->payload, $this->context);

    $log->update(['status' => 'sent', 'sent_at' => now(), 'response' => $response]);
    // در صورت خطا: status='failed', error_message=...
}
```

---

## 4. ساخت قالب‌ها با Seeder

> **قانون:** قالب‌ها را هرگز مستقیم در دیتابیس وارد نکنید. فقط از Seeder استفاده کنید.

### ساختار فایل‌های data

```
database/seeders/data/
├── karno_notification_template_email_fa.php
├── karno_notification_template_email_en.php
├── karno_notification_template_sms_fa.php
├── karno_notification_template_sms_en.php
├── karno_notification_template_database_fa.php
└── karno_notification_template_database_en.php
```

### مثال کامل: قالب `order_paid` برای ایمیل فارسی

```php
// database/seeders/data/karno_notification_template_email_fa.php

return [
    'data' => [
        [
            'event'   => NotificationEventEnum::ORDER_PAID,
            'channel' => NotificationChannelEnum::EMAIL,
            'data'    => [
                'fa' => [
                    'subject'  => 'پروژه | پرداخت موفق',
                    'title'    => 'پرداخت موفق',
                    'subtitle' => 'پرداخت سفارش شما با موفقیت انجام شد',
                    'body'     => 'سلام {{user_name}} عزیز،

پرداخت سفارش {{order_number}} با موفقیت انجام شد.
مبلغ: {{payment_amount}} تومان
شماره تراکنش: {{transaction_id}}
تاریخ: {{payment_date}}',

                    // اگر cta دارید، url آن باید یک placeholder باشد:
                    'cta' => [
                        'label' => 'مشاهده سفارش',
                        'url'   => '{{action_url}}',
                    ],

                    // هر چیزی که داخل {{...}} نوشتید باید اینجا هم باشد:
                    'placeholders' => [
                        'user_name',
                        'order_number',
                        'payment_amount',
                        'transaction_id',
                        'payment_date',
                        'action_url',   // ← هم در body و هم در cta.url استفاده شد
                    ],
                ],
            ],
        ],
    ],
];
```

### اجرای Seeder

```bash
php artisan db:seed --class=NotificationTemplateSeeder
```

`NotificationTemplateSeeder` به ازای هر ترکیب `event + channel + locale` یک رکورد `updateOrCreate` می‌زند — پس می‌توانید چندین بار بدون نگرانی اجرا کنید.

---

## 5. ساخت نوتیفیکیشن با BaseNotification

```php
// app/Notifications/OrderPaidNotification.php

class OrderPaidNotification extends BaseNotification
{
    public function __construct(private readonly Order $order) {}

    // ایونت را مشخص می‌کند → برای پیدا کردن قالب در دیتابیس استفاده می‌شود
    public function event(): NotificationEventEnum
    {
        return NotificationEventEnum::ORDER_PAID;
    }

    // تمام placeholder های تعریف‌شده در قالب باید اینجا پر شوند
    protected function context(object $notifiable): array
    {
        return [
            'user_name'      => $notifiable->full_name,
            'order_number'   => (string) $this->order->id,
            'payment_amount' => number_format($this->order->total_price),
            'transaction_id' => (string) $this->order->transaction_id,
            'payment_date'   => $this->order->paid_at->format('Y/m/d H:i'),
            'action_url'     => route('profile.orders.show', $this->order),
            'locale'         => 'fa',  // اختیاری — پیش‌فرض locale اپلیکیشن
        ];
    }
}
```

### ارسال

```php
// روش ۱ — مستقیم (توصیه شده)
(new OrderPaidNotification($order))->deliver($user);

// روش ۲ — از طریق Facade استاندارد لاراول
$user->notify(new OrderPaidNotification($order));
// ⚠️ این روش deliver() را صدا نمی‌زند، فقط وارد صف لاراول می‌شود
```

> پکیج به صورت خودکار ترجیحات کانال کاربر (`$user`) را از جدول  
> `karnoweb_notification_preferences` می‌خواند — نیازی به پاس دادن پارامتر اضافه نیست.

---

## 6. صف‌بندی (Queue) — چطور کار می‌کند؟

### دو نوع صف‌بندی در این پکیج وجود دارد

#### نوع ۱ — صف‌بندی در سطح کانال (توصیه شده)

`database` → سینک، همین‌جا اجرا می‌شود.  
`email` و `sms` → یک Job مجزا برای هر کانال به صف می‌رود.

این رفتار توسط `queued_channels` در کانفیگ کنترل می‌شود:

```php
'queued_channels' => ['email', 'sms'],
'queue_jobs' => [
    'email' => \App\Jobs\Notifications\SendEmailNotificationJob::class,
    'sms'   => \App\Jobs\Notifications\SendSmsNotificationJob::class,
],
```

هر Job باید از `SendChannelNotificationJob` ارث‌بری کند:

```php
// app/Jobs/Notifications/SendEmailNotificationJob.php

use Karnoweb\LaravelNotification\Jobs\SendChannelNotificationJob;
use Karnoweb\LaravelNotification\Contracts\NotificationChannel;
use App\Enums\NotificationChannelEnum;

class SendEmailNotificationJob extends SendChannelNotificationJob
{
    protected function channel(): NotificationChannel
    {
        return NotificationChannelEnum::EMAIL;
    }
    // همین! بقیه منطق در کلاس پدر است.
}
```

```php
// app/Jobs/Notifications/SendSmsNotificationJob.php

class SendSmsNotificationJob extends SendChannelNotificationJob
{
    protected function channel(): NotificationChannel
    {
        return NotificationChannelEnum::SMS;
    }
}
```

#### نوع ۲ — صف‌بندی کل فرآیند با `queueSendDirect()`

اگر می‌خواهید کل dispatch (نه فقط ارسال) را به صف بسپارید:

```php
app(NotificationService::class)->queueSendDirect(
    notifiable: $user,
    event: 'order_paid',
    payloadByChannel: [
        'database' => ['title' => '...', 'body' => '...'],
        'email'    => ['subject' => '...', 'body' => '...'],
    ]
);
// این از SendDirectNotificationJob استفاده می‌کند
```

### راه‌اندازی Worker

```bash
php artisan queue:work --queue=default,notifications
```

---

## 7. اضافه کردن کانال سفارشی (SMS)

### قدم ۷.۱ — ساخت Driver

```php
// app/Services/Notification/Drivers/SmsChannelDriver.php

namespace App\Services\Notification\Drivers;

use App\Enums\NotificationChannelEnum;
use Karnoweb\LaravelNotification\Contracts\NotificationChannel;
use Karnoweb\LaravelNotification\Contracts\NotificationChannelDriver;

class SmsChannelDriver implements NotificationChannelDriver
{
    public function channel(): NotificationChannel
    {
        return NotificationChannelEnum::SMS;
    }

    /**
     * @param array<string, mixed> $payload   ← محتوای آماده (body جایگزینی‌شده)
     * @param array<string, mixed> $context   ← داده‌های اضافی مثل locale، phone
     * @return array<string, mixed>           ← response برای ذخیره در notification_log
     */
    public function send(object $notifiable, string $event, array $payload, array $context = []): array
    {
        // شماره موبایل گیرنده
        $phone = $context['phone']
            ?? $notifiable->routeNotificationFor('sms')
            ?? $notifiable->mobile
            ?? null;

        if (!$phone) {
            return ['status' => 'skipped', 'reason' => 'no_phone'];
        }

        $text = $payload['body'] ?? '';

        // اینجا هر SMS provider که دارید صدا بزنید:
        // SmsProvider::send($phone, $text);

        return ['status' => 'sent', 'recipient' => $phone];
    }
}
```

### قدم ۷.۲ — ثبت Driver در `AppServiceProvider`

```php
// app/Providers/AppServiceProvider.php

use App\Services\Notification\Drivers\SmsChannelDriver;
use App\Enums\NotificationChannelEnum;

public function register(): void
{
    $this->app->singleton(
        NotificationChannelEnum::SMS->driverBinding(), // 'karnoweb.notifications.channels.sms'
        SmsChannelDriver::class
    );
}
```

### قدم ۷.۳ — ساخت Job برای صف

```php
// app/Jobs/Notifications/SendSmsNotificationJob.php

use Karnoweb\LaravelNotification\Jobs\SendChannelNotificationJob;
use App\Enums\NotificationChannelEnum;

class SendSmsNotificationJob extends SendChannelNotificationJob
{
    protected function channel(): \Karnoweb\LaravelNotification\Contracts\NotificationChannel
    {
        return NotificationChannelEnum::SMS;
    }
}
```

### قدم ۷.۴ — ثبت Job در کانفیگ

```php
// config/karnoweb-notification.php

'queued_channels' => ['email', 'sms'],
'queue_jobs' => [
    'sms' => \App\Jobs\Notifications\SendSmsNotificationJob::class,
],
```

### قدم ۷.۵ — فعال کردن کانال در `notification_channels.php`

```php
'defaults' => [
    'channels' => [
        'sms' => ['enabled' => true, 'togglable' => true],
    ],
],
```

### قدم ۷.۶ — اضافه کردن قالب SMS در Seeder

```php
// database/seeders/data/karno_notification_template_sms_fa.php

return [
    'data' => [
        [
            'event'   => NotificationEventEnum::ORDER_PAID,
            'channel' => NotificationChannelEnum::SMS,
            'data'    => [
                'fa' => [
                    'body'         => 'سلام {{user_name}}. سفارش {{order_number}} پرداخت شد. مبلغ: {{payment_amount}} تومان',
                    'placeholders' => ['user_name', 'order_number', 'payment_amount'],
                    // SMS معمولاً cta و subject ندارد
                ],
            ],
        ],
    ],
];
```

```bash
php artisan db:seed --class=NotificationTemplateSeeder
```

---

## 8. اضافه کردن کانال سفارشی (Telegram)

Telegram در `NotificationChannelEnum` داخل پکیج وجود دارد اما `isFutureChannel()` است. شما باید آن را در Enum اپلیکیشن‌تان فعال کنید.

### قدم ۸.۱ — فعال کردن در `NotificationChannelEnum` اپلیکیشن

```php
// app/Enums/NotificationChannelEnum.php

case TELEGRAM = 'telegram';

public function isFutureChannel(): bool
{
    return match ($this) {
        // telegram را از future channel خارج کردیم
        self::FIREBASE, self::PUSH, self::WHATSAPP => true,
        default => false,
    };
}

public function driverBinding(): string
{
    return match ($this) {
        // ...
        self::TELEGRAM => 'karnoweb.notifications.channels.telegram',
    };
}
```

### قدم ۸.۲ — ساخت Driver

```php
// app/Services/Notification/Drivers/TelegramChannelDriver.php

class TelegramChannelDriver implements NotificationChannelDriver
{
    public function __construct(
        private readonly string $botToken,
    ) {}

    public function channel(): NotificationChannel
    {
        return NotificationChannelEnum::TELEGRAM;
    }

    public function send(object $notifiable, string $event, array $payload, array $context = []): array
    {
        $chatId = $context['telegram_chat_id']
            ?? $notifiable->routeNotificationFor('telegram')
            ?? $notifiable->telegram_chat_id
            ?? null;

        if (!$chatId) {
            return ['status' => 'skipped', 'reason' => 'no_chat_id'];
        }

        $text = $payload['body'] ?? '';

        // ارسال از طریق Telegram Bot API:
        Http::post("https://api.telegram.org/bot{$this->botToken}/sendMessage", [
            'chat_id'    => $chatId,
            'text'       => $text,
            'parse_mode' => 'HTML',
        ]);

        return ['status' => 'sent', 'chat_id' => $chatId];
    }
}
```

### قدم ۸.۳ — ثبت در `AppServiceProvider`

```php
$this->app->singleton(
    NotificationChannelEnum::TELEGRAM->driverBinding(),
    fn () => new TelegramChannelDriver(config('services.telegram.bot_token'))
);
```

### قدم ۸.۴ — ساخت Job، ثبت در کانفیگ، افزودن قالب

دقیقاً مثل SMS (قدم‌های ۷.۳ تا ۷.۶) عمل کنید، فقط `SMS` را با `TELEGRAM` عوض کنید.

---

## 9. تنظیم ترجیحات کاربر

کاربر می‌تواند تعیین کند برای کدام ایونت از کدام کانال نوتیفیکیشن بگیرد.

```php
use Karnoweb\LaravelNotification\Models\NotificationPreference;

// ذخیره تنظیمات کاربر:
NotificationPreference::setChannels($user, 'order_paid', [
    'email' => true,
    'sms'   => false,
]);

// خواندن تنظیمات:
$prefs = NotificationPreference::getChannels($user, 'order_paid');
// ['email' => true, 'sms' => false]

// خواندن همه تنظیمات:
$all = NotificationPreference::getAllForNotifiable($user);
// ['order_paid' => ['email' => true, 'sms' => false], ...]
```

> **نکته:** `togglable: false` در کانفیگ یعنی حتی اگر کاربر ذخیره کرده باشد، آن override نادیده گرفته می‌شود. مثلاً کانال `database` همیشه فعال است.

---

## 10. جداول دیتابیس

### `karnoweb_notification_templates`

| ستون | توضیح |
|---|---|
| `event` | مقدار NotificationEventEnum (مثل `order_paid`) |
| `channel` | مقدار NotificationChannelEnum (مثل `email`) |
| `locale` | زبان (`fa` یا `en`) |
| `subject` | موضوع (فقط email) |
| `title` | عنوان (email و database) |
| `subtitle` | زیرعنوان (فقط database) |
| `body` | محتوای اصلی |
| `cta` | آرایه `{label, url}` (فقط email و database) |
| `placeholders` | آرایه نام placeholder ها |
| `is_active` | فعال/غیرفعال |

### `karnoweb_notification_logs`

| ستون | مقادیر ممکن |
|---|---|
| `status` | `queued` → `processing` → `sent` / `failed` |
| `attempts` | تعداد تلاش |
| `payload` | محتوای کامل ارسال‌شده (JSON) |
| `response` | پاسخ driver (JSON) |
| `error_message` | خطا در صورت failure |

### `karnoweb_notification_preferences`

| ستون | توضیح |
|---|---|
| `notifiable_type` | کلاس مدل (مثل `App\Models\User`) |
| `notifiable_id` | ID کاربر |
| `event` | ایونت |
| `channel` | کانال |
| `enabled` | فعال یا غیرفعال |
