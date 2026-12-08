<?php

declare(strict_types=1);

namespace Beziworld\Fedex;

use Beziworld\Fedex\Console\CheckCommand;
use Beziworld\Fedex\Exceptions\InvalidConfiguration;
use Beziworld\Fedex\Tracking\StatusHistory;
use Beziworld\Fedex\Webhooks\SignatureVerifier;
use Beziworld\Fedex\Webhooks\WebhookController;
use Composer\InstalledVersions;
use Illuminate\Contracts\Cache\Factory as CacheFactory;
use Illuminate\Contracts\Config\Repository as Config;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Foundation\Console\AboutCommand;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Routing\Router;
use Illuminate\Support\ServiceProvider;
use Psr\Log\LoggerInterface;

/**
 * Registers the FedEx connection manager, the default client, the optional tracking webhook route,
 * the console command and the "about" section.
 */
final class FedexServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__ . '/../config/fedex.php', 'fedex');

        $this->app->singleton(FedexManager::class, static function (Application $app): FedexManager {
            $channel = $app->make(Config::class)->get('fedex.log.channel');
            $logger = is_string($channel) && $channel !== '' ? $app->make('log')->channel($channel) : null;

            return new FedexManager(
                $app->make(HttpFactory::class),
                $app->make(Config::class),
                $app->make(CacheFactory::class),
                $app->bound(Dispatcher::class) ? $app->make(Dispatcher::class) : null,
                $logger instanceof LoggerInterface ? $logger : null,
            );
        });

        $this->app->bind(FedexClient::class, static fn(Application $app): FedexClient => $app->make(FedexManager::class)->connection());
        $this->app->bind(FedexConfig::class, static fn(Application $app): FedexConfig => $app->make(FedexClient::class)->config());

        $this->app->bind(SignatureVerifier::class, static function (Application $app): SignatureVerifier {
            $token = $app->make(Config::class)->get('fedex.webhook.security_token');

            return new SignatureVerifier(is_string($token) && $token !== '' ? $token : throw InvalidConfiguration::missing('webhook security token', 'FEDEX_WEBHOOK_TOKEN'));
        });

        $this->app->bind(WebhookController::class, static function (Application $app): WebhookController {
            $connection = $app->make(Config::class)->get('fedex.webhook.connection');

            return new WebhookController(
                $app->make(SignatureVerifier::class),
                $app->make(Dispatcher::class),
                is_string($connection) && $connection !== '' ? $connection : 'default',
                $app->make(StatusHistory::class),
            );
        });
    }

    public function boot(): void
    {
        $config = $this->app->make(Config::class);

        if (filter_var($config->get('fedex.webhook.enabled', false), FILTER_VALIDATE_BOOL) && $this->app->bound('router')) {
            $path = $config->get('fedex.webhook.path');
            $middleware = $config->get('fedex.webhook.middleware', []);

            /** @var Router $router */
            $router = $this->app->make('router');
            $router->post(is_string($path) && $path !== '' ? $path : 'fedex/webhook', WebhookController::class)
                ->middleware(is_array($middleware) ? array_values(array_filter($middleware, is_string(...))) : [])
                ->name('fedex.webhook');
        }

        if ($this->app->runningInConsole()) {
            $this->publishes([__DIR__ . '/../config/fedex.php' => $this->app->configPath('fedex.php')], 'fedex-config');

            $this->commands([CheckCommand::class]);
            $this->registerAboutSection();
        }
    }

    /**
     * Adds a "FedEx" section to "php artisan about" without revealing any credential.
     */
    private function registerAboutSection(): void
    {
        if (! class_exists(AboutCommand::class)) {
            return;
        }

        AboutCommand::add('FedEx', function (): array {
            $config = $this->app->make(Config::class);
            $default = $config->get('fedex.default');
            $default = is_string($default) && $default !== '' ? $default : 'default';
            $connections = $config->get('fedex.connections');
            $connections = is_array($connections) ? $connections : [];
            $connection = is_array($connections[$default] ?? null) ? $connections[$default] : [];
            $value = static fn(string $key): mixed => $connection[$key] ?? $config->get('fedex.' . $key);
            $configured = static fn(string $key): bool => is_scalar($value($key)) && trim((string) $value($key)) !== '';
            $webhook = filter_var($config->get('fedex.webhook.enabled', false), FILTER_VALIDATE_BOOL);

            return [
                'Version' => InstalledVersions::isInstalled('beziworld/laravel-fedex')
                    ? (string) InstalledVersions::getPrettyVersion('beziworld/laravel-fedex')
                    : 'unknown',
                'Environment' => filter_var($value('sandbox') ?? false, FILTER_VALIDATE_BOOL) ? 'sandbox' : 'production',
                'Credentials' => $configured('client_id') && $configured('client_secret')
                    ? '<fg=green;options=bold>CONFIGURED</>'
                    : '<fg=yellow;options=bold>MISSING</>',
                'Connections' => max(1, count($connections)),
                'Webhook' => $webhook ? '/' . ltrim((string) $config->get('fedex.webhook.path', 'fedex/webhook'), '/') : 'disabled',
                'Log channel' => is_string($channel = $config->get('fedex.log.channel')) && $channel !== '' ? $channel : 'none',
            ];
        });
    }
}
