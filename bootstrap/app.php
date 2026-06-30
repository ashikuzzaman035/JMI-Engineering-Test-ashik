<?php

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;

return Application::configure(basePath: dirname(__DIR__))
	->withRouting(
		web: __DIR__ . '/../routes/web.php',
		api: __DIR__ . '/../routes/api.php',
		commands: __DIR__ . '/../routes/console.php',
		health: '/up',
	)
	->withMiddleware(function (Middleware $middleware) {
		// statefulApi() removed — this is a pure Bearer-token API with no SPA
		// cookie session. Keeping statefulApi() caused Sanctum to treat requests
		// from localhost as stateful, making the Authenticate middleware attempt
		// a redirect to route('login') — which does not exist — producing HTML
		// error responses instead of the expected JSON 401. Removing this line
		// fixes that behaviour with no impact on token-based authentication.
	})
	->withExceptions(function (Exceptions $exceptions) {
		$exceptions->shouldRenderJsonWhen(
			fn ($request) => $request->is('api/*') || $request->expectsJson()
		);
	})->create();
