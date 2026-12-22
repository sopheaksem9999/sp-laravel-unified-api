<?php

declare(strict_types=1);

namespace Sopheak\Core;

use Sopheak\Core\Http\Controllers\McpProtectedResourceController;
use Sopheak\Core\Http\Middleware\McpOAuthChallenge;
use Sopheak\Core\Mcp\McpResourceOAuth;
use RuntimeException;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\JsonResponse;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Laravel\Mcp\Server\McpServiceProvider;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Laravel\Mcp\Facades\Mcp;
use Sopheak\Core\Mcp\Servers\DataServer;
use Sopheak\Core\Mcp\Servers\SchemaServer;
use Sopheak\Core\Http\Middleware\SetPostgresTenantContext;
use Throwable;
use Sopheak\Core\Console\CacheStatusCommand;
use Sopheak\Core\Console\CleanTempAttachmentsCommand;
use Sopheak\Core\Console\CleanWebhookDeliveriesCommand;
use Sopheak\Core\Console\ExportBrunoCommand;
use Sopheak\Core\Console\ExportPostmanCommand;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\Request;
use Illuminate\Routing\Events\RouteMatched;
use Illuminate\Routing\Router;
use Illuminate\Console\Events\CommandStarting;
use Illuminate\Support\ServiceProvider;
use Sopheak\Core\Console\CleanAuditLogsCommand;
use Sopheak\Core\Console\ExportOpenApiCommand;
use Sopheak\Core\Console\GenerateRecordTablesFromDatabaseCommand;
use Sopheak\Core\Console\ListTablesCommand;
use Sopheak\Core\Console\MigrateFromLegacyCommand;
use Sopheak\Core\Console\MakeMcpPromptCommand;
use Sopheak\Core\Console\MakeMcpResourceCommand;
use Sopheak\Core\Console\MakeMcpToolCommand;
use Sopheak\Core\Console\MakeRecordTableCommand;
use Sopheak\Core\Console\SetupPackageCommand;
use Sopheak\Core\Console\SyncRecordColumnsCommand;
use Sopheak\Core\Console\ValidateSetupCommand;
use Sopheak\Core\Http\Middleware\RecordRouteMiddleware;
use Sopheak\Core\Http\Middleware\RequestId;
use Sopheak\Core\Services\AuditLogService;
use Sopheak\Core\Services\QueryCacheService;
use Sopheak\Core\Services\RecordApiResponseService;
use Sopheak\Core\Services\RecordConfigService;
use Sopheak\Core\Services\RecordService;
use Sopheak\Core\Support\CacheRequestContext;
use Sopheak\Core\Console\McpServerCommand;
use Sopheak\Core\Console\EnablePgsqlRlsCommand;
use Sopheak\Core\Console\BoostInstallCommand;
use Sopheak\Core\Console\AgentSetupCommand;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Sopheak\Core\Config\ConfigNamespaceBridge;
use Sopheak\Core\Support\LegacyNames;
use Sopheak\Core\Events\RecordCreated;
use Sopheak\Core\Events\RecordDeleted;
use Sopheak\Core\Events\RecordUpdated;
use Sopheak\Core\Authorization\PermissionRegistrar;
use Sopheak\Core\Contracts\Attachment\AttachmentMultipartDriver;
use Sopheak\Core\Services\AttachmentMultipart\S3MultipartDriver;
use Sopheak\Core\Listeners\InvalidateRecordCacheListener;
use Sopheak\Core\Listeners\LogRecordAuditListener;
use Sopheak\Core\Mcp\McpDriver;

