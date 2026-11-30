<?php

declare(strict_types=1);

namespace App\Tests\Integration\Admin;

use App\Contracts\Payment\VerifiedNotification;
use App\Services\Payment\PaymentAdminReadService;
use App\Services\Payment\PaymentReconciler;
use App\Tests\Integration\Payment\RefundFixtureTrait;
use App\Tests\Support\DispatchesHttp;
use App\Tests\Support\FaultInjectingPdo;
use App\Tests\Support\LaravelConnection;
use App\Tests\Support\TestRequest as Request;
use App\Tests\Support\TestResponse as Response;
use PDO;
use PDOException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * API đọc của trang "Thanh toán" (M7 D9): danh sách "Cần xử lý", chi tiết lượt, thao tác server cho phép.
 *
 * @group integration
 */
final class AdminPaymentReadTest extends TestCase
{
    use DispatchesHttp;
    use RefundFixtureTrait;

    private const LIST_PATH = '/api/admin/payments';
    private const DETAIL_PATH = '/api/admin/payments/detail';

    /** @var array{cookie:string,token:string,visitorId:int}|null */
    private ?array $admin = null;

    protected function setUp(): void
    {
        $this->setUpRefundFixture();
    }

    protected function tearDown(): void
    {
        $this->tearDownRefundFixture('AdminPaymentReadTest');
    }

    public function testThreeGroupsAndCounts(): void
    {
        $late = $this->lateCapture();
        $suspect = $this->suspect();
        $skipped = $this->otherChannel();

        $review = $this->listing([]);

        $this->assertSame(['review' => 2, 'manual' => 2, 'skipped' => 1], $review['counts']);
        $this->assertSame([$suspect['id'], $late['id']], array_column($review['items'], 'attempt_id'));
        $this->assertSame(['page' => 1, 'per_page' => 20, 'has_more' => false], $review['pagination']);
        $row = $review['items'][1];
        $this->assertSame(
            [$late['bookingCode'], 'fake', 75000, 75000, 'succeeded', 'manual_review', ['late_capture']],
            [$row['booking_code'], $row['provider'], $row['amount_vnd'], $row['captured_amount_vnd'], $row['status'],
                $row['reconciliation_state'], $row['review_reasons']]
        );
        $this->assertMatchesRegularExpression('/\A\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d\.\d{6}Z\z/', $row['created_at']);
        $this->assertSame([$suspect['id'], $late['id']], array_column($this->listing(['group' => 'manual'])['items'], 'attempt_id'));
        $this->assertSame([$skipped['id']], array_column($this->listing(['group' => 'skipped'])['items'], 'attempt_id'));
        $paged = $this->listing(['per_page' => '1']);
        $this->assertSame([[$suspect['id']], true], [array_column($paged['items'], 'attempt_id'), $paged['pagination']['has_more']]);
        $this->assertSame([$late['id']], array_column($this->listing(['per_page' => '1', 'page' => '2'])['items'], 'attempt_id'));
    }

    public function testSkippedMatchesReconcilerCount(): void
    {
        $this->otherChannel();
        $count = $this->listing(['group' => 'skipped'])['counts']['skipped'];
        $connection = LaravelConnection::on($this->pdo);

        $run = (new PaymentReconciler($connection, $this->fakeRegistry(), $this->paymentService()))->run();

        $this->assertSame([1, 1, 0], [$count, $run['skipped'], $run['claimed']]);
    }

    public function testDetailShowsLedgerAndAllowedActions(): void
    {
        $late = $this->lateCapture();

        $detail = $this->detail($late['id']);

        $this->assertSame([$late['bookingCode'], 'cancelled', false],
            [$detail['booking']['code'], $detail['booking']['status'], $detail['booking']['winning']]);
        $this->assertSame([75000, 'manual_review'],
            [$detail['attempt']['captured_amount_vnd'], $detail['attempt']['reconciliation_state']]);
        $this->assertSame(['record_external'], $detail['actions']);
        // Yêu cầu chưa duyệt không giữ chỗ hạn mức.
        $this->assertSame(75000, $detail['refund_remaining_vnd']);
        $this->assertFalse($detail['busy']);
        [$review] = $detail['reviews'];
        $this->assertSame(['late_capture', ['investigate'], []], [$review['reason'], $review['actions'], $review['resolution_codes']]);
        [$refund] = $detail['refunds'];
        $this->assertSame(
            [$late['refund'], 'requested', 1, 75000, ['approve', 'cancel']],
            [$refund['id'], $refund['status'], $refund['version'], $refund['amount_vnd'], $refund['actions']]
        );
        $this->assertSame(['late_capture'], array_column($detail['notifications'], 'result_code'));
        $this->assertSame($detail['notifications'][0]['id'], $detail['latest_notification_id']);
        $this->assertSame(['ipn', 75000, true], [$detail['notifications'][0]['source'],
            $detail['notifications'][0]['observed_amount_vnd'], $detail['notifications'][0]['signature_valid']]);

        $ledger = new \App\Services\Payment\RefundLedger(LaravelConnection::on($this->pdo));
        $ledger->approve($late['refund'], 1, $this->actor);
        $approved = $this->detail($late['id']);
        $this->assertSame(['cancel', 'mark_processing'], $approved['refunds'][0]['actions']);
        $this->assertSame(0, $approved['refund_remaining_vnd']);
        $this->assertSame(['refund.approved', 'payment_review.refund_required'], array_column($approved['audit'], 'action'));
        $ledger->markProcessing($late['refund'], 2, $this->actor);
        $this->assertSame(['record_result'], $this->detail($late['id'])['refunds'][0]['actions']);
        $ledger->cancel($this->forceRequested($late['id'], 75000), 1, 'x', $this->actor);
    }

