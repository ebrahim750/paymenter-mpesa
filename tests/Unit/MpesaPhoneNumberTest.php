<?php

namespace Tests\Unit;

use App\Exceptions\DisplayException;
use Paymenter\Extensions\Gateways\Mpesa\PhoneNumber;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class MpesaPhoneNumberTest extends TestCase
{
    #[DataProvider('acceptedNumbers')]
    public function test_it_normalises_the_ways_people_write_a_number(string $input, string $expected): void
    {
        $this->assertSame($expected, PhoneNumber::normalise($input));
    }

    public static function acceptedNumbers(): array
    {
        return [
            'local' => ['0712345678', '254712345678'],
            'spaced local' => ['0712 345 678', '254712345678'],
            'international' => ['+254712345678', '254712345678'],
            'international with spaces' => ['+254 712 345 678', '254712345678'],
            'already normalised' => ['254712345678', '254712345678'],
            'double zero prefix' => ['00254712345678', '254712345678'],
            'airtel range' => ['0733123456', '254733123456'],
            'telkom range' => ['0770123456', '254770123456'],
        ];
    }

    #[DataProvider('rejectedNumbers')]
    public function test_it_rejects_numbers_it_cannot_use(string $input): void
    {
        $this->expectException(DisplayException::class);
        PhoneNumber::normalise($input);
    }

    public static function rejectedNumbers(): array
    {
        return [
            'empty' => [''],
            'too short' => ['0712345'],
            'landline' => ['0412223333'],
            'foreign' => ['+447700900123'],
            'letters' => ['not a number'],
        ];
    }

    public function test_mask_hides_the_middle_digits(): void
    {
        $this->assertSame('2547****678', PhoneNumber::mask('254712345678'));
    }
}
