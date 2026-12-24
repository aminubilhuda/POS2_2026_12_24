<?php

use App\Http\Middleware\EnsureLicenseActive;
use App\Http\Middleware\EnsureUserActive;
use App\Http\Middleware\LocalOnlyMiddleware;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Spatie\Permission\Middleware\PermissionMiddleware;
use Spatie\Permission\Middleware\RoleMiddleware;

$app = Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->alias([
            'local.only' => LocalOnlyMiddleware::class,
            'license.active' => EnsureLicenseActive::class,
            'user.active' => EnsureUserActive::class,
            'permission' => PermissionMiddleware::class,
            'role' => RoleMiddleware::class,
        ]);

        $middleware->prependToGroup('api', LocalOnlyMiddleware::class);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );
    })->create();

// Desktop installer mode: keep .env, storage/, and cache in writable user data directory (%LOCALAPPDATA%\TokoKuPOS)
if (($dataDir = getenv('POS_DATA_DIR')) && is_string($dataDir) && $dataDir !== '') {
    // Laravel's default absoluteCachePathPrefixes is only ['/', '\\'] — add Windows drive-letter prefix (e.g. C:\, C:/)
    if (preg_match('/^([A-Za-z]):/', $dataDir, $m)) {
        $drive = $m[1];
        foreach ([strtoupper($drive), strtolower($drive)] as $d) {
            $app->addAbsoluteCachePathPrefix("{$d}:\\");
            $app->addAbsoluteCachePathPrefix("{$d}:/");
        }
    }
    $app->useEnvironmentPath($dataDir);
    $app->useStoragePath(rtrim($dataDir, "\\/").DIRECTORY_SEPARATOR.'storage');
}

return $app;
