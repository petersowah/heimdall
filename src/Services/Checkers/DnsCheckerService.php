<?php

namespace PeterSowah\Heimdall\Services\Checkers;

use Exception;
use PeterSowah\Heimdall\Models\Domain;

class DnsCheckerService
{
    public function check(Domain $domain, ?array $previous = null): array
    {
        try {
            $records = $this->lookup($domain->name);

            if (empty($records)) {
                return [
                    'status' => 'critical',
                    'value' => null,
                    'message' => 'No DNS records found',
                    'raw_data' => [],
                ];
            }

            $fingerprint = $this->fingerprint($records);
            $previousFingerprint = $this->previousFingerprint($previous);

            if ($previousFingerprint !== null && $previousFingerprint !== $fingerprint) {
                $confirmed = $this->fingerprint($this->lookup($domain->name));

                if ($confirmed === $fingerprint) {
                    $added = array_values(array_diff($fingerprint, $previousFingerprint));
                    $removed = array_values(array_diff($previousFingerprint, $fingerprint));

                    return [
                        'status' => 'warning',
                        'value' => count($records),
                        'message' => $this->describeChanges($added, $removed),
                        'raw_data' => [
                            'records' => $records,
                            'fingerprint' => $fingerprint,
                            'changed' => true,
                            'added' => $added,
                            'removed' => $removed,
                        ],
                    ];
                }

                $fingerprint = $previousFingerprint;
            }

            return [
                'status' => 'ok',
                'value' => count($records),
                'message' => count($records).' DNS records found',
                'raw_data' => [
                    'records' => $records,
                    'fingerprint' => $fingerprint,
                    'changed' => false,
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

    public function fingerprint(array $records): array
    {
        $entries = [];

        foreach ($records as $record) {
            $type = $record['type'] ?? null;

            $value = match ($type) {
                'A' => $record['ip'] ?? null,
                'AAAA' => $record['ipv6'] ?? null,
                'MX' => isset($record['target']) ? ($record['pri'] ?? 0).' '.strtolower($record['target']) : null,
                'NS', 'CNAME' => isset($record['target']) ? strtolower($record['target']) : null,
                default => null,
            };

            if ($value !== null) {
                $entries[] = "{$type} {$value}";
            }
        }

        $entries = array_values(array_unique($entries));
        sort($entries);

        return $entries;
    }

    protected function lookup(string $host): array
    {
        $records = [];

        foreach ([DNS_A, DNS_AAAA, DNS_MX, DNS_NS, DNS_CNAME] as $type) {
            $result = @dns_get_record($host, $type);
            if ($result !== false) {
                $records = array_merge($records, $result);
            }
        }

        return $records;
    }

    protected function previousFingerprint(?array $previous): ?array
    {
        if (! $previous) {
            return null;
        }

        if (isset($previous['fingerprint']) && is_array($previous['fingerprint'])) {
            return $previous['fingerprint'];
        }

        return null;
    }

    protected function describeChanges(array $added, array $removed): string
    {
        $parts = [];

        if ($added !== []) {
            $parts[] = 'added '.implode(', ', $added);
        }

        if ($removed !== []) {
            $parts[] = 'removed '.implode(', ', $removed);
        }

        return 'DNS records changed: '.implode('; ', $parts);
    }
}
