<?php

declare(strict_types=1);

namespace App\Tests\Integration\Admin;

use App\Tests\Support\TestRequest as Request;
use DOMDocument;
use DOMXPath;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Trang `GET /admin/rooms` (khung HTML + JS) và liên kết với form tạo suất, qua route thật trên DB verify. */
final class AdminRoomPageTest extends TestCase
{
    use AdminRoomFixtureTrait;

    private const PATH = '/admin/rooms';

    protected function setUp(): void
    {
        $this->roomFixtureSetUp();
    }

    protected function tearDown(): void
    {
        $this->roomFixtureTearDown('AdminRoomPageTest');
    }

    public function testGuestIsRedirectedAndCustomerGets403(): void
    {
        $guest = $this->dispatch($this->get(self::PATH, [], null));
        $this->assertSame(302, $guest->getStatus());
        $this->assertSame('/login', $guest->getHeaders()['Location'] ?? null);
        $this->assertSame('no-store', $guest->getHeaders()['Cache-Control'] ?? null);

        $customer = $this->dispatch($this->get(self::PATH, [], $this->authenticatedFixture('customer')));
        $this->assertSame(403, $customer->getStatus());
        $this->assertStringNotContainsString('admin-rooms.js', $customer->getBody());
        $this->assertStringNotContainsString('href="/admin/rooms"', $customer->getBody());
    }

    public function testAdminGetsShellWithActiveCinemasCsrfAndNoRoomData(): void
    {
        $activeCinema = $this->insertCinema();
        $inactiveCinema = $this->insertCinema(false);
        $roomId = $this->insertRoomRow($activeCinema, ['name' => 'Tên phòng fixture ẩn']);
        $code = (string) $this->roomRow($roomId)['code'];
        $auth = $this->authenticatedFixture('admin');
        $before = $this->businessRows();

        $response = $this->dispatch($this->get(self::PATH, [], $auth));

        $this->assertSame(200, $response->getStatus());
        $this->assertSame('no-store', $response->getHeaders()['Cache-Control'] ?? null);
        $this->assertSame($before, $this->businessRows(), 'Trang không ghi dữ liệu nghiệp vụ.');
        $html = $response->getBody();
        $this->assertStringNotContainsString($code, $html, 'Khung không chứa dữ liệu phòng; JS tải qua API.');
        $this->assertStringNotContainsString('Tên phòng fixture ẩn', $html);

        $xpath = $this->xpath($html);
        $root = $xpath->query('//*[@id="admin-rooms"]')->item(0);
        $this->assertNotNull($root);
        $this->assertSame('1', $root->getAttribute('data-page'));
        $this->assertSame($auth['token'], $root->getAttribute('data-csrf-token'));
        $this->assertSame('X-CSRF-Token', $root->getAttribute('data-csrf-header'));
        foreach ([
            'data-list-api' => '/api/admin/rooms',
            'data-detail-api' => '/api/admin/rooms/detail',
            'data-create-api' => '/api/admin/rooms',
            'data-update-api' => '/api/admin/rooms/update',
        ] as $attribute => $value) {
            $this->assertSame($value, $root->getAttribute($attribute), $attribute);
        }
        $this->assertSame(1, $xpath->query('//script[@src="/assets/js/admin-rooms.js"]')->length);
        foreach (['/admin/movies', '/admin/rooms', '/admin/showtimes'] as $href) {
            $this->assertSame(1, $xpath->query('//nav//a[@href="' . $href . '"]')->length, $href);
        }

        $names = [];
        foreach ($xpath->query('//form[@id="admin-room-form"]//*[@name]') as $node) {
            $names[] = $node->getAttribute('name');
        }
        sort($names);
        $this->assertSame(['cinema_id', 'code', 'col_count', 'name', 'row_count'], $names);
        $this->assertSame('26', $xpath->query('//input[@name="row_count"]')->item(0)->getAttribute('max'));
        $this->assertSame('30', $xpath->query('//input[@name="col_count"]')->item(0)->getAttribute('max'));

        $options = [];
        foreach ($xpath->query('//select[@name="cinema_id"]/option') as $option) {
            $options[] = $option->getAttribute('value');
        }
        $this->assertContains((string) $activeCinema, $options, 'Rạp đang hoạt động có trong dropdown.');
        $this->assertNotContains((string) $inactiveCinema, $options, 'Rạp ngừng hoạt động không có trong dropdown.');
        $this->assertSame('', $options[0], 'Lựa chọn đầu là placeholder rỗng.');
    }

