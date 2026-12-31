<?php

use PeterSowah\Heimdall\Services\Checkers\SslCheckerService;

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
