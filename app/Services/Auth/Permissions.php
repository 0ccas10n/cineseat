<?php

declare(strict_types=1);

namespace App\Services\Auth;

use InvalidArgumentException;

/**
 * Permissions — bảng tra RBAC thuần (không DB, không đọc request).
 *
 * Singleton do AuthServiceProvider dựng từ config/cinema/permissions.php. Cấu hình sai ném
 * InvalidArgumentException ngay khi boot để lỗi cấu hình không trở thành "cho qua".
 */
final class Permissions
{
    private const PERMISSION_PATTERN = '/\A[a-z][a-z0-9_]*(\.[a-z][a-z0-9_]*)+\z/';
    private const ROUTE_PATTERN = '/\A(GET|POST|PUT|PATCH|DELETE) (\/\S*)\z/';

    /** @var array<string, true> */
    private array $known = [];

    /** @var array<string, array<string, true>> role code → tập permission */
    private array $roles = [];

    /** @var array<string, array<string, string>> path → (method → permission) */
    private array $routes = [];

    /**
     * @param array<string,mixed> $config
     * @throws InvalidArgumentException cấu hình sai
     */
    public function __construct(array $config)
    {
        $permissions = $config['permissions'] ?? [];
        if (!is_array($permissions) || !array_is_list($permissions)) {
            throw new InvalidArgumentException('permissions must be a list');
        }
        foreach ($permissions as $permission) {
            if (!is_string($permission) || preg_match(self::PERMISSION_PATTERN, $permission) !== 1) {
                throw new InvalidArgumentException('invalid permission name');
            }
            $this->known[$permission] = true;
        }

        $roles = $config['roles'] ?? [];
        if (!is_array($roles)) {
            throw new InvalidArgumentException('roles must be an array');
        }
        foreach ($roles as $code => $granted) {
            if (!is_string($code) || !is_array($granted) || !array_is_list($granted)) {
                throw new InvalidArgumentException('role must map a code to a list of permissions');
            }
            $this->roles[$code] = [];
            foreach ($granted as $permission) {
                $this->roles[$code][$this->knownPermission($permission)] = true;
            }
        }

        $routes = $config['routes'] ?? [];
        if (!is_array($routes)) {
            throw new InvalidArgumentException('routes must be an array');
        }
        foreach ($routes as $key => $permission) {
            if (!is_string($key) || preg_match(self::ROUTE_PATTERN, $key, $m) !== 1) {
                throw new InvalidArgumentException('route key must be "METHOD /path"');
            }
            $this->routes[$m[2]][$m[1]] = $this->knownPermission($permission);
        }
    }

    /**
     * true nếu ít nhất một role code được cấp $permission.
     *
     * @param list<string> $roleCodes
     * @throws InvalidArgumentException permission không khai báo (lỗi lập trình)
     */
    public function allows(array $roleCodes, string $permission): bool
    {
        $this->knownPermission($permission);
        foreach ($roleCodes as $code) {
            if (isset($this->roles[$code][$permission])) {
                return true;
            }
        }
        return false;
    }

    /** Permission của đúng (method, path), hoặc null nếu chưa map. */
    public function permissionForRoute(string $method, string $path): ?string
    {
        return $this->routes[$path][$method] ?? null;
    }

    /**
     * Mọi method đã map cho path (method → permission); rỗng ⇒ path chưa map.
     *
     * @return array<string,string>
     */
    public function methodsForPath(string $path): array
    {
        return $this->routes[$path] ?? [];
    }

    private function knownPermission(mixed $permission): string
    {
        if (!is_string($permission) || !isset($this->known[$permission])) {
            throw new InvalidArgumentException('unknown permission');
        }
        return $permission;
    }
}
