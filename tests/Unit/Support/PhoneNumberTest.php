<?php

declare(strict_types=1);

namespace App\Tests\Unit\Support;

use App\Support\PhoneNumber;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * @group unit
 *
 * Định dạng số điện thoại Việt Nam dùng chung cho đặt vé và đăng ký (QA-02).
 */
final class PhoneNumberTest extends TestCase
{
    #[DataProvider('validNumbers')]
    public function testAcceptsVietnameseNumbers(string $phone): void
    {
        $this->assertTrue(PhoneNumber::isValid($phone));
    }

    /** @return array<string, array{string}> */
    public static function validNumbers(): array
    {
        return [
            'di động 10 số' => ['0901234567'],
            'đầu 03' => ['0381234567'],
            'mã quốc gia' => ['+84901234567'],
            'có dấu cách, chấm, gạch' => ['+84 901-234.567'],
            'cố định 11 số' => ['02838123456'],
            'khoảng trắng hai đầu' => [' 0901234567 '],
        ];
    }

    #[DataProvider('invalidNumbers')]
    public function testRejectsMalformedNumbers(string $phone): void
    {
        $this->assertFalse(PhoneNumber::isValid($phone));
    }

    /** @return array<string, array{string}> */
    public static function invalidNumbers(): array
    {
        return [
            'chữ' => ['abc'],
            'thiếu số' => ['090123456'],
            'thừa số' => ['09012345678'],
            'không bắt đầu bằng 0' => ['9012345678'],
            'đầu 01 cũ' => ['01234567890'],
            'ký tự lạ' => ['0901<23>4567'],
            'rỗng' => [''],
            'số toàn cầu khác' => ['+14155552671'],
        ];
    }
}
