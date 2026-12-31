<?php

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use PeterSowah\Heimdall\Models\Domain;
use PeterSowah\Heimdall\Services\Checkers\WhoisCheckerService;
use PeterSowah\Heimdall\Support\HostGuard;
use PeterSowah\Heimdall\Support\HostNotAllowedException;

function rdapBootstrap(): array
{
    return ['services' => [[['dev'], ['https://rdap.example-registry.test/']]]];
}

it('falls back to rdap when the whois connection fails', function () {
    Http::fake([
        'https://data.iana.org/rdap/dns.json' => Http::response(rdapBootstrap()),
        'https://rdap.example-registry.test/domain/example.dev' => Http::response([
            'events' => [['eventAction' => 'expiration', 'eventDate' => now()->addDays(100)->toIso8601String()]],
        ]),
    ]);

    $service = new class extends WhoisCheckerService
    {
        protected function query(string $server, string $query): string
        {
            throw new Exception("WHOIS connection to {$server} failed: timed out");
        }
    };

    $result = $service->check(new Domain(['name' => 'example.dev']));

    expect($result['status'])->toBe('ok')
        ->and($result['value'])->toBeGreaterThanOrEqual(99);
});

it('reports the whois error when rdap has nothing either', function () {
    Http::fake(['*' => Http::response([], 503)]);

    $service = new class extends WhoisCheckerService
    {
        protected function query(string $server, string $query): string
        {
            throw new Exception("WHOIS connection to {$server} failed: timed out");
        }
    };

    $result = $service->check(new Domain(['name' => 'example.dev']));

    expect($result['status'])->toBe('error')
        ->and($result['message'])->toContain('failed: timed out');
});

it('does not cache a failed rdap bootstrap', function () {
    Http::fakeSequence('https://data.iana.org/rdap/dns.json')
        ->push([], 503)
        ->push(rdapBootstrap());

    $service = new class extends WhoisCheckerService
    {
        public function base(string $tld): ?string
        {
            return $this->rdapBaseUrl($tld);
        }
    };

    expect($service->base('dev'))->toBeNull()
        ->and(Cache::has('heimdall:rdap-bootstrap'))->toBeFalse()
        ->and($service->base('dev'))->toBe('https://rdap.example-registry.test/')
        ->and(Cache::has('heimdall:rdap-bootstrap'))->toBeTrue();
});

it('does not cache a missing whois server referral', function () {
    $service = new class extends WhoisCheckerService
    {
        public array $responses = ["% no referral here\n", "refer: whois.nic.example\n"];

        protected function query(string $server, string $query): string
        {
            return array_shift($this->responses);
        }

        public function server(string $tld): ?string
        {
            return $this->resolveWhoisServer($tld);
        }
    };

    expect($service->server('example'))->toBeNull()
        ->and($service->server('example'))->toBe('whois.nic.example')
        ->and(Cache::get('heimdall:whois-server:example'))->toBe('whois.nic.example');
});

it('ignores referrals that are not hostnames', function (string $referral) {
    $service = new class extends WhoisCheckerService
    {
        public function referral(string $raw): ?string
        {
            return $this->parseReferral($raw);
        }
    };

    expect($service->referral("refer: {$referral}\n"))->toBeNull();
})->with(['127.0.0.1', '10.0.0.1', 'localhost']);

it('refuses to query a whois server that resolves to a private address', function () {
    HostGuard::resolveUsing(fn () => ['127.0.0.1']);

    $service = new class extends WhoisCheckerService
    {
        public function ask(string $server): string
        {
            return $this->query($server, 'example.com');
        }
    };

    $service->ask('whois.evil.example');
})->throws(HostNotAllowedException::class);
