# Heimdall

[![Latest Version on Packagist](https://img.shields.io/packagist/v/petersowah/heimdall.svg?style=flat-square)](https://packagist.org/packages/petersowah/heimdall)
[![Tests](https://img.shields.io/github/actions/workflow/status/petersowah/heimdall/run-tests.yml?branch=main&label=tests&style=flat-square)](https://github.com/petersowah/heimdall/actions/workflows/run-tests.yml)
[![Total Downloads](https://img.shields.io/packagist/dt/petersowah/heimdall.svg?style=flat-square)](https://packagist.org/packages/petersowah/heimdall)

Domain monitoring dashboard for Laravel. Tracks SSL expiry, uptime, DNS changes, and WHOIS data — with alerts via email, Slack, and Telegram.

## Requirements

- PHP ^8.3
- Laravel 11, 12, or 13

## Installation

```bash
composer require petersowah/heimdall
```

Publish the config:

```bash
php artisan vendor:publish --tag=heimdall-config
```

Run the migrations:

```bash
php artisan migrate
```

Publish the dashboard assets (required, the dashboard loads them from `public/vendor/heimdall`):

```bash
php artisan vendor:publish --tag=heimdall-assets
```

After every update, re-publish with `--force` so the dashboard matches the installed version:

```bash
php artisan vendor:publish --tag=heimdall-assets --force
```

Adding `@php artisan vendor:publish --tag=heimdall-assets --force` to your `post-update-cmd` Composer script does it for you.

Make sure the Laravel scheduler and a queue worker are running, since checks are dispatched by the scheduler and executed on the queue:

```bash
* * * * * cd /path-to-your-project && php artisan schedule:run >> /dev/null 2>&1
php artisan queue:work
```

## Configuration

`config/heimdall.php`:

```php
return [
    'path' => env('HEIMDALL_PATH', 'heimdall'),
    'middleware' => ['web', 'auth'],
    'domain' => null,
    'alert_emails' => env('HEIMDALL_ALERT_EMAILS', ''),
    'schedule' => env('HEIMDALL_SCHEDULE', true),
    'expiry_check_hours' => env('HEIMDALL_EXPIRY_CHECK_HOURS', 6),
    'uptime_failure_threshold' => env('HEIMDALL_UPTIME_FAILURE_THRESHOLD', 3),
    'alert_cooldown_hours' => env('HEIMDALL_ALERT_COOLDOWN_HOURS', 24),
    'allow_private_hosts' => env('HEIMDALL_ALLOW_PRIVATE_HOSTS', false),
];
```

| Option | Default | What it does |
|--------|---------|--------------|
| `path` | `heimdall` | Dashboard URL path |
| `middleware` | `['web', 'auth']` | Middleware applied to every Heimdall route |
| `domain` | `null` | Serve the dashboard on a specific domain |
| `alert_emails` | empty | Comma-separated recipients. When set, overrides the emails saved in the dashboard |
| `schedule` | `true` | Register `heimdall:check` with the scheduler every minute. Set to `false` to schedule it yourself |
| `expiry_check_hours` | `6` | How often SSL and WHOIS checks run per domain |
| `uptime_failure_threshold` | `3` | Consecutive failed uptime checks before an incident opens and alerts go out |
| `alert_cooldown_hours` | `24` | How long to wait before repeating the same expiry or error alert |
| `allow_private_hosts` | `false` | Allow checks against hosts that resolve to private or reserved addresses |

Add to `.env`:

```env
HEIMDALL_PATH=heimdall
HEIMDALL_ALERT_EMAILS=you@example.com,ops@example.com
```

## Scheduling

Heimdall registers `heimdall:check` with Laravel's scheduler to run every minute. Each run dispatches:

- uptime and DNS checks for every active domain whose `check_interval_minutes` has elapsed
- SSL and WHOIS checks for every active domain not checked in the last `expiry_check_hours`

Run every check immediately, ignoring intervals:

```bash
php artisan heimdall:check --force
```

To schedule it yourself, set `HEIMDALL_SCHEDULE=false` and add it to `routes/console.php`:

```php
Schedule::command('heimdall:check')->everyFiveMinutes()->withoutOverlapping();
```

## Authorization

By default, Heimdall is only accessible in the `local` environment. To control access in production, define an authorization callback — typically in `AppServiceProvider::boot()`:

```php
use PeterSowah\Heimdall\Heimdall;

Heimdall::auth(function ($user) {
    return in_array($user->email, [
        'admin@example.com',
        'ops@example.com',
    ]);
});
```

The callback receives the authenticated user and should return `true` or `false`. The underlying gate is `viewHeimdall`, so you can also define it directly:

```php
Gate::define('viewHeimdall', function ($user) {
    return $user->hasRole('admin');
});
```

## Dashboard

Visit `/heimdall` (or your configured path) after installation. The dashboard is protected by the middleware stack defined in config — `auth` by default — plus the `viewHeimdall` gate.

## What gets monitored

| Check | What it does |
|-------|-------------|
| **SSL** | Verifies the certificate chain and hostname, and tracks days until expiry. `critical` if the certificate is untrusted, mismatched, expired or expires within 7 days; `warning` within 30 days |
| **Uptime** | Requests `https://{domain}` and records status and response time. `critical` on 4xx, 5xx or connection failure; `warning` on responses slower than 3 seconds. An incident opens after `uptime_failure_threshold` consecutive failures and resolves on the next success |
| **DNS** | Snapshots A, AAAA, MX, NS and CNAME records and alerts when they change. A change is confirmed with a second lookup before it is reported, to avoid alerts from flapping resolvers |
| **WHOIS** | Tracks domain expiry over WHOIS, following IANA referrals for TLDs Heimdall doesn't know, and falls back to RDAP for registries without WHOIS (such as `.dev` and `.app`) |

Checks only run against public hosts. Domains that resolve to private or reserved addresses, and redirects to them, are refused unless `allow_private_hosts` is enabled.

## Notifications

Supports three alert channels. Configure via the dashboard's notification settings UI or directly via the `heimdall_notification_settings` table.

- **Email** — set `HEIMDALL_ALERT_EMAILS` in `.env`
- **Slack** — provide an incoming webhook URL
- **Telegram** — provide a bot token and chat ID

Per-domain notification toggles: `notify_ssl`, `notify_domain_expiry`, `notify_uptime`, `notify_dns`.

Slack webhook URLs and Telegram bot tokens are encrypted at rest with your `APP_KEY`. Slack webhooks must be `https://hooks.slack.com/` URLs.

Expiry and error alerts repeat at most once per `alert_cooldown_hours` for each domain, channel and alert type. State changes (`uptime_critical`, `uptime_resolved`, `dns_changed`) are always sent.

## API Routes

All routes are prefixed with `/{path}/api` and named under `heimdall.api.*`.

```
GET    /heimdall/api/dashboard
GET    /heimdall/api/domains
POST   /heimdall/api/domains
GET    /heimdall/api/domains/{domain}
PUT    /heimdall/api/domains/{domain}
DELETE /heimdall/api/domains/{domain}
POST   /heimdall/api/domains/{domain}/check          # trigger manual check
GET    /heimdall/api/domains/{domain}/checks
GET    /heimdall/api/domains/{domain}/incidents
GET    /heimdall/api/notification-settings
PUT    /heimdall/api/notification-settings
POST   /heimdall/api/notification-settings/test/slack
POST   /heimdall/api/notification-settings/test/telegram
```

## Database Tables

| Table | Purpose |
|-------|---------|
| `heimdall_domains` | Tracked domains |
| `heimdall_checks` | Check results per domain per type |
| `heimdall_incidents` | Incidents opened/closed per domain |
| `heimdall_notification_settings` | Per-user notification config |
| `heimdall_alert_logs` | History of sent alerts |

## Testing

```bash
composer test
```

## Changelog

See [CHANGELOG](CHANGELOG.md) for recent changes.

## Contributing

PRs welcome. Open an issue first for large changes.

## Security

Report vulnerabilities via [GitHub Security Advisories](../../security/advisories/new).

## License

MIT — see [LICENSE](LICENSE.md).