    public function testDetailActionsFollowAttemptAndBookingState(): void
    {
        $suspect = $this->suspect();
        $detail = $this->detail($suspect['id']);
        $this->assertSame(0, $detail['refund_remaining_vnd'], 'Chưa thu thì không có gì để hoàn.');
        $this->assertSame(['requeue'], $detail['actions']);
        $this->assertSame(['confirmed_not_captured'], $detail['reviews'][0]['resolution_codes']);

        $this->cancel($suspect);
        $this->assertSame(['requeue', 'record_capture'], $this->detail($suspect['id'])['actions']);

        $closed = $this->otherChannel();
        $this->cancel($closed);
        $this->assertSame(['dismiss', 'record_capture'], $this->detail($closed['id'])['actions']);

        $this->pdo->prepare("UPDATE payment_transactions SET reconcile_locked_by = 'worker',
            reconcile_locked_until = DATE_ADD(UTC_TIMESTAMP(6), INTERVAL 60 SECOND) WHERE id = ?")->execute([$suspect['id']]);
        $busy = $this->detail($suspect['id']);
        $this->assertSame([true, [], [], ['investigate']],
            [$busy['busy'], $busy['actions'], $busy['reviews'][0]['resolution_codes'], $busy['reviews'][0]['actions']]);

        $winning = $this->attempt();
        $this->notify($winning, 'odd', 76000, VerifiedNotification::FAILED);
        $this->notify($winning, 'paid', 75000, VerifiedNotification::CAPTURED);
        $won = $this->detail($winning['id']);
        $this->assertSame([true, [], ['no_extra_funds']],
            [$won['booking']['winning'], $won['actions'], $won['reviews'][0]['resolution_codes']]);
    }

    /** Webhook tới giữa chừng: chi tiết phải là một thời điểm, không ghép thông báo mới với trạng thái cũ. */
    public function testDetailIsOneSnapshot(): void
    {
        $fx = $this->suspect();
        $before = (int) $this->one('SELECT MAX(id) AS id FROM payment_notifications WHERE transaction_id = ?', $fx['id'])['id'];
        $reader = $this->faultPdo();
        $written = 0;
        $reader->afterExecute('/from `payment_transactions`/i', function () use ($fx, &$written): void {
            $written++;
            $this->notify($fx, 'paid-meanwhile', 75000, VerifiedNotification::CAPTURED);
        });

        $detail = (new PaymentAdminReadService(LaravelConnection::on($reader), $this->fakeRegistry()))->detail($fx['id']);

        $this->assertSame(1, $written);
        $this->assertSame('succeeded', $this->row($fx['id'])['status']);
        $this->assertSame(
            ['pending', 'pending_payment', $before, ['confirmed_not_captured']],
            [$detail['attempt']['status'], $detail['booking']['status'], $detail['latest_notification_id'],
                $detail['reviews'][0]['resolution_codes']]
        );
        $this->assertFalse($reader->inTransaction());
    }

    /** COMMIT lỗi khi PDO còn trong transaction: kết nối bị bỏ, lần ghi sau không rơi vào transaction đọc. */
    public function testFailedSnapshotCommitDropsConnection(): void
    {
        $fx = $this->suspect();
        $reader = $this->faultPdo();
        $reader->failNextCommit('throw_keep_open');
        $connection = LaravelConnection::on($reader);

        $error = null;
        try {
            (new PaymentAdminReadService($connection, $this->fakeRegistry()))->detail($fx['id']);
        } catch (PDOException $e) {
            $error = $e;
        }

        // Đúng lỗi COMMIT đã tiêm ra tới caller.
        $this->assertSame(2013, $error?->errorInfo[1] ?? null);
        $this->assertStringContainsString('injected commit failure', $error->getMessage());
        $this->assertFalse($reader->inTransaction());
        $this->assertNotSame($reader, $connection->getRawPdo());
        $this->assertSame(0, $connection->transactionLevel());
    }

    public function testDetailOmitsPaymentUrlAndPayload(): void
    {
        $fx = $this->attempt();
        $this->notify($fx, 'suspect', 75000, VerifiedNotification::SUSPECT);

        $body = $this->get(self::DETAIL_PATH, ['attempt_id' => (string) $fx['id']])->getBody();

        foreach (['payment_url', 'ciphertext', 'safe_payload', 'payload_hash', 'event_key', 'encryption_key', 'request_id'] as $secret) {
            $this->assertStringNotContainsString($secret, $body);
        }
    }

    public function testCustomerAndStaffForbidden(): void
    {
        foreach ([self::LIST_PATH => [], self::DETAIL_PATH => ['attempt_id' => '1']] as $path => $query) {
            foreach (['customer', 'staff'] as $role) {
                $this->assertSame(403, $this->get($path, $query, $this->account($role))->getStatus(), $role . $path);
            }
            $this->assertSame(401, $this->dispatch(Request::forTest('GET', $path, query: $query))->getStatus());
        }
    }

    #[DataProvider('badRequests')]
    public function testBadGroupOrIdRejected(string $path, array $query, int $status, string $error): void
    {
        $response = $this->get($path, $query);

        $this->assertSame($status, $response->getStatus(), $response->getBody());
        $this->assertSame(['ok' => false, 'error' => $error], json_decode($response->getBody(), true));
        $this->assertSame('no-store', $response->getHeaders()['Cache-Control'] ?? null);
    }

    public static function badRequests(): array
    {
        return [
            'nhóm lạ' => [self::LIST_PATH, ['group' => 'all'], 400, 'invalid_request'],
            'trang 0' => [self::LIST_PATH, ['page' => '0'], 400, 'invalid_request'],
            'per_page quá lớn' => [self::LIST_PATH, ['per_page' => '101'], 400, 'invalid_request'],
            'thiếu id' => [self::DETAIL_PATH, [], 400, 'invalid_request'],
            'id chữ' => [self::DETAIL_PATH, ['attempt_id' => 'abc'], 400, 'invalid_request'],
            'id lạ' => [self::DETAIL_PATH, ['attempt_id' => '999999999'], 404, 'attempt_not_found'],
        ];
    }

    private function faultPdo(): FaultInjectingPdo
    {
        $config = require dirname(__DIR__, 3) . '/config/cinema/database.php';
        $pdo = new FaultInjectingPdo(
            sprintf('mysql:host=%s;port=%d;dbname=%s;charset=%s', $config['host'], $config['port'], $config['name'],
                $config['charset']),
            $config['user'],
            $config['password']
        );
        $identity = $pdo->query('SELECT DATABASE(), @@server_uuid')->fetch(PDO::FETCH_NUM);
        $this->assertSame(['cinema_booking_test', getenv('CINEMA_VERIFY_SERVER_UUID')], $identity);

        return $pdo;
    }

    /** @return array<string,mixed> */
    private function suspect(): array
    {
        $fx = $this->attempt();
        $this->notify($fx, 'suspect', 75000, VerifiedNotification::SUSPECT);

        return $fx;
    }

    /** Lượt đến hạn của kênh mà cổng đang bật không hỏi được. @return array<string,mixed> */
    private function otherChannel(): array
    {
        $fx = $this->attempt();
        $this->pdo->prepare("UPDATE payment_transactions SET merchant_account_code = 'OLD', next_reconcile_at = NULL
            WHERE id = ?")->execute([$fx['id']]);

        return $fx;
    }

    /** @return array{cookie:string,token:string,visitorId:int} */
    private function account(string $role): array
    {
        $id = $this->seedUserFixture('m7-admin-' . bin2hex(random_bytes(8)) . '@example.com', roleCode: $role);
        $this->trackUserId($id);
        $session = $this->loginCookie($id, $this->pdo);
        $this->trackSessionId($session['visitorId']);

        return $session;
    }

    /** @param array<string,string> $query */
    private function get(string $path, array $query, ?array $account = null): Response
    {
        $account ??= $this->admin ??= $this->account('admin');

        return $this->dispatch(Request::forTest('GET', $path, query: $query, cookies: ['cinema_session' => $account['cookie']]));
    }

    private function dispatch(Request $request): Response
    {
        return $this->withLegacyEnv([
            'CINEMA_APP_ENV' => 'test',
            'CINEMA_APP_KEYS' => 'k1:' . base64_encode(str_repeat('a', 32)),
            'CINEMA_PAYMENT_PROVIDERS' => 'fake',
            'CINEMA_PAYMENT_FAKE_SECRET' => 'refund-secret',
        ], fn (): Response => $this->dispatchLegacy($request, $this->pdo));
    }

    /** @param array<string,string> $query */
    private function listing(array $query): array
    {
        return $this->json($this->get(self::LIST_PATH, $query));
    }

    private function detail(int $attemptId): array
    {
        return $this->json($this->get(self::DETAIL_PATH, ['attempt_id' => (string) $attemptId]));
    }

    private function json(Response $response): array
    {
        $this->assertSame(200, $response->getStatus(), $response->getBody());
        $this->assertSame('no-store', $response->getHeaders()['Cache-Control'] ?? null);
        $body = json_decode($response->getBody(), true, 512, JSON_THROW_ON_ERROR);
        $this->assertTrue($body['ok']);

        return $body;
    }
}
