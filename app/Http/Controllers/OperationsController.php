<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

final class OperationsController
{
    public function __invoke(Request $request, string $operation): Response
    {
        $token = config('operations.token');
        if (! is_string($token) || strlen($token) < 32 || ! hash_equals($token, (string) $request->bearerToken())) {
            return response()->json(['status' => 'not_found'], 404, ['Cache-Control' => 'no-store']);
        }
        try {
            DB::select('select 1');
            Redis::connection('sessions')->ping();
            $redis = Redis::connection('cache');
            $redis->ping();
            if ($operation === 'ready') {
                return response()->json(['status' => 'ready', 'version' => config('operations.version')], 200, ['Cache-Control' => 'no-store']);
            }
            $values = $redis->hgetall('operations:requests');
            $body = "# TYPE bacurim_requests_total counter\nbacurim_requests_total ".(int) ($values['total'] ?? 0)."\n";
            $body .= "# TYPE bacurim_failures_total counter\nbacurim_failures_total ".(int) ($values['failures'] ?? 0)."\n";
            $body .= "# TYPE bacurim_request_duration_seconds_sum counter\nbacurim_request_duration_seconds_sum ".number_format(((int) ($values['milliseconds'] ?? 0)) / 1000, 3, '.', '')."\n";

            return response($body, 200, ['Content-Type' => 'text/plain; version=0.0.4', 'Cache-Control' => 'no-store']);
        } catch (Throwable) {
            return response()->json(['status' => 'unavailable'], 503, ['Cache-Control' => 'no-store']);
        }
    }
}
