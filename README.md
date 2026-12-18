# Silverstripe MCP Fluent Adapter

User guides:
[English](https://github.com/clesson-de/silverstripe-mcp/blob/main/docs/en/userguide.md#using-fluent-optional) ·
[Deutsch](https://github.com/clesson-de/silverstripe-mcp/blob/main/docs/de/userguide.md#fluent-optional-verwenden) ·
[Français](https://github.com/clesson-de/silverstripe-mcp/blob/main/docs/fr/userguide.md#utiliser-fluent-en-option) ·
[Italiano](https://github.com/clesson-de/silverstripe-mcp/blob/main/docs/it/userguide.md#usare-fluent-opzionalmente) ·
[Nederlands](https://github.com/clesson-de/silverstripe-mcp/blob/main/docs/nl/userguide.md#fluent-gebruiken-optioneel) ·
[Español](https://github.com/clesson-de/silverstripe-mcp/blob/main/docs/es/userguide.md#usar-fluent-opcionalmente)

## Overview

Pre-release optional adapter for explicit Fluent locale selection, isolated
language state and actual per-field translation provenance. Installing the
adapter does not expose content or allow language writes by itself.

## Installation

Once released:

```sh
composer require clesson-de/silverstripe-mcp-fluent
```

Run `/dev/build?flush=all`. Fluent 8 is a direct dependency; the MCP core remains
installable without it.

## Supported versions

This adapter requires PHP 8.5 or later and SilverStripe 6.1 or later.

## Usage

Configure an explicit locale allowlist as shown below, then select the locale
for each localised MCP operation. The adapter does not expose content or enable
language writes until the MCP core and the site's native Fluent configuration
are set up.

## Developer Documentation

The adapter registers `Clesson\MCPFluent\Content\FluentContext` as the locale
provider. Configure an explicit allowlist:

```yaml
Clesson\MCPFluent\Content\FluentContext:
  allowed_locales:
    - 'en_US'
    - 'de_DE'
  # Optional fixed Fluent domain:
  # domain: 'cms.example.test'
```

Apply Fluent's native extensions/localisation configuration to the intended
models separately. Localised MCP content requires an explicit `locale`.
The current Member also needs Fluent's native permission for the selected
locale; domain restrictions and permissions are checked again per operation.
`cms_capabilities.locales` lists the configured languages permitted for the
authenticated Member, allowing clients to discover codes without opening the CMS.

Reads report `translation_exists`, `field_locales` and fallback fields. A null
field source identifies the underlying unlocalised value, not a persisted
translation. Provenance follows native SELECT CASE semantics: the first existing
localized table row wins, including explicit NULL values. Missing subclass rows
can still use a permitted fallback locale. Only readable fields appear in
response provenance.

New records can be created in the explicit target locale. Existing records with
no persisted target translation are **read-only through MCP**: create that
translation explicitly in the CMS before editing it. This prevents a partial
patch from accidentally copying a fallback record into another language.
Shared-field mutations require a reviewed project-specific contract and are
rejected by the default adapter. Type discovery marks these shared fields as
non-writable rather than advertising a language-isolated edit it cannot perform.

Locale/domain/frontend state is restored after success or failure. Revisions
include locale and native persistence/provenance. With Elemental, writeable area
relationships must be localised and point to an area not shared by another
persisted translation, including languages outside the MCP allowlist.

Run the tests in the module directory with `composer install` and `vendor/bin/phpunit`
(in-memory SQLite). Contracts that go through the MCP core's locks need
MySQL/MariaDB and are skipped there; run these with the core's isolated native
integration harness and a Composer autoloader containing Fluent and this package.

Run the repository quality and security checks with `composer codeguard`. The
project-specific CodeGuard policy is configured in `.codeguard.yml`.

## License

This project is available under the BSD-3-Clause license.
