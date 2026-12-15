<?php

use App\Exceptions\ApiExceptions;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware) {
        $middleware->redirectGuestsTo(
            fn (Request $request) => $request->is('api', 'api/*') ? null : route('login')
        );
    })
    ->withSchedule(function (Schedule $schedule) {
        $schedule->command('inventario:revisar-incidencias')->dailyAt('00:05')->timezone('Europe/Madrid')->withoutOverlapping(30);
        $schedule->command('inventario:enviar-avisos')->everyMinute()->withoutOverlapping(20);
    })
    ->withExceptions(function (Exceptions $exceptions) {
        ApiExceptions::configure($exceptions);
    })->create();
