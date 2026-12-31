<?php

use PeterSowah\Heimdall\Support\HostGuard;
use PeterSowah\Heimdall\Support\HostNotAllowedException;

it('accepts public hostnames', function (string $host) {
    expect(HostGuard::isValidHostname($host))->toBeTrue();
})->with(['example.com', 'sub.example.co.uk', 'xn--bcher-kva.example', 'a-b.dev', 'example.xn--p1ai']);

it('rejects things that are not hostnames', function (string $host) {
    expect(HostGuard::isValidHostname($host))->toBeFalse();
})->with(['localhost', '127.0.0.1', '10.0.0.1', '-bad.com', 'bad-.com', 'exa mple.com', 'example.com:443', 'example.com/path']);

it('rejects private and reserved addresses', function (string $address) {
    expect(HostGuard::isPublicAddress($address))->toBeFalse();
})->with(['127.0.0.1', '10.1.2.3', '172.16.0.1', '192.168.1.1', '169.254.169.254', '0.0.0.0', '::1', 'fd00::1', '100.64.0.1', '100.127.255.254', '198.18.0.1', '198.19.255.1', '224.0.0.1', '::ffff:127.0.0.1', '64:ff9b::a00:1', 'fe80::1']);

it('accepts public addresses', function () {
    expect(HostGuard::isPublicAddress('93.184.216.34'))->toBeTrue();
});

it('allows anything when private hosts are enabled', function () {
    config(['heimdall.allow_private_hosts' => true]);

    expect(HostGuard::isAllowed('localhost'))->toBeTrue();
});

it('accepts public ipv6 addresses', function () {
    expect(HostGuard::isPublicAddress('2606:4700:4700::1111'))->toBeTrue()
        ->and(HostGuard::isPublicAddress('[2606:4700:4700::1111]'))->toBeTrue();
});

it('judges ip literal hosts by their address', function () {
    expect(HostGuard::isAllowed('93.184.216.34'))->toBeTrue()
        ->and(HostGuard::isAllowed('[2606:4700:4700::1111]'))->toBeTrue()
        ->and(HostGuard::isAllowed('10.0.0.1'))->toBeFalse()
        ->and(HostGuard::isAllowed('[::1]'))->toBeFalse();
});

it('returns the vetted addresses for a public host', function () {
    expect(HostGuard::allowedAddresses('example.com'))->toBe(['93.184.216.34']);
});

it('refuses hosts that resolve to a private address', function () {
    HostGuard::resolveUsing(fn () => ['93.184.216.34', '100.64.0.5']);

    HostGuard::allowedAddresses('example.com');
})->throws(HostNotAllowedException::class);

it('refuses hosts that do not resolve', function () {
    HostGuard::resolveUsing(fn () => []);

    HostGuard::allowedAddresses('example.com');
})->throws(HostNotAllowedException::class, 'Could not resolve');

it('refuses a host with no address records', function () {
    HostGuard::resolveUsing(fn () => []);

    expect(HostGuard::isAllowed('example.com'))->toBeFalse();
});

it('refuses a host that resolves to a public address on one record and private on another', function () {
    HostGuard::resolveUsing(fn () => ['93.184.216.34', '10.0.0.1']);

    expect(HostGuard::isAllowed('example.com'))->toBeFalse();
});