class CoreSpLaravelApiProvider extends ServiceProvider
{
    public function register(): void
    {
        // Pass A: fold a client's published sp-*.php into the canonical
        // namespaces BEFORE the merges below, because sp-permissions.php reads
        // config('record.id_type') while it is being merged.
        ConfigNamespaceBridge::adopt($this->app['config']);

        $this->mergeConfigFrom(__DIR__ . '/../config/sp-api.php', 'sp-api');
        $this->mergeConfigFrom(__DIR__ . '/../config/sp-attachments.php', 'attachments');
        $this->mergeConfigFrom(__DIR__ . '/../config/sp-webhooks.php', 'webhooks');
        $this->mergeConfigFrom(__DIR__ . '/../config/sp-audit.php', 'audit');
        $this->mergeConfigFrom(__DIR__ . '/../config/sp-permissions.php', 'permissions');
        $this->mergeConfigFrom(__DIR__ . '/../config/sp-api-mcp.php', 'sp-api-mcp');

        // The `laravel` MCP driver needs laravel/mcp's own provider: its container
        // callback populates a tool's arguments and it adds the global middleware
        // that puts the OAuth discovery hint on a 401. Package auto-discovery
        // provides it, but an app with discovery off would not get it; registering a
        // provider twice is harmless. Done in a booting callback so the app's
        // configuration is final (a bare Testbench app applies its config after
        // register()), and so the provider still boots with the rest.
        $this->app->booting(function (): void {
            McpDriver::assertInstalled();
            if (McpDriver::isActive()) {
                $this->app->register(McpServiceProvider::class);
            }
        });


        $this->app->singleton('api.response', fn (): RecordApiResponseService => new RecordApiResponseService());
        $this->app->singleton(AuditLogService::class);
        $this->app->singleton(QueryCacheService::class);
        $this->app->scoped(CacheRequestContext::class);

        // Multipart direct uploads need the raw S3 client, which only exists
        // when the host app has the s3 driver installed. Bind the driver only
        // when the SDK is present; without it multipart endpoints report 422.
        if (class_exists(S3MultipartDriver::class)) {
            $this->app->bind(AttachmentMultipartDriver::class, S3MultipartDriver::class);
        }
    }

    /**
     * Keep errors Laravel raises outside the controllers inside the package's
     * `{success, error_code, message, errors, meta}` envelope: the unknown-table
     * 404 from the `{table}` route binding and the `throttle` middleware's 429.
     * Requests that did not match a package route keep Laravel's own rendering.
     */
    private function registerEnvelopeRenderers(): void
    {
        $handler = $this->app->make(ExceptionHandler::class);
        if (!method_exists($handler, 'renderable')) {
            return;
        }

        $isPackageRoute = static function (Request $request): bool {
            $route = $request->route();

            return is_object($route) && method_exists($route, 'gatherMiddleware')
                && in_array('request.id', $route->gatherMiddleware(), true);
        };

        $handler->renderable(static function (NotFoundHttpException $exception, Request $request) use ($isPackageRoute): ?JsonResponse {
            if (!$isPackageRoute($request) || !str_starts_with($exception->getMessage(), 'Dynamic Table [')) {
                return null;
            }

            return RecordApiResponseService::errorWrapped($exception->getMessage(), 404);
        });

        $handler->renderable(static function (ThrottleRequestsException $exception, Request $request) use ($isPackageRoute): ?JsonResponse {
            if (!$isPackageRoute($request)) {
                return null;
            }

            $response = RecordApiResponseService::errorWrapped('Too Many Requests', 429);
            foreach ($exception->getHeaders() as $name => $value) {
                $response->headers->set($name, is_array($value) ? $value : (string) $value);
            }

            return $response;
        });
    }

