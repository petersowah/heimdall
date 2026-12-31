<?php

namespace PeterSowah\Heimdall\Services\Checkers;

use Exception;
use PeterSowah\Heimdall\Models\Domain;
use PeterSowah\Heimdall\Support\HostGuard;
use PeterSowah\Heimdall\Support\HostNotAllowedException;

class SslCheckerService
{
    public function check(Domain $domain): array
    {
        try {
            $addresses = HostGuard::allowedAddresses($domain->name);
        } catch (HostNotAllowedException $e) {
            return $this->result('error', null, $e->getMessage());
        }

        $candidates = $addresses ?: [$domain->name];

        if (count($candidates) === 1) {
            $candidates[] = $candidates[0];
        }

        try {
            foreach ($candidates as $target) {
                $verified = $this->fetchCertificate($domain->name, $target, true);

                if ($verified['cert'] || $verified['verification_failed']) {
                    break;
                }
            }

            if ($verified['cert']) {
                return $this->evaluate($verified['cert']);
            }

            if (! $verified['verification_failed']) {
                return $this->result('error', null, 'Cannot connect: '.($verified['error'] ?? 'no certificate presented'));
            }

            $unverified = $this->fetchCertificate($domain->name, $target, false);

            if (! $unverified['cert']) {
                return $this->result('error', null, 'Cannot connect: '.($unverified['error'] ?? $verified['error'] ?? 'no certificate presented'));
            }

            return $this->evaluate($unverified['cert'], $verified['error'] ?? 'certificate verification failed');
        } catch (Exception $e) {
            return $this->result('error', null, $e->getMessage());
        }
    }

    public function evaluate(array $cert, ?string $verificationError = null): array
    {
        $validTo = $cert['validTo_time_t'];
        $daysUntilExpiry = (int) ceil(($validTo - time()) / 86400);
        $commonName = $cert['subject']['CN'] ?? 'unknown';

        $rawData = [
            'subject' => $cert['subject'] ?? [],
            'issuer' => $cert['issuer'] ?? [],
            'valid_from' => $cert['validFrom_time_t'] ?? null,
            'valid_to' => $validTo,
            'verified' => $verificationError === null,
            'verification_error' => $verificationError,
        ];

        if ($daysUntilExpiry <= 0) {
            return $this->result('critical', $daysUntilExpiry, "SSL certificate expired ({$commonName})", $rawData);
        }

        if ($verificationError !== null) {
            return $this->result('critical', $daysUntilExpiry, "SSL certificate is not trusted: {$verificationError} ({$commonName})", $rawData);
        }

        $status = match (true) {
            $daysUntilExpiry <= 7 => 'critical',
            $daysUntilExpiry <= 30 => 'warning',
            default => 'ok',
        };

        return $this->result($status, $daysUntilExpiry, "SSL expires in {$daysUntilExpiry} days ({$commonName})", $rawData);
    }

    protected function fetchCertificate(string $host, string $address, bool $verify): array
    {
        $context = stream_context_create([
            'ssl' => [
                'capture_peer_cert' => true,
                'verify_peer' => $verify,
                'verify_peer_name' => $verify,
                'peer_name' => $host,
                'SNI_enabled' => true,
            ],
        ]);

        $warnings = [];
        set_error_handler(function (int $severity, string $message) use (&$warnings) {
            $warnings[] = $message;

            return true;
        });

        try {
            $socket = stream_socket_client('ssl://'.HostGuard::formatForUrl($address).':443', $errno, $errstr, 10, STREAM_CLIENT_CONNECT, $context);
        } finally {
            restore_error_handler();
        }

        if (! $socket) {
            return [
                'cert' => null,
                'error' => $this->describeFailure($warnings, $errstr),
                'verification_failed' => $this->isVerificationFailure($warnings, $errno),
            ];
        }

        $params = stream_context_get_params($socket);
        fclose($socket);

        $cert = openssl_x509_parse($params['options']['ssl']['peer_certificate'] ?? '');

        return ['cert' => $cert ?: null, 'error' => null, 'verification_failed' => false];
    }

    protected function isVerificationFailure(array $warnings, int $errno): bool
    {
        if ($errno !== 0) {
            return false;
        }

        foreach ($warnings as $warning) {
            if (preg_match('/certificate verify failed|did not match expected|self[- ]signed|unable to get local issuer|certificate has expired|unable to verify/i', $warning)) {
                return true;
            }
        }

        return false;
    }

    protected function describeFailure(array $warnings, ?string $errstr): ?string
    {
        foreach ($warnings as $warning) {
            if (preg_match('/error:[0-9A-F]+:[^:]*:[^:]*:([^\n]+)/i', $warning, $matches)) {
                return trim($matches[1]);
            }

            if (str_contains($warning, 'did not match expected')) {
                return trim(preg_replace('/^stream_socket_client\(\):\s*/', '', $warning));
            }
        }

        if ($errstr) {
            return trim($errstr);
        }

        return isset($warnings[0]) ? trim(preg_replace('/^stream_socket_client\(\):\s*/', '', $warnings[0])) : null;
    }

    protected function result(string $status, ?int $value, string $message, array $rawData = []): array
    {
        return [
            'status' => $status,
            'value' => $value,
            'message' => $message,
            'raw_data' => $rawData,
        ];
    }
}
