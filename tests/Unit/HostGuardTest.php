<?php

use PeterSowah\Heimdall\Support\HostGuard;

it('accepts public hostnames', function (string $host) {
    expect(HostGuard::isValidHostname($host))->toBeTrue();
})->with(['example.com', 'sub.example.co.uk', 'xn--bcher-kva.example', 'a-b.dev']);

it('rejects things that are not hostnames', function (string $host) {
    expect(HostGuard::isValidHostname($host))->toBeFalse();
})->with(['localhost', '127.0.0.1', '10.0.0.1', '-bad.com', 'bad-.com', 'exa mple.com', 'example.com:443', 'example.com/path']);

it('rejects private and reserved addresses', function (string $address) {
    expect(HostGuard::isPublicAddress($address))->toBeFalse();
})->with(['127.0.0.1', '10.1.2.3', '172.16.0.1', '192.168.1.1', '169.254.169.254', '0.0.0.0', '::1', 'fd00::1']);

it('accepts public addresses', function () {
    expect(HostGuard::isPublicAddress('93.184.216.34'))->toBeTrue();
});

it('allows anything when private hosts are enabled', function () {
    config(['heimdall.allow_private_hosts' => true]);

    expect(HostGuard::isAllowed('localhost'))->toBeTrue();
});