    public function testSeatMapToolbarAndApiAttributes(): void
    {
        $xpath = $this->xpath($this->dispatch($this->get(self::PATH, [], $this->authenticatedFixture('admin')))->getBody());

        $root = $xpath->query('//*[@id="admin-rooms"]')->item(0);
        $this->assertNotNull($root);
        $this->assertSame('/api/admin/rooms/seats', $root->getAttribute('data-seat-map-api'));
        $this->assertSame('/api/admin/rooms/seats/update', $root->getAttribute('data-seat-update-api'));

        foreach (['admin-room-seatmap-open', 'admin-room-seatmap', 'rm-seat-type', 'admin-room-seat-set-type',
            'admin-room-seat-deactivate', 'admin-room-seat-activate', 'admin-room-seat-clear'] as $id) {
            $this->assertSame(1, $xpath->query('//*[@id="' . $id . '"]')->length, "#{$id} có đúng một lần.");
            $this->assertSame(0, $xpath->query('//form[@id="admin-room-form"]//*[@id="' . $id . '"]')->length, "#{$id} nằm ngoài #admin-room-form.");
        }
        $this->assertSame('Xem sơ đồ ghế', trim($xpath->query('//*[@id="admin-room-seatmap-open"]')->item(0)->textContent));
        $this->assertTrue($xpath->query('//*[@id="admin-room-seatmap"]')->item(0)->hasAttribute('hidden'), 'Sơ đồ ẩn tới khi bấm nút.');
        $this->assertFalse($xpath->query('//*[@id="rm-seat-type"]')->item(0)->hasAttribute('name'), 'Select loại ghế không phải trường form.');
        $this->assertStringContainsString(
            'chỉ áp dụng cho các suất publish sau',
            $xpath->query('//*[@id="admin-room-seatmap"]')->item(0)->textContent
        );
    }

    public function testHiddenTogglesDoNotCarryBootstrapDisplayUtilities(): void
    {
        $xpath = $this->xpath($this->dispatch($this->get(self::PATH, [], $this->authenticatedFixture('admin')))->getBody());

        $hidden = $xpath->query('//*[@hidden]');
        $this->assertGreaterThan(5, $hidden->length);
        foreach ($hidden as $node) {
            $this->assertDoesNotMatchRegularExpression(
                '/(?:^|\s)d-(?:sm-|md-|lg-|xl-|xxl-)?(?:flex|block|inline|inline-block|grid|table)(?:\s|$)/',
                $node->getAttribute('class'),
                'Phần tử #' . $node->getAttribute('id') . ' có hidden cùng utility display !important.'
            );
        }
    }

    /** @param array<string,mixed> $query */
    #[DataProvider('invalidPageProvider')]
    public function testInvalidPageReturns404(array $query): void
    {
        $response = $this->dispatch($this->get(self::PATH, $query, $this->authenticatedFixture('admin')));

        $this->assertSame(404, $response->getStatus());
        $this->assertStringNotContainsString('admin-rooms.js', $response->getBody());
    }

    /** @return array<string,array{array<string,mixed>}> */
    public static function invalidPageProvider(): array
    {
        return [
            'zero' => [['page' => '0']],
            'leading zero' => [['page' => '01']],
            'letters' => [['page' => 'x']],
            'array' => [['page' => ['1']]],
            'above safe integer' => [['page' => '9007199254740992']],
        ];
    }

    public function testRoomCreatedViaApiAppearsInShowtimeCreateDropdown(): void
    {
        $cinemaId = $this->insertCinema();
        // Form tạo suất chỉ hiện dropdown khi có ít nhất một phim đã công bố.
        $this->insertMovie(['status' => 'published']);
        $auth = $this->authenticatedFixture('admin');
        $code = 'DD-' . strtoupper(bin2hex(random_bytes(3)));

        $created = $this->dispatch($this->post('/api/admin/rooms', $this->createPayload($cinemaId, ['code' => $code]), $auth));
        $this->assertSame(201, $created->getStatus(), $created->getBody());
        $roomId = $this->jsonBody($created)['room_id'];

        $page = $this->dispatch($this->get('/admin/showtimes/create', [], $auth));
        $this->assertSame(200, $page->getStatus());
        $option = $this->xpath($page->getBody())->query('//select[@name="room_id"]/option[@value="' . $roomId . '"]');
        $this->assertSame(1, $option->length, 'Phòng mới (active, rạp active) có trong dropdown tạo suất.');
        $this->assertStringContainsString($code, $option->item(0)->textContent);
    }

    public function testPublicPagesDoNotLinkToRoomAdmin(): void
    {
        $home = $this->dispatch(Request::forTest('GET', '/'));

        $this->assertSame(200, $home->getStatus());
        $this->assertStringNotContainsString('/admin/rooms', $home->getBody());
    }

    public function testScriptNeverWritesHtmlStrings(): void
    {
        $source = (string) file_get_contents(dirname(__DIR__, 3) . '/public/assets/js/admin-rooms.js');

        foreach (['innerHTML', 'outerHTML', 'insertAdjacentHTML', 'document.write', 'eval(', 'new Function'] as $sink) {
            $this->assertStringNotContainsString($sink, $source, "admin-rooms.js không được dùng {$sink}.");
        }
    }

    private function xpath(string $html): DOMXPath
    {
        $document = new DOMDocument();
        $previous = libxml_use_internal_errors(true);
        $document->loadHTML('<?xml encoding="UTF-8">' . $html);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
        return new DOMXPath($document);
    }
}
