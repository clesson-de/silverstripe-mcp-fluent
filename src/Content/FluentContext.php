<?php

declare(strict_types=1);

namespace Clesson\MCPFluent\Content;

use Clesson\MCPFluent\Constant\Configuration;
use Clesson\MCP\Content\LocaleContext;
use Clesson\MCP\Exception\ContentException;
use SilverStripe\Core\Config\Configurable;
use SilverStripe\ORM\DataObject;
use SilverStripe\ORM\DB;
use SilverStripe\Security\Permission;
use SilverStripe\Security\Security;
use SilverStripe\Security\Member;
use TractorCow\Fluent\Extension\FluentExtension;
use TractorCow\Fluent\Model\Locale;
use TractorCow\Fluent\State\FluentState;

/**
 * Isolates explicit locale selection and distinguishes persisted translations from fallback.
 *
 * @package Clesson\MCPFluent
 * @subpackage Content
 */
final class FluentContext implements LocaleContext
{
    use Configurable;

    /** Administrator-approved locale codes; empty means no localised content exposure. */
    private static array $allowed_locales = [];
    /** Optional fixed Fluent domain; never obtained from a tool argument. */
    private static ?string $domain = null;

    /** Restores locale, domain and frontend state after every operation. */
    public function run(?string $locale, callable $callback): mixed
    {
        if ($locale !== null) {
            $this->locale($locale);
        }
        return FluentState::singleton()->withState(function (FluentState $state) use ($locale, $callback): mixed {
            $state->setLocale($locale)->setDomain(self::config()->get(Configuration::DOMAIN))->setIsFrontend(false);
            return $callback();
        });
    }

    /** Records without Fluent remain explicitly single-language. */
    public function validate(DataObject $record, ?string $locale, bool $write): void
    {
        if (!$record->hasExtension(FluentExtension::class)) {
            return;
        }
        if ($locale === null) {
            throw new ContentException('Localised content requires an explicit locale.');
        }
        $this->locale($locale);
        if ($write && $record->ID && !$record->existsInLocale($locale)) {
            throw new ContentException('Create the target translation explicitly before editing it through MCP.');
        }
    }

    /** Shared fields cannot be changed while requesting an isolated language edit. */
    public function validateFields(DataObject $record, array $fields, ?string $locale): void
    {
        if (!$record->hasExtension(FluentExtension::class)) {
            return;
        }

        $localised = array_merge(...array_values($record->getLocalisedTables()));
        if (array_diff($fields, $localised) !== []) {
            throw new ContentException('Shared fields require a dedicated project-specific write contract.');
        }
    }

    /** Exposes only the isolated locale selected by run(). */
    public function current(): ?string
    {
        return FluentState::singleton()->getLocale();
    }

    /** Shared area relations are read-only, including translations outside the exposed locale list. */
    public function validateOwnership(DataObject $owner, string $relation, int $relatedId, bool $write): void
    {
        if (!$write || !$owner->hasExtension(FluentExtension::class)) {
            return;
        }
        $this->validateFields($owner, [$relation . 'ID'], $this->current());
        foreach (Locale::get() as $locale) {
            if ($locale->Locale === $this->current()) {
                continue;
            }
            if ($this->sharedInLocale($owner, $relation, $relatedId, $locale)) {
                throw new ContentException('Content areas shared by multiple translations are read-only.');
            }
        }
    }

    /** Inspects persisted sibling ownership without changing the caller's active Fluent state. */
    private function sharedInLocale(DataObject $owner, string $relation, int $relatedId, Locale $locale): bool
    {
        $inspect = function (FluentState $state) use ($owner, $relation, $relatedId, $locale): bool {
            $state->setLocale($locale->Locale);
            $other = get_class($owner)::get()->byID($owner->ID);
            return $other !== null && $other->existsInLocale($locale->Locale)
                && $other->getField($relation . 'ID') === $relatedId;
        };
        return FluentState::singleton()->withState($inspect);
    }

    /** Reports native existence and the fallback chain without claiming copied text is a translation. */
    public function describe(DataObject $record, ?string $locale, ?array $fields = null): array
    {
        if (!$record->hasExtension(FluentExtension::class)) {
            return ['locale' => null, 'translation_exists' => null, 'fallback' => null];
        }
        if ($locale === null) {
            throw new ContentException('An explicit locale is required.');
        }
        return $this->translationMetadata($record, $locale, $fields);
    }

