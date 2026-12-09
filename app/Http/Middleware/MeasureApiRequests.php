<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Redis;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

final class MeasureApiRequests
{
    public function handle(Request $request, Closure $next): Response
    {
        $start = hrtime(true);
        $response = $next($request);
        if ($request->is('api/*') && ! $request->is('api/v1/operations/*')) {
            try {
                $redis = Redis::connection('cache');
                $redis->hincrby('operations:requests', 'total', 1);
                $redis->hincrby('operations:requests', 'milliseconds', (int) ((hrtime(true) - $start) / 1000000));
                if ($response->getStatusCode() >= 500) {
                    $redis->hincrby('operations:requests', 'failures', 1);
                }
            } catch (Throwable) {
                // Telemetry cannot change the outcome of a committed financial operation.
            }
        }

        return $response;
    }
}
