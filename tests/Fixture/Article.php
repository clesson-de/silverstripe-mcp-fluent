<?php

declare(strict_types=1);

namespace Clesson\MCPFluent\Tests\Fixture;

use SilverStripe\Dev\TestOnly;
use SilverStripe\ORM\DataObject;
use TractorCow\Fluent\Extension\FluentExtension;

/**
 * Isolates localised content from deliberately shared fixture state.
 *
 * @property string $Title
 * @property string $SharedValue
 * @property int $LinkedArticleID
 * @method Article LinkedArticle()
 * @package Clesson\MCPFluent
 * @subpackage Tests
 */
class Article extends DataObject implements TestOnly
{
    private static string $table_name = 'MCPTest_Article';
    private static array $db = ['Title' => 'Varchar(100)', 'SharedValue' => 'Varchar(100)'];
    private static array $has_one = ['LinkedArticle' => Article::class];
    private static array $extensions = [FluentExtension::class];
    private static array $translate = ['Title', 'LinkedArticleID'];
}
