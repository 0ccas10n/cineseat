<?php

declare(strict_types=1);

namespace App\Tests\Integration\Admin;

use App\Contracts\Payment\VerifiedNotification;
use App\Tests\Integration\Payment\RefundFixtureTrait;
use App\Tests\Support\DispatchesHttp;
use App\Tests\Support\FaultInjectingPdo;
use App\Tests\Support\RoleGuardFailingPdo;
use App\Tests\Support\TestRequest as Request;
use App\Tests\Support\TestResponse as Response;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * API ghi của trang "Thanh toán" (M7 A4): đối soát tay và sổ hoàn tiền qua HTTP, mã lỗi, quyền, CSRF,
 * actor lấy từ phiên.
 *
 * @group integration
 */
final class AdminRefundActionTest extends TestCase
{
    use DispatchesHttp;
    use RefundFixtureTrait;

    private const REQUEUE = '/api/admin/payments/requeue';
    private const DISMISS = '/api/admin/payments/dismiss';
    private const RECORD_CAPTURE = '/api/admin/payments/record-capture';
    private const INVESTIGATE = '/api/admin/payment-reviews/investigate';
    private const RESOLVE = '/api/admin/payment-reviews/resolve';
    private const REQUEST = '/api/admin/refunds/request';
    private const APPROVE = '/api/admin/refunds/approve';
    private const CANCEL = '/api/admin/refunds/cancel';
    private const PROCESSING = '/api/admin/refunds/mark-processing';
    private const RESULT = '/api/admin/refunds/record-result';
    private const EXTERNAL = '/api/admin/refunds/record-external';

    private const ROUTES = [
        self::REQUEUE, self::DISMISS, self::RECORD_CAPTURE, self::INVESTIGATE, self::RESOLVE, self::REQUEST,
        self::APPROVE, self::CANCEL, self::PROCESSING, self::RESULT, self::EXTERNAL,
    ];

    /** @var array{cookie:string,token:string,visitorId:int,userId:int}|null */
    private ?array $admin = null;

    protected function setUp(): void
    {
        $this->setUpRefundFixture();
    }

    protected function tearDown(): void
    {
        $this->tearDownRefundFixture('AdminRefundActionTest');
    }

    public function testRequeueAndDismissRoutes(): void
    {
        $suspect = $this->suspect();
        $this->ok($this->post(self::REQUEUE, ['attempt_id' => $suspect['id']]));
        $this->assertSame('pending', $this->row($suspect['id'])['reconciliation_state']);

        $closed = $this->otherChannel();
        $this->cancel($closed);
        $this->ok($this->post(self::DISMISS, ['attempt_id' => $closed['id'], 'reference' => 'SK-1']));
        $row = $this->row($closed['id']);
        // Hủy đơn đã đóng lượt (`expired`); kết luận chỉ thôi hỏi cổng.
        $this->assertSame(['expired', 'settled'], [$row['status'], $row['reconciliation_state']]);
        $this->assertSame(['payment_transaction.dismissed'], $this->auditActions('payment_transaction', $closed['id']));
    }

    public function testInvestigateAndResolveRoutes(): void
    {
        $fx = $this->suspect();
        $review = $this->reviewOf($fx);

        $this->ok($this->post(self::INVESTIGATE, ['review_id' => $review]));
        $this->assertSame('investigating', $this->review($review)['status']);
        $this->ok($this->post(self::RESOLVE, [
            'review_id' => $review, 'resolution_code' => 'confirmed_not_captured', 'reference' => 'SK-2',
            'latest_notification_id' => $this->latestNotification($fx),
        ]));

        $row = $this->review($review);
        $this->assertSame(['resolved', 'confirmed_not_captured', 'SK-2', $this->adminId()],
            [$row['status'], $row['resolution_code'], $row['action_reference'], (int) $row['resolved_by']]);
    }

