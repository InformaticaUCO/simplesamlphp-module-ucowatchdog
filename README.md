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

## License

EUPL-1.2 — see [LICENSE](LICENSE).
