<?php

declare(strict_types=1);

namespace App\Tests\Integration\Destructive;

use App\Tests\Support\DestructiveDatabaseTrait;
use PHPUnit\Framework\TestCase;

/**
 * @group destructive
 *
 * Hai ca cần database RỖNG (F1d S3, D1–D4): seed từ chối khi chưa migrate, và lượt bị từ chối ở `setUp`
 * không xóa dữ liệu. Chỉ chạy qua `phpunit.destructive.xml` trên disposable verify
 * stack (MySQL mới); suite mặc định loại cả thư mục lẫn group này.
 *
 * Mỗi test tự sở hữu DB: setUp chạy guard rồi yêu cầu DB rỗng, chỉ khi cả hai đạt mới nhận ownership;
 * tearDown chỉ reset DB đã sở hữu (guard chạy lại trước mọi DDL), kể cả khi test fail giữa chừng —
 * DB bị setUp từ chối không bao giờ bị xoá (D4 r14). Không phụ thuộc thứ tự chạy.
 */
final class FreshDatabaseTest extends TestCase
{
    use DestructiveDatabaseTrait;

    public function testSeedRefusesOnUnmigratedDatabase(): void
    {
        $run = $this->cli(
            [PHP_BINARY, 'artisan', 'db:seed', '--no-interaction', '--force'],
            ['CINEMA_APP_ENV' => 'dev']
        );

        $this->assertNotSame(0, $run['exit'], $this->describe($run));
        $this->assertStringContainsString('Schema not ready', $run['stdout'] . $run['stderr']);
        $this->assertSame([], $this->tables(), 'seed không được tạo object nào trên DB chưa migrate');
    }

    /**
     * Regression D4 r14: setUp từ chối DB không rỗng thì tearDown không được xoá dữ liệu đó.
     * Chạy PHPUnit con thật cho test seed khi DB đã có bảng sentinel (filter chỉ nhắm test seed ⇒ không đệ quy).
     */
    public function testRejectedSetUpLeavesExistingDataUntouched(): void
    {
        $this->pdo()->exec('CREATE TABLE f1d_sentinel (id INT PRIMARY KEY)');
        $this->pdo()->exec('INSERT INTO f1d_sentinel (id) VALUES (1)');

        $child = $this->cli([
            PHP_BINARY, 'vendor/bin/phpunit', '-c', 'phpunit.destructive.xml', '--colors=never',
            '--filter', 'testSeedRefusesOnUnmigratedDatabase',
        ], []);

        $this->assertNotSame(0, $child['exit'], $this->describe($child));
        $this->assertStringContainsString('destructive: DB phải rỗng khi bắt đầu test', $child['stdout'], $this->describe($child));
        $this->assertStringContainsString('Failures: 1', $child['stdout'], $this->describe($child));
        $this->assertStringNotContainsString('destructive reset lỗi', $child['stdout'], $this->describe($child));
        $this->assertStringNotContainsString('object còn sót', $child['stdout'], $this->describe($child));
        $this->assertSame(['f1d_sentinel'], $this->tables(), 'dữ liệu bị setUp từ chối phải còn nguyên');
        $this->assertSame(1, $this->countRows('f1d_sentinel'));
    }
}
