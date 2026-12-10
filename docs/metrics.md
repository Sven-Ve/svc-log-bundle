# Prometheus Metrics

The bundle provides an endpoint with log counters in the Prometheus text format (version 0.0.4).
The application can add its own gauges (e.g. number of users).

## Overview

- `<prefix>_log_events_total{type, bot}` – counter of log events per source type, split by bot / human
- `<prefix>_log_entries_total{level}` – counter of all log entries per log level (`debug` … `emergency`)
- application gauges from your `MetricsDefinitionInterface` implementation

All defined series are always present, also with value 0.

## Counters never decrease

Counters are stored in the table `svc_log_counter`, not computed from `svc_log`. On every call
the entries added since the last call are counted and added (high-water mark on `svc_log.id`,
stored in `svc_log_counter_state`). Therefore:

- purging old log entries (`svc_log:purge-logs`) does not change the counters
- every log entry is counted exactly once, also with parallel calls (row lock in a transaction)
- on the first call, all existing log entries are counted (the counters start with the history)
- entries younger than 5 seconds are counted on the next call
- if the log table is restored or truncated, counting continues from the current end of the table

## Configuration

```yaml
# config/packages/svc_log.yaml
svc_log:
  metrics:
    # Bearer token, the endpoint is disabled (HTTP 404) if empty
    token: '%env(METRICS_TOKEN)%'
    # Prefix for all metric names (letters, digits, underscore)
    prefix: myapp
    # Optional: service implementing MetricsDefinitionInterface
    definition_class: App\Service\MetricsDefinition
```

Update the database schema afterwards (new tables `svc_log_counter` and `svc_log_counter_state`).

## Route

The controller is **not** part of the bundle routes (those are usually imported with a prefix).
Map the path in your application:

```yaml
# config/routes/svc_log.yaml
svc_log_metrics:
    path: /metrics
    controller: Svc\LogBundle\Controller\MetricsController
    methods: [GET]
```

Exclude the path from your session-based firewall, the controller checks the token itself:

```yaml
# config/packages/security.yaml
security:
  firewalls:
    metrics:
      pattern: ^/metrics$
      security: false
```

## Responses

| Situation | Status |
|---|---|
| `token` not configured or empty | 404 |
| missing or wrong `Authorization: Bearer <token>` | 401 (`WWW-Authenticate: Bearer`) |
| ok | 200, `Content-Type: text/plain; version=0.0.4; charset=utf-8` |

All responses are sent with `Cache-Control: no-store`.

If your web server runs PHP via FastCGI, make sure the `Authorization` header is passed to PHP,
e.g. in `.htaccess`:

```apache
RewriteRule .* - [E=HTTP_AUTHORIZATION:%{HTTP:Authorization}]
```

## Metrics definition

```php
use Svc\LogBundle\Service\MetricGauge;
use Svc\LogBundle\Service\MetricsDefinitionInterface;

class MetricsDefinition implements MetricsDefinitionInterface
{
    public function __construct(private readonly UserRepository $userRepository)
    {
    }

    public function getEventTypes(): array
    {
        return [
            AppConstants::LOG_TYPE_LOGIN => 'login',
            AppConstants::LOG_TYPE_LOGIN_FAILED => 'login_failed',
        ];
    }

    public function getGauges(): array
    {
        return [
            new MetricGauge('users', 'Users by state.')
                ->add($this->userRepository->countActive(), ['state' => 'active'])
                ->add($this->userRepository->countBlocked(), ['state' => 'blocked']),
        ];
    }
}
```

- `getEventTypes()` maps a source type to the value of the label `type`. Keep the labels stable:
  a renamed label creates a new time series in Prometheus. Source types without a label are not
  exported as events, but are included in `<prefix>_log_entries_total`.
- The bundle internal source types are always exported: `kernel_exception`,
  `critical_kernel_exception`, `hacking_attempt`, `app_error`.
- Gauge names get the configured prefix. Use labels with few, fixed values only
  (no user ids, IP addresses, e-mail addresses).
- The definition class is injected as a service, so it can use repositories.

## Example output

```text
# HELP myapp_log_events_total Log events by source type since the start of the counters.
# TYPE myapp_log_events_total counter
myapp_log_events_total{type="login",bot="false"} 120
myapp_log_events_total{type="login",bot="true"} 0
...
# HELP myapp_log_entries_total Log entries by log level since the start of the counters.
# TYPE myapp_log_entries_total counter
myapp_log_entries_total{level="debug"} 0
myapp_log_entries_total{level="info"} 5321
...
# HELP myapp_users Users by state.
# TYPE myapp_users gauge
myapp_users{state="active"} 42
myapp_users{state="blocked"} 1
```