    public function boot(): void
    {
        // Pass B: mirror the resolved canonical values onto the sp-* names so a
        // migrated client can read either. In boot() rather than register() so
        // it reflects anything Testbench's getEnvironmentSetUp() changed.
        ConfigNamespaceBridge::mirror($this->app['config']);

        $this->reportDeprecatedConfigFiles();

        // Each group is published under its sp-api-* tag and, unchanged, under
        // the pre-SPAPI-147 legacy-prefixed tag so existing scripts keep working.
        $this->guardDirectConfigPublish();

        $this->publishesUnderBothTags([
            __DIR__ . '/../config/sp-api.php' => config_path('sp-api.php'),
            __DIR__ . '/../config/sp-audit.php' => config_path('sp-audit.php'),
            __DIR__ . '/../config/sp-record.php' => config_path('sp-record.php'),
            __DIR__ . '/../config/sp-attachments.php' => config_path('sp-attachments.php'),
            __DIR__ . '/../config/sp-webhooks.php' => config_path('sp-webhooks.php'),
            __DIR__ . '/../config/sp-permissions.php' => config_path('sp-permissions.php'),
            __DIR__ . '/../config/sp-api-mcp.php' => config_path('sp-api-mcp.php'),
        ], 'config');

        $this->publishesUnderBothTags([
            __DIR__ . '/../database/migrations/' => database_path('migrations'),
        ], 'migrations');

        $this->publishesUnderBothTags([
            __DIR__ . '/../resources/agent/skills/' => base_path('.agents/skills'),
            __DIR__ . '/../resources/agent/guidelines/' => base_path('.agents/rules'),
        ], 'agent');

        // Automatically load migrations from the package
        $this->loadMigrationsFrom(__DIR__ . '/../database/migrations');

        $this->loadViewsFrom(__DIR__ . '/../resources/views', 'sp-api');
        // Hosts that referenced or overrode the views under the old namespace.
        $this->loadViewsFrom(__DIR__ . '/../resources/views', LegacyNames::VIEW_NAMESPACE);

        // Load package routes
        $this->loadRoutesFrom(__DIR__ . '/../routes/api.php');
        $this->loadRoutesFrom(__DIR__ . '/../routes/web.php');

        // stdio servers for `mcp:start` / `mcp:inspector` and the
        // sp-api:mcp command, when the `laravel` MCP driver is selected.
        if (McpDriver::isActive()) {
            Mcp::local('sp-api', DataServer::class);
            Mcp::local('sp-api-schema', SchemaServer::class);
            // Handles earlier versions registered, for `mcp:start` scripts and clients.
            Mcp::local(LegacyNames::MCP_LOCAL_DATA_SERVER, DataServer::class);
            Mcp::local(LegacyNames::MCP_LOCAL_SCHEMA_SERVER, SchemaServer::class);
        }

        // Opt-in OAuth 2.1 discovery (protected-resource and authorization-server
        // metadata, dynamic client registration) for connectors that require it.
        if (McpDriver::isActive() && McpDriver::oauthEnabled()) {
            McpDriver::assertOAuthAvailable();
            Mcp::oauthRoutes();
        }

        $this->registerMcpResourceOAuth();

        $this->commands([
            McpServerCommand::class,
        ]);

        if ($this->app->runningInConsole()) {
            $commands = [
                SetupPackageCommand::class,
                ValidateSetupCommand::class,
                SyncRecordColumnsCommand::class,
                CleanAuditLogsCommand::class,
                CleanWebhookDeliveriesCommand::class,
                MigrateFromLegacyCommand::class,
                MakeRecordTableCommand::class,
                MakeMcpToolCommand::class,
                MakeMcpResourceCommand::class,
                MakeMcpPromptCommand::class,
                GenerateRecordTablesFromDatabaseCommand::class,
                ExportOpenApiCommand::class,
                ExportBrunoCommand::class,
                ExportPostmanCommand::class,
                ListTablesCommand::class,
                CacheStatusCommand::class,
                CleanTempAttachmentsCommand::class,
                EnablePgsqlRlsCommand::class,
                BoostInstallCommand::class,
                AgentSetupCommand::class,
            ];

            $commands = array_values(array_filter($commands, class_exists(...)));
            $this->commands($commands);
        }

        /** @var Router $router */
        $router = $this->app->make('router');
        $router->aliasMiddleware('request.id', RequestId::class);
        $router->aliasMiddleware('record.route.middleware', RecordRouteMiddleware::class);
        $router->aliasMiddleware('pgsql.tenant', SetPostgresTenantContext::class);

        Event::listen([RecordCreated::class, RecordUpdated::class, RecordDeleted::class], InvalidateRecordCacheListener::class);
        Event::listen([RecordCreated::class, RecordUpdated::class, RecordDeleted::class], LogRecordAuditListener::class);

        // The container is not rebuilt per request under Octane or in Testbench, so
        // scoped bindings alone are not enough for HTTP. Queue jobs are covered by
        // QueueServiceProvider's forgetScopedInstances().
        Event::listen(RouteMatched::class, static function (): void {
            app(CacheRequestContext::class)->reset();
        });

        if (config('permissions.enabled', false)) {
            $this->app->singleton(PermissionRegistrar::class);

            $this->app->booted(function (): void {
                try {
                    $registrar = app(PermissionRegistrar::class);
                    // Needs no database, so it runs before auto-registration,
                    // which fails until the permission tables are migrated.
                    $registrar->registerPermissions();
                    $registrar->autoRegisterFromConfig();
                } catch (Throwable) {
                    // Permission tables may not exist yet (pre-migration)
                    // Silently skip — auto-registration will happen on next boot
                }
            });
        }

        $this->registerEnvelopeRenderers();

        Route::bind('table', function (string $value): string {
            $tableConfig = RecordConfigService::getTableConfig($value);
            abort_if(! $tableConfig, 404, sprintf('Dynamic Table [%s] not found.', $value));

            return $value;
        });

        /**
         * @param Request     $request       HTTP request carrying query parameters.
         * @param bool        $isArray       When true, shape results as an array on the client side.
         * @param string      $orderBy       Default column to sort by when sortby is not provided.
         * @param mixed       $tenantId      Optional tenant ID value for multi-tenant scoping.
         *
         * @return array{
         *     data: mixed,
         *     meta: array,
         *     headers: array,
         *     filters: array,
         *     request: Request,
         *     cursor_meta: mixed
         * }
         */
        Builder::macro('applyRequestFilters', function (Request $request, bool $isArray = true, string $orderBy = 'id', mixed $tenantId = null, array $ignore = []): array {
            /** @var Builder $this */
            return RecordService::applyRequestFilters($request, $this, $tenantId, $isArray, $orderBy, $ignore);
        });
    }

