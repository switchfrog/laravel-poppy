<?php

declare(strict_types=1);

namespace Switchfrog\Poppy\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use Switchfrog\Poppy\Discovery;

final class ConfigVectorsTest extends TestCase
{
    public function test_poppy_conformance(): void
    {
        $path = getenv('POPPY_CONFIG_VECTORS');
        if (! $path) {
            self::markTestSkipped('Set POPPY_CONFIG_VECTORS to the poppy-conformance config-vectors.json file.');
        }
        $contents = file_get_contents($path);
        self::assertIsString($contents);
        $suite = json_decode($contents, true, flags: JSON_THROW_ON_ERROR);
        self::assertSame(1, $suite['version']);
        self::assertNotEmpty($suite['vectors']);
        foreach ($suite['vectors'] as $vector) {
            try {
                Discovery::fromConfig($vector['config']);
                $valid = true;
            } catch (InvalidArgumentException) {
                $valid = false;
            }
            self::assertSame($vector['valid'], $valid, $vector['id']);
        }
    }
}
