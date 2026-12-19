<?php

declare(strict_types=1);

namespace Samwilson\Basildon\Test;

use PHPUnit\Framework\TestCase;
use Samwilson\Basildon\Site;

final class SiteTest extends TestCase
{
    /**
     * @covers \Samwilson\Basildon\Site::getPages()
     */
    public function testBasics(): void
    {
        $site = new Site(__DIR__ . '/test_site');
        self::assertCount(4, $site->getPages());
    }
}
