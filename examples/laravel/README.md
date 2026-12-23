# ZuvoSign in a Laravel 11 or 12 app

These files show where each part goes in a fresh Laravel app. Copy them in, then:

```bash
composer require zuvosign/zuvosign-php
```

Add to `.env`:

```
ZUVOSIGN_API_KEY=zs_test_...
ZUVOSIGN_WEBHOOK_SECRET=whsec_...
```

| File | What it does |
|---|---|
| `config/zuvosign.php` | reads the key, the base URL and the webhook secret from `.env` |
| `app/Providers/ZuvoSignServiceProvider.php` | one `ZuvoSign\ZuvoSign` for the app, on Laravel's Guzzle with a timeout |
| `bootstrap/providers.php` | registers the provider |
| `app/Http/Controllers/ZuvoSignWebhookController.php` | checks the signature on the raw body, handles each event once |
| `routes/web.php` | `POST /zuvosign/webhooks` |
| `bootstrap/app.php` | leaves that route out of the CSRF check (ZuvoSign signs it instead) |

Then use the client anywhere Laravel injects:

```php
use ZuvoSign\ZuvoSign;

public function store(ZuvoSign $zuvosign)
{
    $envelope = $zuvosign->envelopes->create(['title' => 'Office lease', 'recipients' => [/* ... */]], files: [storage_path('app/lease.pdf')]);
}
```

Add the endpoint once (in tinker, or a command) and keep its secret in `.env`:

```php
app(ZuvoSign\ZuvoSign::class)->webhookEndpoints->create([
    'url' => 'https://your-app.example.com/zuvosign/webhooks',
    'events' => ['envelope.completed', 'envelope.declined'],
])->secret;
```
