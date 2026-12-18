<?php

declare(strict_types=1);

namespace Clesson\MCPFluent\Tests;

use Clesson\MCP\Exception\ContentException;
use Clesson\MCP\Constant\Access;
use Clesson\MCP\Content\RecordService;
use Clesson\MCP\Content\RequestContext;
use Clesson\MCP\Content\SingleLanguageContext;
use Clesson\MCP\Content\RecordSerializer;
use Clesson\MCP\Service\ServerConfiguration;
use Clesson\MCPFluent\Content\FluentContext;
use Clesson\MCPFluent\Tests\Fixture\Article;
use Clesson\MCPFluent\Tests\Fixture\DetailedArticle;
use Clesson\MCPFluent\Tests\Fixture\RevisionKey;
use SilverStripe\Core\Config\Config;
use SilverStripe\Dev\SapphireTest;
use SilverStripe\ORM\Connect\MySQLDatabase;
use SilverStripe\ORM\DB;
use SilverStripe\Security\Security;
use Mcp\Server\Authorization\AccessToken;
use TractorCow\Fluent\Model\FallbackLocale;
use TractorCow\Fluent\Model\Locale;
use TractorCow\Fluent\State\FluentState;

require_once __DIR__ . '/Fixture/Article.php';
require_once __DIR__ . '/Fixture/DetailedArticle.php';

/**
 * Exercises native Fluent existence, fallback isolation and shared-field protection.
 *
 * @package Clesson\MCPFluent
 * @subpackage Tests
 */
final class FluentContextTest extends SapphireTest
{
    protected $usesDatabase = true;
    protected static $extra_dataobjects = [Article::class, DetailedArticle::class, Locale::class, FallbackLocale::class];

    /** Uses only fixture locales and a current native administrator. */
    protected function setUp(): void
    {
        parent::setUp();
        Security::setCurrentUser($this->createMemberWithPermission(['ADMIN']));
        Config::modify()->set(FluentContext::class, 'allowed_locales', ['en_US', 'de_DE']);
        $english = Locale::create(['Title' => 'English', 'Locale' => 'en_US', 'URLSegment' => 'en']);
        $english->write();
        $german = Locale::create(['Title' => 'German', 'Locale' => 'de_DE', 'URLSegment' => 'de']);
        $german->write();
        FallbackLocale::create(['ParentID' => $german->ID, 'LocaleID' => $english->ID, 'Sort' => 1])->write();
        Locale::clearCached();
    }

    /** Missing German content is labelled fallback and cannot be accidentally updated as German. */
    public function testFallbackDoesNotMasqueradeAsTranslation(): void
    {
        $context = new FluentContext();
        $id = $context->run('en_US', fn (): int => Article::create(['Title' => 'English only'])->write());
        $context->run('de_DE', function () use ($id, $context): void {
            $article = Article::get()->byID($id);
            self::assertSame('English only', $article->Title);
            self::assertFalse($context->describe($article, 'de_DE')['translation_exists']);
            self::assertSame('en_US', $context->describe($article, 'de_DE')['fallback']['source_locale']);
            $this->expectException(ContentException::class);
            $context->validate($article, 'de_DE', true);
        });
    }

    /** Writing one existing translation leaves the sibling language unchanged. */
    public function testExistingLocaleEditIsIsolated(): void
    {
        $context = new FluentContext();
        $id = $context->run('en_US', fn (): int => Article::create(['Title' => 'English'])->write());
        $context->run('de_DE', function () use ($id): void {
            $article = Article::get()->byID($id);
            $article->Title = 'Deutsch';
            $article->write();
        });
        $context->run('de_DE', function () use ($id, $context): void {
            $article = Article::get()->byID($id);
            $context->validate($article, 'de_DE', true);
            $context->validateFields($article, ['Title'], 'de_DE');
            $article->Title = 'Bearbeitet';
            $article->write();
        });
        self::assertSame('English', $context->run('en_US', fn (): string => Article::get()->byID($id)->Title));
        self::assertSame('Bearbeitet', $context->run('de_DE', fn (): string => Article::get()->byID($id)->Title));
    }