    /** Separates persisted target-language existence from per-field native fallback provenance. */
    private function translationMetadata(DataObject $record, string $locale, ?array $fields): array
    {
        $exists = (bool) $record->existsInLocale($locale);
        $sources = $this->provenance($record, $locale, $fields);
        $fallbacks = array_filter($sources, static fn (?string $source): bool => $source !== $locale);
        return [
            'locale' => $locale, 'translation_exists' => $exists,
            'field_locales' => $sources,
            'fallback' => $fallbacks === [] ? null : [
                'source_locale' => $exists ? null : $this->fallback($record, $locale),
                'target_exists' => $exists, 'fields' => $fallbacks,
            ],
        ];
    }

    /** Physical target rows detect persistence changes even when rendered fallback text stays identical. */
    public function revisionState(DataObject $record, ?string $locale): array
    {
        if (!$record->hasExtension(FluentExtension::class)) {
            return [];
        }
        if ($locale === null) {
            throw new ContentException('An explicit locale is required.');
        }
        $state = [];
        foreach ($record->getLocalisedTables() as $table => $fields) {
            $table = $record->getLocalisedTable($table);
            $state[$table] = DB::prepared_query(
                'SELECT * FROM "' . $table . '" WHERE "RecordID" = ? AND "Locale" = ?',
                [$record->ID, $locale]
            )->record();
        }
        return $state;
    }

    /** Null source means the underlying unlocalised value, not a persisted target-language field. */
    private function provenance(DataObject $record, string $code, ?array $fields): array
    {
        $sources = [];
        foreach ($record->getLocalisedTables() as $table => $translated) {
            $selected = $fields === null ? $translated : array_values(array_intersect($translated, $fields));
            foreach ($selected as $field) {
                $sources[$field] = null;
            }
            $sources = $this->tableProvenance($record, $table, $selected, $code, $sources);
        }
        return $sources;
    }

    /** Mirrors native SELECT CASE: the first existing table row wins, including explicit NULL fields. */
    private function tableProvenance(
        DataObject $record,
        string $table,
        array $fields,
        string $code,
        array $sources
    ): array {
        if ($fields === []) {
            return $sources;
        }
        $table = $record->getLocalisedTable($table);
        foreach ($this->locale($code)->getChain() as $candidate) {
            $row = DB::prepared_query('SELECT "' . implode('", "', $fields) . '" FROM "' . $table
                . '" WHERE "RecordID" = ? AND "Locale" = ?', [$record->ID, $candidate->Locale])->record();
            foreach ($fields as $field) {
                if ($sources[$field] === null && $row !== null && array_key_exists($field, $row)) {
                    $this->locale($candidate->Locale);
                    $sources[$field] = $candidate->Locale;
                }
            }
        }
        return $sources;
    }

    /** Metadata does not depend on an ambient CMS login or reveal unauthorized locale choices. */
    public function locales(Member $member): array
    {
        $locales = [];
        foreach (Locale::get() as $locale) {
            if ($this->eligible($locale, $member)) {
                $locales[] = ['code' => $locale->Locale, 'title' => $locale->Title];
            }
        }
        return $locales;
    }

    /** Applies one shared locale permission and configured domain policy to discovery and execution. */
    private function eligible(Locale $locale, Member $member): bool
    {
        $domain = self::config()->get(Configuration::DOMAIN);
        return in_array($locale->Locale, self::config()->get(Configuration::ALLOWED_LOCALES), true)
            && Permission::check($locale->getLocaleEditPermission(), 'any', $member)
            && ($domain === null || (bool) Locale::getLocales($domain)->find('Locale', $locale->Locale));
    }

    /** Enforces the site's locale/domain allowlist and Fluent's native locale permission. */
    private function locale(string $code): Locale
    {
        $locale = Locale::getByLocale($code);
        $member = Security::getCurrentUser();
        if ($locale === null || $member === null || !$this->eligible($locale, $member)) {
            throw new ContentException('The selected locale is not permitted.');
        }
        return $locale;
    }

    /** Fallback reads never silently draw from a locale outside the granted exposure. */
    private function fallback(DataObject $record, string $code): ?string
    {
        foreach ($this->locale($code)->getChain() as $candidate) {
            if ($candidate->Locale !== $code && $record->existsInLocale($candidate->Locale)) {
                $this->locale($candidate->Locale);
                return $candidate->Locale;
            }
        }
        return null;
    }
}
