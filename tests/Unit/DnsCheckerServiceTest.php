<?php

use PeterSowah\Heimdall\Models\Domain;
use PeterSowah\Heimdall\Services\Checkers\DnsCheckerService;

function fakeDns(array ...$lookups): DnsCheckerService
{
    return new class($lookups) extends DnsCheckerService
    {
        public function __construct(private array $lookups) {}

        protected function lookup(string $host): array
        {
            return count($this->lookups) > 1 ? array_shift($this->lookups) : $this->lookups[0];
        }
    };
}

$original = [
    ['type' => 'A', 'ip' => '93.184.216.34', 'ttl' => 300],
    ['type' => 'NS', 'target' => 'a.iana-servers.net', 'ttl' => 300],
];

$changed = [
    ['type' => 'A', 'ip' => '203.0.113.9', 'ttl' => 60],
    ['type' => 'NS', 'target' => 'a.iana-servers.net', 'ttl' => 300],
];

it('builds a fingerprint that ignores ttl and order', function () use ($original) {
    $service = new DnsCheckerService;

    $reordered = array_reverse(array_map(fn ($r) => ['ttl' => 1] + $r, $original));

    expect($service->fingerprint($reordered))->toBe($service->fingerprint($original))
        ->and($service->fingerprint($original))->toBe(['A 93.184.216.34', 'NS a.iana-servers.net']);
});

it('reports ok when there is no previous snapshot', function () use ($original) {
    $result = fakeDns($original)->check(new Domain(['name' => 'example.com']));

    expect($result['status'])->toBe('ok')
        ->and($result['raw_data']['changed'])->toBeFalse()
        ->and($result['raw_data']['fingerprint'])->toBe(['A 93.184.216.34', 'NS a.iana-servers.net']);
});

it('flags added and removed records', function () use ($original, $changed) {
    $previous = fakeDns($original)->check(new Domain(['name' => 'example.com']))['raw_data'];

    $result = fakeDns($changed)->check(new Domain(['name' => 'example.com']), $previous);

    expect($result['status'])->toBe('warning')
        ->and($result['raw_data']['changed'])->toBeTrue()
        ->and($result['raw_data']['added'])->toBe(['A 203.0.113.9'])
        ->and($result['raw_data']['removed'])->toBe(['A 93.184.216.34'])
        ->and($result['message'])->toBe('DNS records changed: added A 203.0.113.9; removed A 93.184.216.34');
});

it('ignores a change that does not survive a second lookup', function () use ($original, $changed) {
    $previous = fakeDns($original)->check(new Domain(['name' => 'example.com']))['raw_data'];

    $result = fakeDns($changed, $original)->check(new Domain(['name' => 'example.com']), $previous);

    expect($result['status'])->toBe('ok')
        ->and($result['raw_data']['changed'])->toBeFalse()
        ->and($result['raw_data']['fingerprint'])->toBe($previous['fingerprint']);
});

it('does not treat snapshots from before fingerprints existed as a baseline', function () use ($changed) {
    $result = fakeDns($changed)->check(new Domain(['name' => 'example.com']), ['records' => [['type' => 'A', 'ip' => '1.1.1.1']]]);

    expect($result['raw_data']['changed'])->toBeFalse();
});

it('is critical when no records are found', function () {
    $result = fakeDns([])->check(new Domain(['name' => 'example.com']));

    expect($result['status'])->toBe('critical');
});

it('reports an error instead of a removal when a record lookup fails', function () use ($original) {
    $previous = fakeDns($original)->check(new Domain(['name' => 'example.com']))['raw_data'];

    $service = new class extends DnsCheckerService
    {
        protected function query(string $host, int $type): array|false
        {
            return match ($type) {
                DNS_A => [['type' => 'A', 'ip' => '93.184.216.34']],
                DNS_NS => false,
                default => [],
            };
        }
    };

    $result = $service->check(new Domain(['name' => 'example.com']), $previous);

    expect($result['status'])->toBe('error')
        ->and($result['message'])->toBe('DNS lookup for NS records failed')
        ->and($result['raw_data'])->toBe([]);
});

it('retries a failed record lookup once before giving up', function () {
    $service = new class extends DnsCheckerService
    {
        public int $nsCalls = 0;

        protected function query(string $host, int $type): array|false
        {
            if ($type === DNS_NS && ++$this->nsCalls === 1) {
                return false;
            }

            return $type === DNS_A ? [['type' => 'A', 'ip' => '93.184.216.34']] : [];
        }
    };

    expect($service->check(new Domain(['name' => 'example.com']))['status'])->toBe('ok')
        ->and($service->nsCalls)->toBe(2);
});

it('keeps the change message short and the full diff in raw data', function () {
    $many = array_map(fn ($i) => ['type' => 'NS', 'target' => "ns{$i}.a-rather-long-nameserver-hostname.example.net"], range(1, 8));
    $previous = fakeDns([['type' => 'A', 'ip' => '93.184.216.34']])->check(new Domain(['name' => 'example.com']))['raw_data'];

    $result = fakeDns(array_merge([['type' => 'A', 'ip' => '93.184.216.34']], $many))->check(new Domain(['name' => 'example.com']), $previous);

    expect(mb_strlen($result['message']))->toBeLessThanOrEqual(255)
        ->and($result['raw_data']['added'])->toHaveCount(8);
});
