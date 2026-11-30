<?php

declare(strict_types=1);

namespace Clesson\MCPFluent\Tests\Fixture;

/**
 * Provides a second localized table with independent fallback row existence.
 *
 * @property string $Subtitle
 * @package Clesson\MCPFluent
 * @subpackage Tests
 */
final class DetailedArticle extends Article
{
    private static string $table_name = 'MCPTest_DetailedArticle';
    private static array $db = ['Subtitle' => 'Varchar(100)'];
    private static array $translate = ['Subtitle'];
}