    /**
     * @param array<string, string> $paths
     */
    private function publishesUnderBothTags(array $paths, string $suffix): void
    {
        $this->publishes($paths, 'sp-api-' . $suffix);
        $this->publishes($paths, LegacyNames::PUBLISH_TAG_PREFIX . $suffix);
    }

    /**
     * `vendor:publish --tag=sp-api-config` (or the legacy tag) writes the packaged DEFAULTS to the sp-* names, and
     * an sp-* file wins every key it shares with its old-named counterpart, so it would silently shadow a host's
     * customised pre-rename config file (the old package file, `config/record.php`, ...) while that file stays untouched.
     * `sp-api:setup` guards against this itself; this covers the direct publish.
     *
     * Laravel cannot veto a command from an event, so just before `vendor:publish` runs the shadowing files are
     * dropped from the packaged publish map (unless `--force` is given) and a warning names them. Only files whose
     * sp-* target does not exist yet are dropped; an existing target is left to vendor:publish's own rule.
     */
    private function guardDirectConfigPublish(): void
    {
        if (!$this->app->runningInConsole()) {
            return;
        }

        $this->app['events']->listen(CommandStarting::class, function (CommandStarting $event): void {
            if ('vendor:publish' !== $event->command) {
                return;
            }

            $input = $event->input;
            if ($input->hasParameterOption('--force')) {
                return;
            }

            $oldNamed = ConfigNamespaceBridge::deprecatedFiles();
            if (ConfigNamespaceBridge::hasLegacyNamespaceFile()) {
                $oldNamed[LegacyNames::CONFIG_FILE] = ConfigNamespaceBridge::NAMESPACE . '.php';
            }

            $blocked = [];
            foreach ($oldNamed as $old => $new) {
                if (!is_file(config_path($new))) {
                    $blocked[$old] = $new;
                }
            }

            if ([] === $blocked) {
                return;
            }

            $targets = array_map(config_path(...), $blocked);
            $dropped = [];
            foreach (array_keys(static::$publishes[static::class] ?? []) as $from) {
                if (in_array(static::$publishes[static::class][$from], $targets, true)) {
                    $dropped[] = $from;
                }
            }

            foreach ($dropped as $from) {
                unset(static::$publishes[static::class][$from]);
                foreach (array_keys(static::$publishGroups) as $group) {
                    unset(static::$publishGroups[$group][$from]);
                }
            }

            $event->output->writeln('<comment>sp-api: NOT published, an old-named config is still present and the sp-* file would take precedence over it for every key both set:</comment>');
            foreach ($blocked as $old => $new) {
                $event->output->writeln(sprintf('<comment>    config/%s  ->  config/%s</comment>', $old, $new));
            }

            $event->output->writeln('<comment>Rename your file (git mv config/OLD config/NEW) or pass --force to publish the packaged defaults anyway.</comment>');
        });
    }

