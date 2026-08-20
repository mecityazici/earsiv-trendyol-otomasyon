<?php

use Mlevent\Fatura\Exceptions\InvalidArgumentException;
use Mlevent\Fatura\Gib;
use PHPUnit\Framework\TestCase;

class GibFileSafetyTest extends TestCase
{
    public function testSaveToDiskRejectsPathLikeFileName(): void
    {
        $this->expectException(InvalidArgumentException::class);

        (new Gib())->saveToDisk(
            '00000000-0000-0000-0000-000000000000',
            sys_get_temp_dir(),
            '../invoice'
        );
    }

    public function testSaveToDiskRejectsSystemReservedFileNameCharacters(): void
    {
        $this->expectException(InvalidArgumentException::class);

        (new Gib())->saveToDisk(
            '00000000-0000-0000-0000-000000000000',
            sys_get_temp_dir(),
            'invoice:001'
        );
    }
}
