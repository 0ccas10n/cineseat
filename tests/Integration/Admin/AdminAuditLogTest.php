<?php

declare(strict_types=1);

namespace App\Tests\Integration\Admin;

use App\Tests\Integration\Booking\BookingFixtureTrait;
use DOMDocument;
use DOMXPath;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Trang xem nhật ký (M7 M7d): chỉ đọc, lọc theo đối tượng, trả đúng nội dung đã ghi.
 *
 * @group integration
 */
final class AdminAuditLogTest extends TestCase
{
    use AdminApiFixtureTrait;
    use BookingFixtureTrait;

    private const PATH = '/api/admin/audit-logs';
    /** Loại đối tượng chỉ test dùng, nên không lẫn với dòng thật. */
    private const TYPE = 'm7_audit_probe';

    protected function setUp(): void
    {
        $this->setUpHoldFixture();
        $this->lockAndSnapshot();
    }

    protected function tearDown(): void
    {
        if (!$this->pdo->inTransaction()) {
            $this->pdo->prepare('DELETE FROM audit_logs WHERE entity_type = ?')->execute([self::TYPE]);
        }
        $this->tearDownHoldFixture('AdminAuditLogTest');
    }

    public function testFiltersByEntityNewestFirst(): void
    {
        $first = $this->entry(1, 'probe.created');
        $other = $this->entry(2, 'probe.created');
        $last = $this->entry(1, 'probe.changed');

        $this->assertSame([$last, $other, $first], $this->ids(['entity_type' => self::TYPE]));
        $this->assertSame([$last, $first], $this->ids(['entity_type' => self::TYPE, 'entity_id' => '1']));
        $this->assertSame([], $this->ids(['entity_type' => self::TYPE, 'entity_id' => '3']));
        // Form lọc gửi trường rỗng như không lọc.
        $this->assertSame($last, $this->ids(['entity_type' => '', 'entity_id' => ''])[0]);
        $paged = $this->ok($this->get(self::PATH, ['entity_type' => self::TYPE, 'per_page' => '2']));
        $this->assertSame([[$last, $other], true],
            [array_column($paged['items'], 'id'), $paged['pagination']['has_more']]);
        $this->assertSame([$first], $this->ids(['entity_type' => self::TYPE, 'per_page' => '2', 'page' => '2']));
    }

    public function testEntryReturnsStoredContentAsData(): void
    {
        $user = $this->makeCustomer()['userId'];
        $this->entry(7, 'probe.changed', $user, ['note' => '<script>alert(1)</script>'], ['note' => 'sau "đó"', 'n' => 2]);

        [$row] = $this->ok($this->get(self::PATH, ['entity_type' => self::TYPE]))['items'];

        $this->assertSame(['probe.changed', self::TYPE, 7, 'staff', $user],
            [$row['action'], $row['entity_type'], $row['entity_id'], $row['actor_kind'], $row['actor_user_id']]);
        $this->assertSame(['note' => '<script>alert(1)</script>'], $row['before']);
        $this->assertSame(['n' => 2, 'note' => 'sau "đó"'], $this->sorted($row['after']));
        $this->assertMatchesRegularExpression('/\A\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d\.\d{6}Z\z/', $row['created_at']);
        $this->assertSame(['id', 'action', 'entity_type', 'entity_id', 'actor_kind', 'actor_user_id', 'before', 'after',
            'created_at'], array_keys($row));
    }

    #[DataProvider('badRequests')]
    public function testBadFilterRejected(array $query): void
    {
        $this->assertError(400, 'invalid_request', $this->get(self::PATH, $query));
    }

    public static function badRequests(): array
    {
        return [
            'loại có ký tự lạ' => [['entity_type' => 'a b']],
            'loại hoa' => [['entity_type' => 'Refund']],
            'loại quá dài' => [['entity_type' => str_repeat('a', 65)]],
            'loại là mảng' => [['entity_type' => ['x']]],
            'mã mà không có loại' => [['entity_id' => '1']],
            'mã 0' => [['entity_type' => 'refund', 'entity_id' => '0']],
            'mã chữ' => [['entity_type' => 'refund', 'entity_id' => 'x']],
            'trang 0' => [['page' => '0']],
        ];
    }

    public function testOnlyAdminReads(): void
    {
        foreach (['customer', 'staff'] as $role) {
            $account = $this->account($role);
            $this->assertSame(403, $this->get(self::PATH, [], $account)->getStatus(), $role);
            $this->assertSame(403, $this->get('/admin/audit-logs', [], $account)->getStatus(), $role);
        }
        $this->assertSame(401, $this->guest(self::PATH)->getStatus());
    }

    public function testPageShell(): void
    {
        $response = $this->get('/admin/audit-logs');

        $this->assertSame(200, $response->getStatus(), $response->getBody());
        $this->assertSame('no-store', $response->getHeaders()['Cache-Control'] ?? null);
        $document = new DOMDocument();
        $document->loadHTML('<?xml encoding="UTF-8">' . $response->getBody(), LIBXML_NOERROR | LIBXML_NOWARNING);
        $xpath = new DOMXPath($document);
        $this->assertSame('/api/admin/audit-logs',
            $xpath->query('//*[@id="admin-audit-logs"]')->item(0)?->getAttribute('data-api'));
        $this->assertSame(1, $xpath->query('//script[@src="/assets/js/admin-audit-logs.js"]')->length);
    }

    private function entry(int $entityId, string $action, ?int $actor = null, ?array $before = null, ?array $after = null): int
    {
        $this->pdo->prepare("INSERT INTO audit_logs (actor_user_id, actor_kind, action, entity_type, entity_id,
                before_safe, after_safe, created_at) VALUES (?, 'staff', ?, ?, ?, ?, ?, UTC_TIMESTAMP(6))")
            ->execute([$actor, $action, self::TYPE, $entityId,
                $before === null ? null : json_encode($before), $after === null ? null : json_encode($after)]);

        return (int) $this->pdo->lastInsertId();
    }

    /** @param array<string,string> $query @return list<int> */
    private function ids(array $query): array
    {
        return array_column($this->ok($this->get(self::PATH, $query))['items'], 'id');
    }

    private function sorted(array $values): array
    {
        ksort($values);

        return $values;
    }
}