    /**
     * Log one notice per deprecated (unprefixed) config file the client still has.
     *
     * Console-only, deliberately. boot() runs once per application instance,
     * which under Octane or a queue worker means once per worker — but PHP-FPM
     * is shared-nothing and boots the application afresh on every request, so
     * an unmigrated client with all five old files would otherwise get five
     * Log::info lines on *every* HTTP request at Laravel's default log level.
     * The notice's audience is a developer running artisan (migrate,
     * vendor:publish), not a request being served, so gate it on the console.
     *
     * Public so a test can exercise it without re-running the whole of boot().
     */
    public function reportDeprecatedConfigFiles(): void
    {
        if (!$this->app->runningInConsole()) {
            return;
        }

        if ((bool) config('sp-api.suppress_config_rename_notice', false)) {
            return;
        }

        $superseded = ConfigNamespaceBridge::supersededFiles();

        foreach (ConfigNamespaceBridge::deprecatedFiles() as $old => $new) {
            // "It keeps working" is only true while the old file is the only
            // one of the pair on disk. Once the sp-* counterpart exists too,
            // adopt() gives it precedence for every key both files set, so the
            // old file has stopped being fully in effect and telling the
            // client it still works would be a false promise.
            if (isset($superseded[$old])) {
                Log::warning(sprintf(
                    'sp-api: config/%s is deprecated AND no longer fully in effect — '
                    . 'config/%s is also present and its values win for every key both files set. '
                    . 'Copy anything you still need into config/%s and delete config/%s. '
                    . 'Set sp-api.suppress_config_rename_notice to silence this.',
                    $old,
                    $new,
                    $new,
                    $old
                ));

                continue;
            }

            Log::info(sprintf(
                'sp-api: config/%s is deprecated; rename it to config/%s. '
                . 'It keeps working — set sp-api.suppress_config_rename_notice to silence this.',
                $old,
                $new
            ));
        }
    }

    /**
     * The Data MCP endpoints as an OAuth protected resource, for any
     * authorization server. See McpResourceOAuth.
     */
    private function registerMcpResourceOAuth(): void
    {
        if (!config('record.mcp.enabled', false) || !McpResourceOAuth::enabled()) {
            return;
        }

        if (McpDriver::oauthEnabled()) {
            throw new RuntimeException('record.mcp.oauth (Passport discovery) and record.mcp.oauth_resource / oauth_authorization_servers both serve the protected resource metadata: set one.');
        }

        $this->app->make(Kernel::class)->pushMiddleware(McpOAuthChallenge::class);

        Route::get('/.well-known/oauth-protected-resource/{path?}', McpProtectedResourceController::class)
            ->where('path', '.*')
            ->name('mcp.resource-metadata');
    }
}
