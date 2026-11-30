<?php

declare(strict_types=1);

namespace App\Tests\Integration\Admin;

use App\Services\BookingService;
use App\Tests\Integration\Booking\BookingFixtureTrait;
use App\Tests\Support\LaravelConnection;
use DOMDocument;
use DOMXPath;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Bắp nước của quản trị (M7 D15): liệt kê, tạo, sửa tên/giá/bật tắt; SKU bất biến; đơn cũ giữ bản chụp.
 *
 * @group integration
 */
final class AdminConcessionTest extends TestCase
{
    use AdminApiFixtureTrait;
    use BookingFixtureTrait;

    private const PATH = '/api/admin/concessions';
    private const UPDATE = '/api/admin/concessions/update';

    /** @var list<string> SKU tạo qua API trong test */
    private array $skus = [];

    protected function setUp(): void
    {
        $this->setUpHoldFixture();
        $this->lockAndSnapshot();
    }

    protected function tearDown(): void
    {
        if (!$this->pdo->inTransaction()) {
            $find = $this->pdo->prepare('SELECT id FROM concessions WHERE sku = ?');
            foreach ($this->skus as $sku) {
                $find->execute([$sku]);
                $id = $find->fetchColumn();
                // Dọn chung xóa dòng của đơn trước rồi mới tới combo.
                if ($id !== false) {
                    $this->ids['concessions'][] = (int) $id;
                }
            }
        }
        $this->tearDownHoldFixture('AdminConcessionTest');
    }

    public function testCreateAppearsInAdminAndPublicLists(): void
    {
        $sku = $this->sku();

        $body = $this->ok($this->post(self::PATH, ['sku' => $sku, 'name' => 'Combo <b>', 'price_vnd' => '45000']), 201);

        $this->assertSame('created', $body['outcome']);
        $row = $this->concession($body['concession_id']);
        $this->assertSame([$sku, 'Combo <b>', 45000, 1, null],
            [$row['sku'], $row['name'], (int) $row['price_vnd'], (int) $row['is_active'], $row['image_path']]);
        $this->assertNotNull($row['updated_at']);
        $listed = $this->listed($body['concession_id']);
        $this->assertSame([$sku, 'Combo <b>', 45000, true], [$listed['sku'], $listed['name'], $listed['price_vnd'],
            $listed['is_active']]);
        $this->assertSame($row['updated_at'], str_replace(['T', 'Z'], [' ', ''], $listed['updated_at']));
        $this->assertContains($sku, $this->publicSkus());
    }

    public function testFreeItemAllowedAndDuplicateSkuRejected(): void
    {
        $sku = $this->sku();
        $this->ok($this->post(self::PATH, ['sku' => $sku, 'name' => 'Nước lọc', 'price_vnd' => '0']), 201);

        foreach ([$sku, strtoupper($sku)] as $again) {
            $this->assertError(409, 'duplicate_sku',
                $this->post(self::PATH, ['sku' => $again, 'name' => 'Khác', 'price_vnd' => '1000']));
        }
    }

    public function testUpdateChangesNamePriceAndActive(): void
    {
        $id = $this->seedConcession();
        $token = $this->listed($id)['updated_at'] ?? '';

        $body = $this->ok($this->update($id, $token, ['name' => 'Tên mới', 'price_vnd' => '30000', 'is_active' => '0']));

        $this->assertSame('updated', $body['outcome']);
        $row = $this->concession($id);
        $this->assertSame(['Tên mới', 30000, 0], [$row['name'], (int) $row['price_vnd'], (int) $row['is_active']]);
        $this->assertNotSame($token, $this->listed($id)['updated_at']);
    }

    public function testStaleTokenRejected(): void
    {
        $id = $this->seedConcession();
        $old = $this->listed($id)['updated_at'];
        $this->ok($this->update($id, $old, ['name' => 'Lần một']));

        $this->assertError(409, 'stale', $this->update($id, $old, ['name' => 'Lần hai']));
        $this->assertError(409, 'stale', $this->update($id, '', ['name' => 'Lần hai']));
        $this->assertSame('Lần một', $this->concession($id)['name']);
    }

