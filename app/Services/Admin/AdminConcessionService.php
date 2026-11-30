<?php

declare(strict_types=1);

namespace App\Services\Admin;

use App\Database\OwnedTransaction;
use Illuminate\Database\Connection;
use Illuminate\Database\UniqueConstraintViolationException;

/**
 * Bắp nước của quản trị (M7 D15): liệt kê, tạo, sửa tên, giá, bật/tắt. SKU bất biến, không ảnh, không xóa.
 * Đơn đã đặt giữ bản chụp tên và giá ở `booking_concessions` nên sửa không đổi đơn cũ.
 */
final class AdminConcessionService
{
    use OwnsCatalogTransaction;

    public const MAX_PRICE_VND = 10_000_000;
    private const MAX_NAME_LENGTH = 150;
    private const SKU_PATTERN = '/\A[A-Za-z0-9][A-Za-z0-9_-]{0,63}\z/D';
    /** Token mới luôn lớn hơn token cũ kể cả khi đồng hồ DB lùi; NULL cũ thì lấy giờ DB. Cùng công thức phim, phòng. */
    private const NEXT_UPDATED_AT = 'COALESCE(GREATEST(UTC_TIMESTAMP(6), updated_at + INTERVAL 1 MICROSECOND), UTC_TIMESTAMP(6))';

    public function __construct(private readonly Connection $connection)
    {
    }

    /** @return array{items:list<array<string,mixed>>,has_more:bool} hàng DB thô gồm cả dòng đã ngừng, mới trước */
    public function list(int $page, int $perPage): array
    {
        $rows = OwnedTransaction::read(fn (): array => $this->connection->table('concessions')->orderByDesc('id')
            ->offset(($page - 1) * $perPage)->limit($perPage + 1)
            ->get(['id', 'sku', 'name', 'price_vnd', 'is_active', 'updated_at'])
            ->map(static fn (object $row): array => (array) $row)->all());

        return ['items' => array_slice($rows, 0, $perPage), 'has_more' => count($rows) > $perPage];
    }

    /** @return int id dòng mới, đang bán @throws AdminCatalogException */
    public function create(string $sku, string $name, int $priceVnd): int
    {
        if (preg_match(self::SKU_PATTERN, $sku) !== 1) {
            throw AdminCatalogException::of(AdminCatalogException::INVALID_SKU);
        }
        $this->assertNameAndPrice($name, $priceVnd);

        return $this->write(function () use ($sku, $name, $priceVnd): int {
            $now = $this->connection->raw('UTC_TIMESTAMP(6)');
            try {
                // Trùng do UQ thật quyết định, không SELECT kiểm trước.
                return (int) $this->connection->table('concessions')->insertGetId(['sku' => $sku, 'name' => $name,
                    'price_vnd' => $priceVnd, 'is_active' => 1, 'created_at' => $now, 'updated_at' => $now]);
            } catch (UniqueConstraintViolationException) {
                throw AdminCatalogException::of(AdminCatalogException::DUPLICATE_SKU);
            }
        });
    }

    /**
     * @param ?string $expectedUpdatedAt `updated_at` người sửa đã thấy (`Y-m-d H:i:s.uuuuuu`), null nếu dòng chưa có
     * @return bool false khi không có gì đổi (token giữ nguyên)
     * @throws AdminCatalogException
     */
    public function update(int $id, string $name, int $priceVnd, bool $active, ?string $expectedUpdatedAt): bool
    {
        $this->assertNameAndPrice($name, $priceVnd);

        return $this->write(function () use ($id, $name, $priceVnd, $active, $expectedUpdatedAt): int {
            $row = $this->connection->table('concessions')->where('id', $id)->lockForUpdate()
                ->first(['name', 'price_vnd', 'is_active', 'updated_at']);
            if ($row === null) {
                throw AdminCatalogException::of(AdminCatalogException::CONCESSION_NOT_FOUND);
            }
            if ($row->updated_at !== $expectedUpdatedAt) {
                throw AdminCatalogException::of(AdminCatalogException::STALE);
            }
            if ($row->name === $name && (int) $row->price_vnd === $priceVnd && (bool) $row->is_active === $active) {
                return 0;
            }
            $this->connection->table('concessions')->where('id', $id)->update([
                'name' => $name, 'price_vnd' => $priceVnd, 'is_active' => $active ? 1 : 0,
                'updated_at' => $this->connection->raw(self::NEXT_UPDATED_AT),
            ]);

            return 1;
        }) === 1;
    }

    private function assertNameAndPrice(string $name, int $priceVnd): void
    {
        if (!mb_check_encoding($name, 'UTF-8') || $name === '' || $name !== trim($name)
            || mb_strlen($name, 'UTF-8') > self::MAX_NAME_LENGTH
            || preg_match('/[\p{C}\p{Zl}\p{Zp}]/u', $name) !== 0) {
            throw AdminCatalogException::of(AdminCatalogException::INVALID_NAME);
        }
        if ($priceVnd < 0 || $priceVnd > self::MAX_PRICE_VND) {
            throw AdminCatalogException::of(AdminCatalogException::INVALID_PRICE);
        }
    }
}
