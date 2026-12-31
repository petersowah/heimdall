<?php

namespace PeterSowah\Heimdall\Services\Checkers;

use Exception;
use GuzzleHttp\Psr7\Uri;
use GuzzleHttp\Psr7\UriResolver;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use PeterSowah\Heimdall\Models\Domain;
use PeterSowah\Heimdall\Support\HostGuard;
use PeterSowah\Heimdall\Support\HostNotAllowedException;
use RuntimeException;

class UptimeCheckerService
{
    public const MAX_REDIRECTS = 5;

    public function check(Domain $domain): array
    {
        try {
            HostGuard::allowedAddresses($domain->name);
        } catch (HostNotAllowedException $e) {
            return [
                'status' => 'error',
                'value' => null,
                'message' => $e->getMessage(),
                'raw_data' => [],
            ];
        }

        try {
            $startTime = microtime(true);

            $response = $this->follow(new Uri("https://{$domain->name}"));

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

    protected function follow(Uri $uri): Response
    {
        for ($hop = 0; $hop <= self::MAX_REDIRECTS; $hop++) {
            $response = $this->request($uri);

            $location = $response->header('Location');

            if (! $response->redirect() || $location === '') {
                return $response;
            }

            if ($hop === self::MAX_REDIRECTS) {
                return $response;
            }

            $next = UriResolver::resolve($uri, new Uri($location));

            if (! in_array($next->getScheme(), ['http', 'https'], true)) {
                throw new RuntimeException("Redirect to unsupported scheme {$next->getScheme()}");
            }

            $uri = $next;
        }

        return $response;
    }

    protected function request(Uri $uri): Response
    {
        return Http::timeout(10)
            ->withoutVerifying()
            ->withOptions($this->requestOptions($uri))
            ->get((string) $uri);
    }

    protected function requestOptions(Uri $uri): array
    {
        $host = $uri->getHost();

        try {
            $addresses = HostGuard::allowedAddresses($host);
        } catch (HostNotAllowedException $e) {
            throw new RuntimeException("Redirect to disallowed host {$host}");
        }

        $options = ['allow_redirects' => false];

        if ($addresses !== [] && HostGuard::ipLiteral($host) === null) {
            $port = $uri->getPort() ?? ($uri->getScheme() === 'http' ? 80 : 443);
            $options['curl'] = [
                CURLOPT_RESOLVE => [
                    "{$host}:{$port}:".implode(',', array_map([HostGuard::class, 'formatForUrl'], $addresses)),
                ],
            ];
        }

        return $options;
    }
}