    /** Shared model state requires a separate explicit write contract. */
    public function testSharedFieldWriteIsRejected(): void
    {
        $this->expectException(ContentException::class);
        (new FluentContext())->validateFields(Article::create(), ['SharedValue'], 'en_US');
    }

    /** Locale state is restored even when the requested operation throws. */
    public function testLocaleStateRestoredAfterDenial(): void
    {
        $previous = FluentState::singleton()->getLocale();
        try {
            (new FluentContext())->run('en_US', function (): void {
                throw new ContentException('Fixture denial.');
            });
        } catch (ContentException $exception) {
            self::assertSame('Fixture denial.', $exception->getMessage());
        }
        self::assertSame($previous, FluentState::singleton()->getLocale());
    }

    /** Native SELECT CASE preserves an explicit NULL in an existing target table row. */
    public function testNullFieldRemainsTargetTranslation(): void
    {
        $context = new FluentContext();
        $id = $context->run('en_US', fn (): int => Article::create(['Title' => 'English', 'LinkedArticleID' => 47])->write());
        $context->run('de_DE', function () use ($id): void {
            $article = Article::get()->byID($id);
            $article->Title = 'Deutsch';
            $article->LinkedArticleID = null;
            $article->write();
        });
        DB::prepared_query('UPDATE "MCPTest_Article_Localised" SET "Title" = NULL WHERE "RecordID" = ? AND "Locale" = ?',
            [$id, 'de_DE']);
        $metadata = $context->run('de_DE', fn (): array => $context->describe(Article::get()->byID($id), 'de_DE'));
        self::assertTrue($metadata['translation_exists']);
        self::assertSame('de_DE', $metadata['field_locales']['Title']);
        self::assertNull($metadata['fallback']);
        self::assertNull($context->run('de_DE', fn () => Article::get()->byID($id)->getField('Title')));
    }

    /** An area relationship shared by a persisted sibling locale cannot be mutated. */
    public function testSharedTranslatedRelationshipIsReadOnly(): void
    {
        $context = new FluentContext();
        $id = $context->run('en_US', fn (): int => Article::create(['Title' => 'Owner', 'LinkedArticleID' => 47])->write());
        $context->run('de_DE', function () use ($id): void {
            $article = Article::get()->byID($id);
            $article->Title = 'Besitzer';
            $article->write();
        });
        Config::modify()->set(FluentContext::class, 'allowed_locales', ['en_US']);
        $this->expectException(ContentException::class);
        $context->run('en_US', fn () => $context->validateOwnership(Article::get()->byID($id), 'LinkedArticle', 47, true));
    }

    /** Distinct translated ownership does not incorrectly block safe target-language writes. */
    public function testDistinctTranslatedRelationshipCanBeWritten(): void
    {
        $context = new FluentContext();
        $id = $context->run('en_US', fn (): int => Article::create(['Title' => 'Owner', 'LinkedArticleID' => 47])->write());
        $context->run('de_DE', function () use ($id): void {
            $article = Article::get()->byID($id);
            $article->Title = 'Besitzer';
            $article->LinkedArticleID = 48;
            $article->write();
        });
        $context->run('en_US', fn () => $context->validateOwnership(Article::get()->byID($id), 'LinkedArticle', 47, true));
        self::assertSame(47, $context->run('en_US', fn (): int => Article::get()->byID($id)->LinkedArticleID));
    }

    /** A configured-but-unapproved locale does not become accessible implicitly. */
    public function testLocaleAllowlistIsEnforced(): void
    {
        Config::modify()->set(FluentContext::class, 'allowed_locales', ['en_US']);
        $this->expectException(ContentException::class);
        (new FluentContext())->run('de_DE', fn (): bool => true);
    }

    /** Omission of locale cannot bypass native Fluent hooks when its adapter is not configured. */
    public function testMissingAdapterFailsClosed(): void
    {
        $this->expectException(ContentException::class);
        (new SingleLanguageContext())->validate(Article::create(), null, false);
    }

