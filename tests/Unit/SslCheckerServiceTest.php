<?php

use PeterSowah\Heimdall\Models\Domain;
use PeterSowah\Heimdall\Services\Checkers\SslCheckerService;
use PeterSowah\Heimdall\Support\HostGuard;

function certExpiringIn(int $days): array
{
    return [
        'subject' => ['CN' => 'example.com'],
        'issuer' => ['CN' => 'Test CA'],
        'validFrom_time_t' => time() - 86400,
        'validTo_time_t' => time() + ($days * 86400),
    ];
}

it('is ok for a trusted certificate with plenty of time left', function () {
    $result = (new SslCheckerService)->evaluate(certExpiringIn(90));

    expect($result['status'])->toBe('ok')
        ->and($result['raw_data']['verified'])->toBeTrue();
});

it('warns inside 30 days and is critical inside 7', function () {
    expect((new SslCheckerService)->evaluate(certExpiringIn(20))['status'])->toBe('warning')
        ->and((new SslCheckerService)->evaluate(certExpiringIn(5))['status'])->toBe('critical');
});

it('is critical for an untrusted certificate even with time left', function () {
    $result = (new SslCheckerService)->evaluate(certExpiringIn(200), 'certificate verify failed');

    expect($result['status'])->toBe('critical')
        ->and($result['message'])->toContain('not trusted: certificate verify failed')
        ->and($result['raw_data']['verified'])->toBeFalse();
});

it('is critical for an expired certificate', function () {
    $result = (new SslCheckerService)->evaluate(certExpiringIn(-3));

    expect($result['status'])->toBe('critical')
        ->and($result['message'])->toContain('expired');
});

function sslWithAttempts(array ...$attempts): SslCheckerService
{
    return new class($attempts) extends SslCheckerService
    {
        public array $calls = [];

        public function __construct(private array $attempts) {}

        protected function fetchCertificate(string $host, string $address, bool $verify): array
        {
            $this->calls[] = [$address, $verify];

            return array_shift($this->attempts);
        }
    };
}

it('retries a transport failure with verification instead of reporting an untrusted certificate', function () {
    $service = sslWithAttempts(
        ['cert' => null, 'error' => 'Connection timed out', 'verification_failed' => false],
        ['cert' => certExpiringIn(90), 'error' => null, 'verification_failed' => false],
    );

    $result = $service->check(new Domain(['name' => 'example.com']));

    expect($result['status'])->toBe('ok')
        ->and($service->calls)->toBe([['93.184.216.34', true], ['93.184.216.34', true]]);
});

it('reports a connection error when transport keeps failing', function () {
    $service = sslWithAttempts(
        ['cert' => null, 'error' => 'Connection timed out', 'verification_failed' => false],
        ['cert' => null, 'error' => 'Connection timed out', 'verification_failed' => false],
    );

    $result = $service->check(new Domain(['name' => 'example.com']));

    expect($result['status'])->toBe('error')
        ->and($result['message'])->toBe('Cannot connect: Connection timed out')
        ->and(collect($service->calls)->pluck(1)->all())->toBe([true, true]);
});

it('falls back to an unverified connection only after verification fails', function () {
    $service = sslWithAttempts(
        ['cert' => null, 'error' => 'certificate verify failed', 'verification_failed' => true],
        ['cert' => certExpiringIn(90), 'error' => null, 'verification_failed' => false],
    );

    $result = $service->check(new Domain(['name' => 'example.com']));

    expect($result['status'])->toBe('critical')
        ->and($result['message'])->toContain('not trusted: certificate verify failed')
        ->and($service->calls)->toBe([['93.184.216.34', true], ['93.184.216.34', false]]);
});

it('does not connect to a host that resolves to a private address', function () {
    HostGuard::resolveUsing(fn () => ['10.0.0.1']);
    $service = sslWithAttempts();

    expect($service->check(new Domain(['name' => 'example.com']))['status'])->toBe('error')
        ->and($service->calls)->toBe([]);
});

it('tries the next vetted address when one cannot be reached', function () {
    HostGuard::resolveUsing(fn () => ['2606:2800:220:1::1', '93.184.216.34']);

    $service = sslWithAttempts(
        ['cert' => null, 'error' => 'Network is unreachable', 'verification_failed' => false],
        ['cert' => certExpiringIn(90), 'error' => null, 'verification_failed' => false],
    );

    expect($service->check(new Domain(['name' => 'example.com']))['status'])->toBe('ok')
        ->and(collect($service->calls)->pluck(0)->all())->toBe(['2606:2800:220:1::1', '93.184.216.34']);
});
