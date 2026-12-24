<?php

namespace Tests\Libraries;

use App\Libraries\MobileNumber;
use CodeIgniter\Test\CIUnitTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

class MobileNumberTest extends CIUnitTestCase
{
    #[DataProvider('provideNumbers')]
    public function testNormalize_AcceptsMobilesAndRejectsTheRest(string $typed, ?string $stored): void
    {
        $this->assertSame($stored, MobileNumber::normalize($typed));
    }

    public static function provideNumbers(): iterable
    {
        yield 'local' => ['0771234567', '+94771234567'];
        yield 'spaces' => [' 077 123 4567 ', '+94771234567'];
        yield 'dashes' => ['077-1234567', '+94771234567'];
        yield 'international' => ['+94 77 123 4567', '+94771234567'];
        yield 'international with 0' => ['+94 (0)77 123 4567', '+94771234567'];
        yield '00 prefix' => ['0094771234567', '+94771234567'];
        yield 'no plus' => ['94771234567', '+94771234567'];
        yield 'leading 0 lost' => ['771234567', '+94771234567'];
        yield 'other country' => ['+44 7911 123456', '+447911123456'];
        yield 'land line' => ['0112345678', null];
        yield 'land line, international' => ['+94112345678', null];
        yield 'too short' => ['077123456', null];
        yield 'too long' => ['07712345678', null];
        yield 'two numbers' => ['0771234567 / 0711234567', null];
        yield 'text' => ['Nimal', null];
        yield 'empty' => ['', null];
    }

    public function testSearchPrefix_AcceptsPartOfANumber(): void
    {
        $this->assertSame('+947712', MobileNumber::searchPrefix('07712'));
        $this->assertSame('+947712', MobileNumber::searchPrefix('077 12'));
        $this->assertNull(MobileNumber::searchPrefix('07'));
        $this->assertNull(MobileNumber::searchPrefix('Nimal'));
    }

    public function testToLocal_KeepsOtherCountries(): void
    {
        $this->assertSame('0771234567', MobileNumber::toLocal('+94771234567'));
        $this->assertSame('+447911123456', MobileNumber::toLocal('+447911123456'));
    }
}
