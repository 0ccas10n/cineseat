<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use InvalidArgumentException;

/** `?entity_type=&entity_id=&page=&per_page=` của nhật ký; trường rỗng hoặc vắng là không lọc. */
final class AuditLogListRequest extends AdminFormRequest
{
    protected bool $noStore = true;

    protected function parse(): array
    {
        $query = $this->query->all();
        $type = $query['entity_type'] ?? '';
        if (!is_string($type) || ($type !== '' && preg_match('/\A[a-z][a-z0-9_]{0,63}\z/D', $type) !== 1)) {
            throw new InvalidArgumentException('entity_type is not an audit entity type.');
        }
        $id = ($query['entity_id'] ?? '') === '' ? null : $this->queryPositiveInt('entity_id');
        if ($id !== null && $type === '') {
            throw new InvalidArgumentException('entity_id needs entity_type.');
        }

        return ['entity_type' => $type === '' ? null : $type, 'entity_id' => $id] + $this->pagination();
    }

    public function entityType(): ?string
    {
        return $this->parsed('entity_type');
    }

    public function entityId(): ?int
    {
        return $this->parsed('entity_id');
    }

    public function page(): int
    {
        return $this->parsed('page');
    }

    public function perPage(): int
    {
        return $this->parsed('per_page');
    }
}