    public function testNoChangeKeepsToken(): void
    {
        $id = $this->seedConcession(['name' => 'Giữ nguyên', 'price_vnd' => 20000]);
        $token = $this->listed($id)['updated_at'];

        $body = $this->ok($this->update($id, $token, ['name' => 'Giữ nguyên', 'price_vnd' => '20000']));

        $this->assertSame('unchanged', $body['outcome']);
        $this->assertSame($token, $this->listed($id)['updated_at']);
    }

    /** Dòng seed cũ không có `updated_at`: token rỗng, sửa xong thì có token. */
    public function testRowWithoutTokenCanBeUpdatedOnce(): void
    {
        $id = $this->seedConcession();
        $this->pdo->prepare('UPDATE concessions SET updated_at = NULL WHERE id = ?')->execute([$id]);
        $this->assertNull($this->listed($id)['updated_at']);

        $this->ok($this->update($id, '', ['name' => 'Có token']));

        $this->assertNotNull($this->listed($id)['updated_at']);
        $this->assertError(409, 'stale', $this->update($id, '', ['name' => 'Lại']));
    }

    public function testSkuCannotBeChanged(): void
    {
        $id = $this->seedConcession();
        $before = $this->concession($id);

        $this->assertError(400, 'invalid_request', $this->update($id, $this->listed($id)['updated_at'],
            ['sku' => 'sku-moi', 'name' => 'Đổi']));

        $this->assertSame($before, $this->concession($id));
    }

    public function testStoppedItemLeavesPublicListAndOldOrderKeepsSnapshot(): void
    {
        $fx = $this->makeFixture();
        $id = $this->seedConcession(['name' => 'Bắp lớn', 'price_vnd' => 50000]);
        $sku = $this->concession($id)['sku'];
        $customer = $this->makeCustomer();
        $hold = $this->holdFor($customer['sessionId'], $fx['showtimeId'], [$fx['seats'][0]]);
        $booking = (new BookingService(LaravelConnection::on($this->pdo)))->createFromHold($customer['sessionId'],
            $customer['userId'], $hold, [], [['concession_id' => $id, 'quantity' => 2]]);
        $snapshot = $this->bookingConcessionsOf((int) $this->bookingByCode($booking['code'])['id']);
        $this->assertContains($sku, $this->publicSkus());

        $this->ok($this->update($id, $this->listed($id)['updated_at'],
            ['name' => 'Đổi tên', 'price_vnd' => '99000', 'is_active' => '0']));

        $this->assertNotContains($sku, $this->publicSkus());
        $this->assertSame($snapshot,
            $this->bookingConcessionsOf((int) $this->bookingByCode($booking['code'])['id']));
        $this->assertSame(['Bắp lớn', 50000], [$snapshot[0]['name_snapshot'], (int) $snapshot[0]['unit_price_vnd']]);
        $this->assertFalse($this->listed($id)['is_active'], 'Quản trị vẫn thấy dòng đã ngừng.');
    }

    #[DataProvider('invalidCreate')]
    public function testInvalidCreateRejected(array $change, string $error): void
    {
        $sku = $this->sku();
        $before = $this->count_();

        $this->assertError(400, $error, $this->post(self::PATH,
            $change + ['sku' => $sku, 'name' => 'Tên', 'price_vnd' => '1000']));
        $this->assertSame($before, $this->count_());
    }

    public static function invalidCreate(): array
    {
        return [
            'sku rỗng' => [['sku' => ''], 'invalid_sku'],
            'sku có cách' => [['sku' => 'a b'], 'invalid_sku'],
            'sku bắt đầu bằng gạch' => [['sku' => '-a'], 'invalid_sku'],
            'sku quá dài' => [['sku' => str_repeat('a', 65)], 'invalid_sku'],
            'tên rỗng' => [['name' => ''], 'invalid_name'],
            'tên thừa cách' => [['name' => ' Bắp'], 'invalid_name'],
            'tên quá dài' => [['name' => str_repeat('á', 151)], 'invalid_name'],
            'tên xuống dòng' => [['name' => "a\nb"], 'invalid_name'],
            'tên không phải UTF-8' => [['name' => "\xff"], 'invalid_name'],
            'giá trên trần' => [['price_vnd' => '10000001'], 'invalid_price'],
            'giá âm' => [['price_vnd' => '-1'], 'invalid_request'],
            'giá chữ' => [['price_vnd' => '45.000'], 'invalid_request'],
            'tên là mảng' => [['name' => ['x']], 'invalid_request'],
        ];
    }

