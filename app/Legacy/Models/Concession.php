<?php

declare(strict_types=1);

namespace App\Legacy\Models;

use App\Core\Model;

/** Danh mục đồ ăn/nước; giá chốt tại thời điểm đặt do service khóa dưới transaction. */
final class Concession extends Model
{
    /** @return list<array{id:int,sku:string,name:string,priceVnd:int,imagePath:?string}> */
    public function findActiveOrdered(): array
    {
        $rows = $this->fetchAll(
            'SELECT id, sku, name, price_vnd, image_path FROM concessions WHERE is_active = 1 ORDER BY name ASC'
        );
        return array_map(static fn (array $row): array => [
            'id' => (int) $row['id'],
            'sku' => (string) $row['sku'],
            'name' => (string) $row['name'],
            'priceVnd' => (int) $row['price_vnd'],
            'imagePath' => $row['image_path'] === null ? null : (string) $row['image_path'],
        ], $rows);
    }

    /**
     * Khóa FOR SHARE để giá không đổi trong lúc service tính tổng; không lọc is_active
     * (caller tự phân biệt id thiếu/ngừng bán để trả lỗi đúng field).
     *
     * @param list<int> $ids
     * @return list<array{id:int,sku:string,name:string,priceVnd:int,isActive:bool}>
     */
    public function lockByIds(array $ids): array
    {
        if ($ids === []) {
            return [];
        }
        $placeholders = implode(', ', array_fill(0, count($ids), '?'));
        $rows = $this->fetchAll(
            "SELECT id, sku, name, price_vnd, is_active FROM concessions WHERE id IN ({$placeholders}) FOR SHARE",
            $ids
        );
        return array_map(static fn (array $row): array => [
            'id' => (int) $row['id'],
            'sku' => (string) $row['sku'],
            'name' => (string) $row['name'],
            'priceVnd' => (int) $row['price_vnd'],
            'isActive' => (bool) $row['is_active'],
        ], $rows);
    }
}