    public function testResolveCapturedReviewAcceptsNoNotification(): void
    {
        $fx = $this->attempt();
        $this->notify($fx, 'odd', 76000, VerifiedNotification::FAILED);
        $this->notify($fx, 'paid', 75000, VerifiedNotification::CAPTURED);
        $review = $this->reviewOf($fx);

        $this->ok($this->post(self::RESOLVE, [
            'review_id' => $review, 'resolution_code' => 'no_extra_funds', 'reference' => 'SK-3',
            'latest_notification_id' => $this->latestNotification($fx),
        ]));
        $this->assertSame('resolved', $this->review($review)['status']);
        // `0` hợp lệ về dạng (lượt chưa có thông báo); ở đây lệch nên là dữ liệu cũ.
        $this->assertError(409, 'review_not_resolvable', $this->post(self::RESOLVE, [
            'review_id' => $review, 'resolution_code' => 'no_extra_funds', 'reference' => 'SK-3',
            'latest_notification_id' => $this->latestNotification($fx),
        ]));
        $this->assertError(409, 'stale_view', $this->post(self::RESOLVE, [
            'review_id' => $review, 'resolution_code' => 'no_extra_funds', 'reference' => 'SK-3',
            'latest_notification_id' => '0',
        ]));
    }

    public function testRecordCaptureRoute(): void
    {
        $fx = $this->attempt();
        $this->cancel($fx);

        $body = $this->ok($this->post(self::RECORD_CAPTURE, [
            'attempt_id' => $fx['id'], 'amount_vnd' => '75000', 'reference' => 'SK-4', 'paid_at' => $this->past(),
        ]));

        $refund = $this->refund($body['refund_id']);
        $this->assertSame([$fx['id'], 'requested', 75000, $this->adminId()], [(int) $refund['transaction_id'],
            $refund['status'], (int) $refund['amount_vnd'], (int) $refund['requested_by']]);
    }

    public function testRefundLifecycleRoutes(): void
    {
        $late = $this->lateCapture();
        $this->ok($this->post(self::CANCEL, ['refund_id' => $late['refund'], 'version' => '1', 'reason' => 'tạo lại']));
        $this->assertSame('cancelled', $this->refund($late['refund'])['status']);

        $request = ['attempt_id' => $late['id'], 'reason' => 'hoàn tiền', 'expected_amount_vnd' => '75000'];
        // Số người vận hành đã xác nhận không còn đúng: không ghi.
        $this->assertError(409, 'stale_version', $this->post(self::REQUEST, ['expected_amount_vnd' => '50000'] + $request));
        $id = $this->ok($this->post(self::REQUEST, $request))['refund_id'];
        $this->ok($this->post(self::APPROVE, ['refund_id' => $id, 'version' => '1']));
        $this->ok($this->post(self::PROCESSING, ['refund_id' => $id, 'version' => '2']));
        $this->ok($this->post(self::RESULT, ['refund_id' => $id, 'version' => '3', 'outcome' => 'unknown',
            'provider_refund_id' => '', 'evidence_reference' => '', 'refunded_at' => '']));
        $this->assertSame('unknown', $this->refund($id)['status']);

        $success = ['refund_id' => $id, 'version' => '4', 'outcome' => 'succeeded', 'provider_refund_id' => 'FT-9',
            'evidence_reference' => 'sao kê 12', 'refunded_at' => $this->past()];
        $this->ok($this->post(self::RESULT, $success));
        // Gửi lại đúng kết quả đã ghi: 200, không đổi version.
        $this->ok($this->post(self::RESULT, $success));

        $refund = $this->refund($id);
        $this->assertSame(['succeeded', 5, 'FT-9', 'sao kê 12'], [$refund['status'], (int) $refund['version'],
            $refund['provider_refund_id'], $refund['evidence_reference']]);
        $this->assertSame('resolved', $this->review($late['review'])['status']);
    }

