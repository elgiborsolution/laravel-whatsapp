<?php

namespace ESolution\WhatsApp\Tests\Unit;

use ESolution\WhatsApp\Support\PhoneNumber;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class PhoneNumberTest extends TestCase
{
    #[DataProvider('cases')]
    public function test_e164(string $in, ?string $out, string $cc = '62'): void
    {
        $this->assertSame($out, PhoneNumber::e164($in, $cc));
    }

    public static function cases(): array
    {
        return [
            'local 0' => ['0812-3456-7890', '+6281234567890'],
            'spaces parens dots' => ['(0812) 3456.7890', '+6281234567890'],
            'plus' => ['+62 812 3456 7890', '+6281234567890'],
            'digits with cc' => ['6281234567890', '+6281234567890'],
            '00 prefix' => ['0065 9123 4567', '+6591234567'],
            'other default cc' => ['0912345678', '+60912345678', '60'],
            'letters' => ['0812abc', null],
            'empty' => ['', null],
            'too short' => ['0812', null],
            'too long' => ['+1234567890123456', null],
            'cc starting 0' => ['+0812345678', null],
            'double plus' => ['++62812345678', null],
            'plus in middle' => ['62+812345678', null],
        ];
    }
}
