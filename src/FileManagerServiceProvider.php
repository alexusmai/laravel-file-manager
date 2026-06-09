<?php

namespace Alexusmai\LaravelFileManager;

use Alexusmai\LaravelFileManager\Middleware\FileManagerACL;
use Alexusmai\LaravelFileManager\Services\ACLService\ACLRepository;
use Alexusmai\LaravelFileManager\Services\ConfigService\ConfigRepository;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

class FileManagerServiceProvider extends ServiceProvider
{
    /**
     * Bootstrap the application services.
     *
     * @return void
     */
    public function boot()
    {
        // routes
        $this->configureRoutes();

        // views
        $this->loadViewsFrom(__DIR__.'/../resources/views', 'file-manager');

        // publish config
        $this->publishes([
            __DIR__
            .'/../config/file-manager.php' => config_path('file-manager.php'),
        ], 'fm-config');

        // publish views
        $this->publishes([
            __DIR__
            .'/../resources/views' => resource_path('views/vendor/file-manager'),
        ], 'fm-views');

        // publish js and css files - vue-file-manager module
        $this->publishes([
            __DIR__
            .'/../resources/assets' => public_path('vendor/file-manager'),
        ], 'fm-assets');

        // publish migrations
        $this->publishes([
            __DIR__
            .'/../migrations' => database_path('migrations'),
        ], 'fm-migrations');
    }

    /**
     * Register the application services.
     *
     * @return void
     */
    public function register()
    {
        $this->mergeConfigFrom(
            __DIR__.'/../config/file-manager.php',
            'file-manager'
        );

        // Config Repository
        $this->app->bind(
            ConfigRepository::class,
            $this->app['config']['file-manager.configRepository']
        );

        // ACL Repository
        $this->app->bind(
            ACLRepository::class,
            $this->app->make(ConfigRepository::class)->getAclRepository()
        );

        // register ACL middleware
        $this->app['router']->aliasMiddleware('fm-acl', FileManagerACL::class);
    }

    /**
     * Configure the routes offered by the application
     * @return void
     */
    protected function configureRoutes() {
        if(!FileManager::$registersRoutes) return;

        $config = resolve(ConfigRepository::class);

        // App middleware list
        $middleware = $config->getMiddleware();

        /**
         * If ACL ON add "fm-acl" middleware to array
         */
        if ($config->getAcl()) {
            $middleware[] = 'fm-acl';
        }

        Route::group([
            'middleware' => $middleware,
            'prefix'     => $config->getRoutePrefix(),
        ], fn() => FileManager::routes());
    }
}