    #[DataProvider('invalidUpdate')]
    public function testInvalidUpdateRejected(array $change, int $status, string $error): void
    {
        $id = $this->seedConcession();
        $before = $this->concession($id);

        $this->assertError($status, $error, $this->update($id, $this->listed($id)['updated_at'], $change));
        $this->assertSame($before, $this->concession($id));
    }

    public static function invalidUpdate(): array
    {
        return [
            'tên rỗng' => [['name' => ''], 400, 'invalid_name'],
            'giá trên trần' => [['price_vnd' => '10000001'], 400, 'invalid_price'],
            'bật tắt lạ' => [['is_active' => '2'], 400, 'invalid_request'],
            'token sai dạng' => [['expected_updated_at' => 'hôm qua'], 400, 'invalid_request'],
            'id lạ' => [['concession_id' => '999999999'], 404, 'concession_not_found'],
        ];
    }

    public function testOnlyAdminWithCsrfCanWrite(): void
    {
        $staff = $this->account('staff');
        $form = ['sku' => $this->sku(), 'name' => 'x', 'price_vnd' => '1000'];
        $before = $this->count_();

        $this->assertSame(403, $this->post(self::PATH, $form, $staff)->getStatus());
        $this->assertSame(403, $this->get(self::PATH, [], $staff)->getStatus());
        $this->assertSame(403, $this->post(self::PATH, $form, null, null)->getStatus());
        $this->assertSame(401, $this->guest(self::PATH)->getStatus());
        $this->assertSame($before, $this->count_());
    }

    public function testPageShellForAdminOnly(): void
    {
        $this->assertSame(403, $this->get('/admin/concessions', [], $this->account('staff'))->getStatus());

        $response = $this->get('/admin/concessions');

        $this->assertSame(200, $response->getStatus(), $response->getBody());
        $this->assertSame('no-store', $response->getHeaders()['Cache-Control'] ?? null);
        $document = new DOMDocument();
        $document->loadHTML('<?xml encoding="UTF-8">' . $response->getBody(), LIBXML_NOERROR | LIBXML_NOWARNING);
        $xpath = new DOMXPath($document);
        $root = $xpath->query('//*[@id="admin-concessions"]')->item(0);
        $this->assertNotNull($root);
        $this->assertSame('/api/admin/concessions', $root->getAttribute('data-api'));
        $this->assertNotSame('', $root->getAttribute('data-csrf-token'));
        $this->assertSame(1, $xpath->query('//script[@src="/assets/js/admin-concessions.js"]')->length);
    }

    private function sku(): string
    {
        return $this->skus[] = 'adm-' . bin2hex(random_bytes(6));
    }

    /** @param array<string,mixed> $change */
    private function update(int $id, ?string $token, array $change): \App\Tests\Support\TestResponse
    {
        $row = $this->concession($id);

        return $this->post(self::UPDATE, $change + [
            'concession_id' => (string) $id, 'name' => $row['name'], 'price_vnd' => (string) $row['price_vnd'],
            'is_active' => (string) $row['is_active'], 'expected_updated_at' => (string) $token,
        ]);
    }

    /** @return array<string,mixed> */
    private function concession(int $id): array
    {
        $statement = $this->pdo->prepare('SELECT * FROM concessions WHERE id = ?');
        $statement->execute([$id]);
        $row = $statement->fetch();
        $this->assertIsArray($row);

        return $row;
    }

    /** Dòng của combo trong danh sách quản trị (mới trước nên ở trang đầu). @return array<string,mixed> */
    private function listed(int $id): array
    {
        $items = $this->ok($this->get(self::PATH, ['per_page' => '100']))['items'];
        $found = array_column($items, null, 'id')[$id] ?? null;
        $this->assertIsArray($found);

        return $found;
    }

    /** @return list<string> */
    private function publicSkus(): array
    {
        $body = json_decode($this->guest('/api/concessions')->getBody(), true, 512, JSON_THROW_ON_ERROR);

        return array_column($body['concessions'], 'sku');
    }

    private function count_(): int
    {
        return (int) $this->pdo->query('SELECT COUNT(*) FROM concessions')->fetchColumn();
    }
}
