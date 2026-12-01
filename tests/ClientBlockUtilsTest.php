<?php

declare(strict_types=1);

namespace kim\present\clientblockutils\tests;

use kim\present\clientblockutils\ClientBlockUtils;
use PHPUnit\Framework\TestCase;
use pocketmine\VersionInfo;

final class ClientBlockUtilsTest extends TestCase{
    public function testGreet() : void{
        self::assertSame("Hello, Steve!", ClientBlockUtils::greet("Steve"));
    }

    public function testServerDependencyIsAutoloaded() : void{
        self::assertMatchesRegularExpression('/^\d+\.\d+\.\d+$/', VersionInfo::BASE_VERSION);
    }
}
