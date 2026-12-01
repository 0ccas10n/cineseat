<?php

declare(strict_types=1);

namespace App\Tests\Feature\Database;

use App\Tests\TestCase;
use Illuminate\Support\Facades\DB;
use Pdo\Mysql;

final class SchemaClientTlsTest extends TestCase
{
    public function test_mysql_connection_disables_client_cert_verification(): void
    {
        // Laravel dùng tùy chọn PDO này khi dựng lệnh dump và nạp schema MySQL.
        $options = config('database.connections.mysql.options', []);
        $this->assertSame(false, $options[Mysql::ATTR_SSL_VERIFY_SERVER_CERT] ?? null);
    }

    public function test_pdo_connection_still_works(): void
    {
        $this->assertCount(1, DB::select('SELECT 1'));
        $ssl = DB::selectOne("SHOW SESSION STATUS LIKE 'Ssl_cipher'");
        $this->assertSame('', $ssl->Value ?? null);
    }
}
