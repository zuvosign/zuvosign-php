<?php

declare(strict_types=1);

namespace App\Providers;

use GuzzleHttp\Client as Guzzle;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\ServiceProvider;
use ZuvoSign\ZuvoSign;

/**
 * One ZuvoSign client for the whole app: type-hint ZuvoSign\ZuvoSign in a controller, a job or a command.
 * Add it to bootstrap/providers.php.
 */
class ZuvoSignServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(ZuvoSign::class, static function (Application $app): ZuvoSign {
            $config = $app->make('config');
            $timeout = (float) $config->get('zuvosign.timeout', 60);

            return new ZuvoSign(
                apiKey: $config->get('zuvosign.api_key'),
                baseUrl: $config->get('zuvosign.base_url'),
                // Laravel ships Guzzle. Its PSR-18 sendRequest() never follows redirects; give it a timeout,
                // because Guzzle waits forever by default.
                httpClient: new Guzzle(['timeout' => $timeout, 'connect_timeout' => 10]),
            );
        });
    }
}
