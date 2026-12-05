# SimpleSAMLphp Watchdog Module (`ucowatchdog`)

A SimpleSAMLphp 2.5+ module for automated error reporting to **GlitchTip** or **Sentry** (via the official `sentry/sentry` v4 PHP SDK), tailored for SAML Identity Providers and Service Providers.

## Requirements

- PHP `^8.3` with `ext-curl`, `ext-json`, `ext-mbstring`
- SimpleSAMLphp `^2.5`

## Installation

```bash
composer require informaticauco/simplesamlphp-module-ucowatchdog
```

Copy the configuration template to your SimpleSAMLphp `config/` directory:

```bash
cp vendor/simplesamlphp/simplesamlphp/modules/ucowatchdog/config-templates/module_ucowatchdog.php config/module_ucowatchdog.php
```

## Documentation

Features, configuration, diagnostics and upgrade notes: see [docs/ucowatchdog.md](docs/ucowatchdog.md).

## Development & Testing

```bash
composer install
vendor/bin/phpunit
vendor/bin/phpcs
vendor/bin/phpstan analyse -c phpstan.neon
vendor/bin/phpstan analyse -c phpstan-dev.neon
```

### Sandbox

To see the module at work, start a SimpleSAMLphp with it enabled
([simplesamlphp-sandbox](https://github.com/InformaticaUCO/simplesamlphp-sandbox)) and
[Spotlight](https://spotlightjs.com/) to receive its events:

```bash
composer install
vendor/bin/sandbox up
```

Log in at <http://localhost:8080/simplesaml/module.php/ucowatchdog/diagnostics> as `admin` / `admin`, fire a
diagnostic and look for the event at <http://localhost:8969/>. `sandbox/` holds the module's configuration and the
Spotlight service.

From another machine, start it with `SSP_BASEURL=http://<host>:8080` and tunnel Spotlight, whose UI only talks to
`localhost:8969`: `ssh -L 8969:localhost:8969 <host>`. `tests/e2e/sandbox.sh` fires them all and checks what
arrives; CI runs it.

## License

EUPL-1.2 — see [LICENSE](LICENSE).