    /** Discovery uses explicit Member permissions rather than an ambient administrator. */
    public function testLocaleDiscoveryFiltersNativePermissions(): void
    {
        $context = new FluentContext();
        self::assertCount(2, $context->locales(Security::getCurrentUser()));
        $reader = $this->createMemberWithPermission(['CMS_ACCESS_CMSMain']);
        self::assertSame([], $context->locales($reader));
        Config::modify()->set(FluentContext::class, 'allowed_locales', ['en_US']);
        self::assertSame(['en_US'], array_column($context->locales(Security::getCurrentUser()), 'code'));
    }

    /** Static discovery marks shared fields read-only even for an otherwise writable locale model. */
    public function testSharedFieldsNeverAdvertiseWritableCapability(): void
    {
        $this->requireSharedDatabase();
        Config::modify()->set(ServerConfiguration::class, 'locale_provider', FluentContext::class);
        Config::modify()->set(ServerConfiguration::class, 'types', ['article' => [
            'class' => Article::class, 'reviewed_writes' => true, 'immediate_writes' => true, 'fields' => [
                'Title' => ['type' => 'string', 'readable' => true, 'writable' => true],
                'SharedValue' => ['type' => 'string', 'readable' => true, 'writable' => true],
            ],
        ]]);
        Config::modify()->set(ServerConfiguration::class, 'clients', ['locale-discovery' => [
            'enabled' => true, 'name' => 'Locale discovery',
            'redirect_uris' => ['https://client.example.test/callback'],
            'scopes' => [Access::READ, Access::CREATE, Access::UPDATE],
        ]]);
        $token = new AccessToken([Access::READ, Access::CREATE, Access::UPDATE], [
            'sub' => (string) Security::getCurrentUser()->ID, 'client_id' => 'locale-discovery',
        ]);
        $types = (new RecordService(new RequestContext($token)))->types()['types'];
        self::assertCount(1, $types);
        self::assertTrue($types[0]['fields']['Title']['writable']);
        self::assertFalse($types[0]['fields']['SharedValue']['writable']);
        self::assertTrue($types[0]['fields']['SharedValue']['readable']);
    }

    /** The MCP core keeps rate limits and locks in MySQL advisory locks, which SQLite does not provide. */
    private function requireSharedDatabase(): void
    {
        if (!DB::get_conn() instanceof MySQLDatabase) {
            self::markTestSkipped('MCP operations require MySQL or MariaDB (GET_LOCK).');
        }
    }

    /** Persisting identical fallback text still changes the optimistic-concurrency revision. */
    public function testRevisionIncludesPhysicalTargetRows(): void
    {
        $key = new RevisionKey();
        $key->create();
        try {
            $this->comparePhysicalRevisions();
        } finally {
            $key->restore();
        }
    }

    /** Removing a target subclass row changes persistence without changing rendered fallback text. */
    private function comparePhysicalRevisions(): void
    {
        Config::modify()->set(ServerConfiguration::class, 'locale_provider', FluentContext::class);
        $context = new FluentContext();
        $id = $context->run('en_US', fn (): int =>
            DetailedArticle::create(['Title' => 'Same text', 'Subtitle' => 'Same detail'])->write());
        $context->run('de_DE', function () use ($id): void {
            $article = DetailedArticle::get()->byID($id);
            $article->Title = 'Same text';
            $article->write();
        });
        $context->run('de_DE', function () use ($id): void {
            $record = DetailedArticle::get()->byID($id);
            $revision = (new RecordSerializer())->revision($record, 'de_DE');
            DB::prepared_query('DELETE FROM "MCPTest_DetailedArticle_Localised" WHERE "RecordID" = ? AND "Locale" = ?',
                [$id, 'de_DE']);
            $reloaded = DetailedArticle::get()->byID($id);
            self::assertSame($record->getField('Subtitle'), $reloaded->getField('Subtitle'));
            self::assertSame('Same detail', $reloaded->getField('Subtitle'));
            self::assertNotSame($revision, (new RecordSerializer())->revision($reloaded, 'de_DE'));
            $metadata = (new FluentContext())->describe($reloaded, 'de_DE');
            self::assertTrue($metadata['translation_exists']);
            self::assertSame('de_DE', $metadata['field_locales']['Title']);
            self::assertSame('en_US', $metadata['fallback']['fields']['Subtitle']);
        });
    }
}
