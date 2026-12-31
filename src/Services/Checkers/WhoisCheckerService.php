<?php

namespace PeterSowah\Heimdall\Services\Checkers;

use Exception;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use PeterSowah\Heimdall\Models\Domain;
use PeterSowah\Heimdall\Support\HostGuard;

class WhoisCheckerService
{
    public function check(Domain $domain): array
    {
        $cacheKey = "heimdall:whois:{$domain->name}";

        $cached = Cache::get($cacheKey);

        if (is_array($cached)) {
            return $cached;
        }

        $result = $this->performWhoisLookup($domain->name);

        if ($result['value'] !== null) {
            Cache::put($cacheKey, $result, now()->addHours(12));
        }

        return $result;
    }

    private function performWhoisLookup(string $domainName): array
    {
        try {
            $tld = strtolower(substr(strrchr($domainName, '.'), 1));

            $rawResponse = '';
            $expiryDate = null;
            $whoisError = null;

            try {
                $whoisServer = $this->resolveWhoisServer($tld);

                if ($whoisServer !== null) {
                    $rawResponse = $this->query($whoisServer, $domainName);

                    $referral = $this->parseReferral($rawResponse);
                    if ($referral && strcasecmp($referral, $whoisServer) !== 0 && ! $this->parseExpiryDate($rawResponse)) {
                        $rawResponse = $this->query($referral, $domainName) ?: $rawResponse;
                    }

                    $expiryDate = $this->parseExpiryDate($rawResponse);
                }
            } catch (Exception $e) {
                $whoisError = $e->getMessage();
            }

            if (! $expiryDate) {
                $expiryDate = $this->rdapExpiry($domainName, $tld);
            }

            if (! $expiryDate && $whoisError !== null) {
                return [
                    'status' => 'error',
                    'value' => null,
                    'message' => $whoisError,
                    'raw_data' => [],
                ];
            }

            if (! $expiryDate) {
                return [
                    'status' => 'warning',
                    'value' => null,
                    'message' => 'Could not parse expiry date from WHOIS response',
                    'raw_data' => ['raw' => substr($rawResponse, 0, 2000)],
                ];
            }

            $daysUntilExpiry = (int) ceil(($expiryDate - time()) / 86400);

            $status = match (true) {
                $daysUntilExpiry <= 7 => 'critical',
                $daysUntilExpiry <= 30 => 'warning',
                default => 'ok',
            };

            return [
                'status' => $status,
                'value' => $daysUntilExpiry,
                'message' => "Domain expires in {$daysUntilExpiry} days",
                'raw_data' => [
                    'expiry_timestamp' => $expiryDate,
                    'raw' => substr($rawResponse, 0, 2000),
                ],
            ];
        } catch (Exception $e) {
            return [
                'status' => 'error',
                'value' => null,
                'message' => $e->getMessage(),
                'raw_data' => [],
            ];
        }
    }

    protected function query(string $server, string $query): string
    {
        $addresses = HostGuard::allowedAddresses($server);
        $target = isset($addresses[0]) ? HostGuard::formatForUrl($addresses[0]) : $server;

        $socket = @fsockopen($target, 43, $errno, $errstr, 10);

        if (! $socket) {
            throw new Exception("WHOIS connection to {$server} failed: {$errstr}");
        }

        stream_set_timeout($socket, 10);
        fwrite($socket, "{$query}\r\n");

        $response = '';
        while (! feof($socket)) {
            $chunk = fgets($socket, 512);

            if ($chunk === false) {
                break;
            }

            $response .= $chunk;
        }
        fclose($socket);

        return $response;
    }

    protected function rdapExpiry(string $domainName, string $tld): ?int
    {
        $base = $this->rdapBaseUrl($tld);

        if (! $base) {
            return null;
        }

        try {
            $response = Http::timeout(10)->acceptJson()->get(rtrim($base, '/').'/domain/'.$domainName);
        } catch (Exception) {
            return null;
        }

        if (! $response->successful()) {
            return null;
        }

        foreach ($response->json('events', []) as $event) {
            if (($event['eventAction'] ?? null) === 'expiration' && ! empty($event['eventDate'])) {
                $timestamp = strtotime($event['eventDate']);

                return $timestamp ?: null;
            }
        }

        return null;
    }

    protected function rdapBaseUrl(string $tld): ?string
    {
        $services = Cache::get('heimdall:rdap-bootstrap');

        if (! is_array($services) || $services === []) {
            try {
                $services = Http::timeout(10)->get('https://data.iana.org/rdap/dns.json')->json('services', []);
            } catch (Exception) {
                $services = [];
            }

            if (is_array($services) && $services !== []) {
                Cache::put('heimdall:rdap-bootstrap', $services, now()->addDays(7));
            }
        }

        foreach ($services ?: [] as [$tlds, $urls]) {
            if (in_array($tld, $tlds, true)) {
                foreach ($urls as $url) {
                    if (str_starts_with($url, 'https://')) {
                        return $url;
                    }
                }

                return $urls[0] ?? null;
            }
        }

        return null;
    }

    protected function parseReferral(string $raw): ?string
    {
        if (preg_match('/^[ \t]*(?:Registrar WHOIS Server|whois|refer):[ \t]*([a-z0-9.-]+)[ \t]*\r?$/im', $raw, $matches)) {
            $host = strtolower(rtrim($matches[1], '.'));

            return HostGuard::isValidHostname($host) ? $host : null;
        }

        return null;
    }

    protected function resolveWhoisServer(string $tld): ?string
    {
        $servers = [
            'com' => 'whois.verisign-grs.com',
            'net' => 'whois.verisign-grs.com',
            'org' => 'whois.publicinterestregistry.org',
            'io' => 'whois.nic.io',
            'ai' => 'whois.nic.ai',
            'co' => 'whois.registry.co',
            'uk' => 'whois.nic.uk',
            'de' => 'whois.denic.de',
        ];

        if (isset($servers[$tld])) {
            return $servers[$tld];
        }

        $cacheKey = "heimdall:whois-server:{$tld}";
        $cached = Cache::get($cacheKey);

        if (is_string($cached) && $cached !== '') {
            return $cached;
        }

        $server = $this->parseReferral($this->query('whois.iana.org', $tld));

        if ($server !== null) {
            Cache::put($cacheKey, $server, now()->addDays(7));
        }

        return $server;
    }

    protected function parseExpiryDate(string $raw): ?int
    {
        $patterns = [
            '/expir(?:y|ation|es)[^\n]*?:\s*([^\n]+)/i',
            '/Registry Expiry Date:\s*([^\n]+)/i',
            '/Expiry date:\s*([^\n]+)/i',
            '/paid-till:\s*([^\n]+)/i',
        ];

        foreach ($patterns as $pattern) {
            if (preg_match($pattern, $raw, $matches)) {
                $dateStr = trim($matches[1]);
                $timestamp = strtotime($dateStr);
                if ($timestamp !== false && $timestamp > 0) {
                    return $timestamp;
                }
            }
        }

        return null;
    }
}
