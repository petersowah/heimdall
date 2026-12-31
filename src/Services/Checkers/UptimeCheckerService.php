<?php

namespace PeterSowah\Heimdall\Services\Checkers;

use Exception;
use Illuminate\Support\Facades\Http;
use PeterSowah\Heimdall\Models\Domain;
use PeterSowah\Heimdall\Support\HostGuard;
use Psr\Http\Message\UriInterface;
use RuntimeException;

class UptimeCheckerService
{
    public function check(Domain $domain): array
    {
        if (! HostGuard::isAllowed($domain->name)) {
            return [
                'status' => 'error',
                'value' => null,
                'message' => 'Host resolves to a private or reserved address',
                'raw_data' => [],
            ];
        }

        try {
            $startTime = microtime(true);

            $response = Http::timeout(10)
                ->withoutVerifying()
                ->withOptions([
                    'allow_redirects' => [
                        'max' => 5,
                        'protocols' => ['http', 'https'],
                        'on_redirect' => function ($request, $response, UriInterface $uri) {
                            if (! HostGuard::isAllowed($uri->getHost())) {
                                throw new RuntimeException("Redirect to disallowed host {$uri->getHost()}");
                            }
                        },
                    ],
                ])
                ->get("https://{$domain->name}");

            $responseTimeMs = (int) round((microtime(true) - $startTime) * 1000);
            $httpStatus = $response->status();

            $status = match (true) {
                $httpStatus >= 400 => 'critical',
                $httpStatus >= 300 || $responseTimeMs > 3000 => 'warning',
                default => 'ok',
            };

            return [
                'status' => $status,
                'value' => $responseTimeMs,
                'message' => "HTTP {$httpStatus} in {$responseTimeMs}ms",
                'raw_data' => [
                    'http_status' => $httpStatus,
                    'response_time_ms' => $responseTimeMs,
                ],
            ];
        } catch (Exception $e) {
            return [
                'status' => 'critical',
                'value' => null,
                'message' => "Request failed: {$e->getMessage()}",
                'raw_data' => ['error' => $e->getMessage()],
            ];
        }
    }
}