    public function testRecordResultFailedNeedsOnlyEvidence(): void
    {
        $late = $this->lateCapture();
        $this->ok($this->post(self::APPROVE, ['refund_id' => $late['refund'], 'version' => '1']));
        $this->ok($this->post(self::PROCESSING, ['refund_id' => $late['refund'], 'version' => '2']));

        $this->ok($this->post(self::RESULT, ['refund_id' => $late['refund'], 'version' => '3', 'outcome' => 'failed',
            'transferred_vnd' => '0', 'evidence_reference' => 'ngân hàng trả lại']));

        $this->assertSame('failed', $this->refund($late['refund'])['status']);
        $this->assertCount(1, $this->refundsOf($late['id']));
    }

    /** Số đã chuyển đi kèm kết quả khác "thất bại" là mâu thuẫn: không được lặng lẽ bỏ rồi ghi hoàn đủ. */
    public function testTransferredAmountContradictingSuccessRejected(): void
    {
        $late = $this->lateCapture();
        $this->ok($this->post(self::APPROVE, ['refund_id' => $late['refund'], 'version' => '1']));
        $this->ok($this->post(self::PROCESSING, ['refund_id' => $late['refund'], 'version' => '2']));
        $form = ['refund_id' => $late['refund'], 'version' => '3', 'outcome' => 'succeeded', 'provider_refund_id' => 'P-4',
            'evidence_reference' => 'sao kê', 'refunded_at' => $this->past()];

        $this->assertError(400, 'invalid_input', $this->post(self::RESULT, ['transferred_vnd' => '40000'] + $form));
        $this->assertError(400, 'invalid_request', $this->post(self::RESULT, ['transferred_vnd' => 'abc'] + $form));

        $this->assertSame('processing', $this->refund($late['refund'])['status']);
        $this->assertCount(1, $this->refundsOf($late['id']));
        $this->ok($this->post(self::RESULT, ['transferred_vnd' => '0'] + $form));
    }

    public function testOtherAdminCannotRecordFailure(): void
    {
        $late = $this->lateCapture();
        $this->ok($this->post(self::APPROVE, ['refund_id' => $late['refund'], 'version' => '1']));
        $this->ok($this->post(self::PROCESSING, ['refund_id' => $late['refund'], 'version' => '2']));
        $other = $this->account('admin');

        $this->assertError(409, 'not_executor', $this->post(self::RESULT, ['refund_id' => $late['refund'], 'version' => '3',
            'outcome' => 'failed', 'transferred_vnd' => '0', 'evidence_reference' => 'x'], $other, $other['token']));

        $this->assertSame('processing', $this->refund($late['refund'])['status']);
    }

    public function testRecordResultFailedWithTransferredAmount(): void
    {
        $late = $this->lateCapture();
        $this->ok($this->post(self::APPROVE, ['refund_id' => $late['refund'], 'version' => '1']));
        $this->ok($this->post(self::PROCESSING, ['refund_id' => $late['refund'], 'version' => '2']));

        $this->ok($this->post(self::RESULT, ['refund_id' => $late['refund'], 'version' => '3', 'outcome' => 'failed',
            'transferred_vnd' => '40000', 'provider_refund_id' => 'PART-2', 'evidence_reference' => 'chuyển thiếu',
            'refunded_at' => $this->past()]));

        $this->assertSame([['failed', 75000], ['succeeded', 40000]], array_map(
            static fn (array $row): array => [$row['status'], (int) $row['amount_vnd']],
            $this->refundsOf($late['id'])
        ));
    }

    public function testRecordExternalRoute(): void
    {
        $late = $this->lateCapture();
        $form = ['attempt_id' => $late['id'], 'amount_vnd' => '25000', 'provider_refund_id' => 'EXT-1',
            'evidence_reference' => 'biên nhận', 'refunded_at' => $this->past()];

        $id = $this->ok($this->post(self::EXTERNAL, $form))['refund_id'];

        // Gửi lại, ghi giờ UTC bằng `+00:00`: cùng một khoản.
        $again = ['refunded_at' => substr($form['refunded_at'], 0, -1) . '+00:00'] + $form;
        $this->assertSame($id, $this->ok($this->post(self::EXTERNAL, $again))['refund_id']);
        $this->assertSame(['succeeded', 25000], [$this->refund($id)['status'], (int) $this->refund($id)['amount_vnd']]);
    }

    public function testBusinessRefusalsMapToStatusCodes(): void
    {
        $late = $this->lateCapture();
        $winning = $this->confirmed();
        $pending = $this->attempt();
        $refund = $late['refund'];

        $this->assertError(404, 'attempt_not_found', $this->post(self::REQUEUE, ['attempt_id' => '999999999']));
        $this->assertError(404, 'review_not_found', $this->post(self::INVESTIGATE, ['review_id' => '999999999']));
        $this->assertError(404, 'not_found', $this->post(self::APPROVE, ['refund_id' => '999999999', 'version' => '1']));
        $want = ['reason' => 'x', 'expected_amount_vnd' => '75000'];
        $this->assertError(404, 'not_found', $this->post(self::REQUEST, ['attempt_id' => '999999999'] + $want));
        $this->assertError(409, 'action_not_allowed', $this->post(self::REQUEUE, ['attempt_id' => $late['id']]));
        $this->assertError(409, 'active_refund_exists', $this->post(self::REQUEST, ['attempt_id' => $late['id']] + $want));
        $this->assertError(409, 'winning_payment', $this->post(self::REQUEST, ['attempt_id' => $winning['id']] + $want));
        $this->assertError(409, 'not_captured', $this->post(self::REQUEST, ['attempt_id' => $pending['id']] + $want));
        $this->assertError(409, 'stale_version', $this->post(self::APPROVE, ['refund_id' => $refund, 'version' => '9']));
        $this->assertError(409, 'invalid_state', $this->post(self::PROCESSING, ['refund_id' => $refund, 'version' => '1']));
        $external = ['attempt_id' => $late['id'], 'amount_vnd' => '75001', 'provider_refund_id' => 'EXT-2',
            'evidence_reference' => 'biên nhận', 'refunded_at' => $this->past()];
        $this->assertError(409, 'over_limit', $this->post(self::EXTERNAL, $external));
        $this->ok($this->post(self::EXTERNAL, ['amount_vnd' => '1000'] + $external));
        $this->assertError(409, 'duplicate_refund_id', $this->post(self::EXTERNAL, ['amount_vnd' => '2000'] + $external));
        $this->assertError(400, 'evidence_required', $this->post(self::EXTERNAL,
            ['provider_refund_id' => '', 'amount_vnd' => '1000'] + $external));
        $this->assertError(400, 'invalid_input', $this->post(self::RECORD_CAPTURE, [
            'attempt_id' => $late['id'], 'amount_vnd' => '75000', 'reference' => 'SK',
            'paid_at' => gmdate('Y-m-d\TH:i:s\Z', time() + 3600),
        ]));

        $busy = $this->suspect();
        $this->pdo->prepare("UPDATE payment_transactions SET reconcile_locked_by = 'worker',
            reconcile_locked_until = DATE_ADD(UTC_TIMESTAMP(6), INTERVAL 60 SECOND) WHERE id = ?")->execute([$busy['id']]);
        $this->assertError(409, 'busy', $this->post(self::REQUEUE, ['attempt_id' => $busy['id']]));
    }

    #[DataProvider('malformedRequests')]
    public function testMalformedInputRejected(string $path, array $form): void
    {
        $this->assertError(400, 'invalid_request', $this->post($path, $form));
    }

    public static function malformedRequests(): array
    {
        $capture = ['attempt_id' => '1', 'amount_vnd' => '75000', 'reference' => 'SK', 'paid_at' => '2026-01-01T00:00:00Z'];
        $result = ['refund_id' => '1', 'version' => '1', 'outcome' => 'failed', 'evidence_reference' => 'x'];

        return [
            'thiếu lượt' => [self::REQUEUE, []],
            'lượt dạng mảng' => [self::REQUEUE, ['attempt_id' => ['1']]],
            'thiếu mã tham chiếu' => [self::DISMISS, ['attempt_id' => '1']],
            'review 0' => [self::INVESTIGATE, ['review_id' => '0']],
            'thiếu thông báo đã xem' => [self::RESOLVE,
                ['review_id' => '1', 'resolution_code' => 'no_extra_funds', 'reference' => 'SK']],
            'thông báo âm' => [self::RESOLVE, ['review_id' => '1', 'resolution_code' => 'no_extra_funds',
                'reference' => 'SK', 'latest_notification_id' => '-1']],
            'số tiền lẻ' => [self::RECORD_CAPTURE, ['amount_vnd' => '75000.5'] + $capture],
            'giờ không có Z' => [self::RECORD_CAPTURE, ['paid_at' => '2026-01-01 00:00:00'] + $capture],
            'giờ lệch múi' => [self::RECORD_CAPTURE, ['paid_at' => '2026-01-01T07:00:00+07:00'] + $capture],
            'giờ có xuống dòng' => [self::RECORD_CAPTURE, ['paid_at' => "2026-01-01T00:00:00Z\n"] + $capture],
            'thiếu giờ hoàn ngoài' => [self::EXTERNAL, ['attempt_id' => '1', 'amount_vnd' => '1',
                'provider_refund_id' => 'x', 'evidence_reference' => 'x']],
            'mã kết luận rỗng' => [self::RESOLVE, ['review_id' => '1', 'resolution_code' => '', 'reference' => 'SK',
                'latest_notification_id' => '0']],
            'mã kết luận lạ' => [self::RESOLVE, ['review_id' => '1', 'resolution_code' => 'refunded', 'reference' => 'SK',
                'latest_notification_id' => '0']],
            'giờ hoàn sai dạng' => [self::RESULT, ['refunded_at' => 'hôm qua'] + $result],
            'chứng từ dạng mảng' => [self::RESULT, ['evidence_reference' => ['x']] + $result],
            'thiếu version' => [self::APPROVE, ['refund_id' => '1']],
            'thất bại thiếu số đã chuyển' => [self::RESULT, $result],
            'số đã chuyển âm' => [self::RESULT, ['transferred_vnd' => '-1'] + $result],
            'thiếu số đã xem' => [self::REQUEST, ['attempt_id' => '1', 'reason' => 'x']],
            'thiếu lý do hủy' => [self::CANCEL, ['refund_id' => '1', 'version' => '1']],
        ];
    }

    public function testControlCharactersAndOverlongReferenceRejected(): void
    {
        $late = $this->lateCapture();
        $closed = $this->attempt();
        $this->cancel($closed);
        $capture = ['attempt_id' => $closed['id'], 'amount_vnd' => '75000', 'paid_at' => $this->past()];
        $external = ['attempt_id' => $late['id'], 'amount_vnd' => '1000', 'provider_refund_id' => 'EXT-3',
            'evidence_reference' => 'biên nhận', 'refunded_at' => $this->past()];

        foreach (["a\nb", "a\0b", "SK\n", "\tSK", "SK\0", "SK\u{2028}", "a\u{2029}b", str_repeat('a', 129), "\xff", '   ']
            as $reference) {
            $this->assertError(400, 'invalid_input', $this->post(self::RECORD_CAPTURE, ['reference' => $reference] + $capture));
            $this->assertError(400, 'invalid_input', $this->post(self::DISMISS,
                ['attempt_id' => $closed['id'], 'reference' => $reference]));
        }
        $this->assertError(400, 'invalid_input', $this->post(self::REQUEST,
            ['attempt_id' => $late['id'], 'reason' => str_repeat('a', 256), 'expected_amount_vnd' => '75000']));
        $this->assertError(400, 'invalid_input', $this->post(self::CANCEL,
            ['refund_id' => $late['refund'], 'version' => '1', 'reason' => "x\ty"]));
        $this->assertError(400, 'evidence_required', $this->post(self::EXTERNAL,
            ['evidence_reference' => str_repeat('a', 256)] + $external));
        $this->assertError(400, 'evidence_required', $this->post(self::EXTERNAL,
            ['provider_refund_id' => str_repeat('a', 65)] + $external));

        $this->assertCount(1, $this->refundsOf($late['id']));
        $this->assertSame([], $this->refundsOf($closed['id']));
        $this->assertSame('requested', $this->refund($late['refund'])['status']);
    }

    public function testActorTakenFromSessionNotBody(): void
    {
        $late = $this->lateCapture();
        $other = $this->account('admin');

        $this->ok($this->post(self::APPROVE, [
            'refund_id' => $late['refund'], 'version' => '1', 'user_id' => $other['userId'],
            'actor_user_id' => $other['userId'], 'actor_kind' => 'system', 'approved_by' => $other['userId'],
        ]));

        $this->assertSame($this->adminId(), (int) $this->refund($late['refund'])['approved_by']);
        $audit = $this->one("SELECT actor_kind, actor_user_id, request_id FROM audit_logs
            WHERE entity_type = 'refund' AND action = 'refund.approved' AND entity_id = ?", $late['refund']);
        $this->assertSame(['staff', $this->adminId()], [$audit['actor_kind'], (int) $audit['actor_user_id']]);
        $this->assertMatchesRegularExpression('/\A[0-9a-f]{32}\z/', (string) $audit['request_id']);
    }

    public function testMissingCsrfRejected(): void
    {
        $late = $this->lateCapture();
        $form = ['refund_id' => (string) $late['refund'], 'version' => '1'];
        foreach (self::ROUTES as $path) {
            foreach ([null, 'sai'] as $token) {
                $this->assertError(403, 'invalid_csrf', $this->post($path, $form, token: $token));
            }
        }
        $this->assertSame('requested', $this->refund($late['refund'])['status']);
    }

    public function testStaffCannotApproveOrRecord(): void
    {
        $late = $this->lateCapture();
        $form = ['refund_id' => (string) $late['refund'], 'version' => '1'];
        $staff = $this->account('staff');
        $customer = $this->account('customer');
        foreach (self::ROUTES as $path) {
            foreach ([$staff, $customer] as $account) {
                $this->assertError(403, 'forbidden', $this->post($path, $form, $account, $account['token']));
            }
            $this->assertError(401, 'unauthenticated', $this->dispatch(Request::forTest('POST', $path, post: $form)));
        }
        $this->assertSame('requested', $this->refund($late['refund'])['status']);
    }

    #[DataProvider('commitFailures')]
    public function testUnconfirmedCommitReports503(string $path): void
    {
        $late = $this->lateCapture();
        $form = $path === self::APPROVE
            ? ['refund_id' => (string) $late['refund'], 'version' => '1']
            : ['review_id' => (string) $late['review']];
        $this->adminId();
        $pdo = $this->faultPdo();
        $pdo->failNextCommit('commit_then_throw');

        $response = $this->post($path, $form, pdo: $pdo);

        $this->assertError(503, 'commit_unknown', $response);
    }

    public static function commitFailures(): array
    {
        return ['sổ hoàn tiền' => [self::APPROVE], 'đối soát tay' => [self::INVESTIGATE]];
    }

    /** Lỗi bảng phiên, kể cả sau khi đã ghi tiền, vẫn là JSON báo chưa rõ kết quả. */
    #[DataProvider('sessionFaults')]
    public function testSessionStorageFailureStaysJson(string $fault, string $status): void
    {
        $late = $this->lateCapture();
        $this->adminId();
        $pdo = new RoleGuardFailingPdo(sprintf('mysql:host=%s;port=%s;dbname=cinema_booking_test;charset=utf8mb4',
            getenv('CINEMA_DB_HOST'), getenv('CINEMA_DB_PORT')), $fault);
        $log = (string) tempnam(sys_get_temp_dir(), 'money-');
        $previous = ini_set('error_log', $log);
        try {
            $response = $this->post(self::APPROVE, ['refund_id' => $late['refund'], 'version' => '1'], pdo: $pdo);
        } finally {
            ini_set('error_log', (string) $previous);
            unlink($log);
        }

        $this->assertError(503, 'commit_unknown', $response);
        $this->assertSame($status, $this->refund($late['refund'])['status']);
    }

    public static function sessionFaults(): array
    {
        return [
            'đọc phiên' => [RoleGuardFailingPdo::SESSION_STORE, 'requested'],
            'tra quyền' => [RoleGuardFailingPdo::ROLE_LOOKUP, 'requested'],
            'lưu phiên sau khi ghi' => [RoleGuardFailingPdo::SESSION_SAVE, 'approved'],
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

    /** @return array<string,mixed> lượt chưa thu đang chờ người */
    private function suspect(): array
    {
        $fx = $this->attempt();
        $this->notify($fx, 'suspect', 75000, VerifiedNotification::SUSPECT);

        return $fx;
    }

    /** Lượt của kênh mà cổng đang bật không hỏi được. @return array<string,mixed> */
    private function otherChannel(): array
    {
        $fx = $this->attempt();
        $this->pdo->prepare("UPDATE payment_transactions SET merchant_account_code = 'OLD', next_reconcile_at = NULL
            WHERE id = ?")->execute([$fx['id']]);

        return $fx;
    }

    private function reviewOf(array $fx): int
    {
        return (int) $this->one('SELECT id FROM payment_reviews WHERE transaction_id = ?', $fx['id'])['id'];
    }

    private function latestNotification(array $fx): string
    {
        return (string) $this->one('SELECT MAX(id) AS id FROM payment_notifications WHERE transaction_id = ?', $fx['id'])['id'];
    }

    private function past(): string
    {
        return gmdate('Y-m-d\TH:i:s\Z', time() - 60);
    }

    private function adminId(): int
    {
        return ($this->admin ??= $this->account('admin'))['userId'];
    }

    /** @return array{cookie:string,token:string,visitorId:int,userId:int} */
    private function account(string $role): array
    {
        $id = $this->seedUserFixture('m7-action-' . bin2hex(random_bytes(8)) . '@example.com', roleCode: $role);
        $this->trackUserId($id);
        $session = $this->loginCookie($id, $this->pdo);
        $this->trackSessionId($session['visitorId']);

        return $session + ['userId' => $id];
    }

    /**
     * @param array<string,mixed> $form
     * @param array{cookie:string,token:string}|null $account
     * @param string|false|null $token false = token của tài khoản; null = không gửi header
     */
    private function post(
        string $path,
        array $form,
        ?array $account = null,
        string|false|null $token = false,
        ?PDO $pdo = null
    ): Response {
        $account ??= $this->admin ??= $this->account('admin');
        $token = $token === false ? $account['token'] : $token;
        $form = array_map(static fn (mixed $value): mixed => is_int($value) ? (string) $value : $value, $form);

        return $this->dispatch(Request::forTest(
            'POST',
            $path,
            post: $form,
            server: $token === null ? [] : ['HTTP_X_CSRF_TOKEN' => $token],
            cookies: ['cinema_session' => $account['cookie']]
        ), $pdo);
    }

    private function dispatch(Request $request, ?PDO $pdo = null): Response
    {
        return $this->withLegacyEnv([
            'CINEMA_APP_ENV' => 'test',
            'CINEMA_APP_KEYS' => 'k1:' . base64_encode(str_repeat('a', 32)),
            'CINEMA_PAYMENT_PROVIDERS' => 'fake',
            'CINEMA_PAYMENT_FAKE_SECRET' => 'refund-secret',
        ], fn (): Response => $this->dispatchLegacy($request, $pdo ?? $this->pdo));
    }

    private function ok(Response $response): array
    {
        $this->assertSame(200, $response->getStatus(), $response->getBody());
        $this->assertSame('no-store', $response->getHeaders()['Cache-Control'] ?? null);
        $body = json_decode($response->getBody(), true, 512, JSON_THROW_ON_ERROR);
        $this->assertTrue($body['ok']);

        return $body;
    }

    private function assertError(int $status, string $error, Response $response): void
    {
        $this->assertSame($status, $response->getStatus(), $response->getBody());
        $this->assertSame(['ok' => false, 'error' => $error], json_decode($response->getBody(), true));
        $this->assertSame('no-store', $response->getHeaders()['Cache-Control'] ?? null);
    }
}
