<?php

declare(strict_types=1);

namespace App\Core;

use Closure;

/**
 * Router — đăng ký route theo HTTP method + path, dispatch Request tới handler.
 *
 * Quy tắc (theo yêu cầu giai đoạn 2):
 * - Route rõ ràng theo HTTP method + URL path.
 * - Query string KHÔNG ảnh hưởng matching (Request::getPath() đã tách).
 * - URL không tồn tại → trả kết quả từ notFoundHandler (mặc định: mảng
 *   ['status' => 404, ...]) và ghi HTTP response code.
 * - Method không hỗ trợ tại route tồn tại → trả kết quả từ
 *   methodNotAllowedHandler (mặc định: mảng kèm 'allow' => [methods]) và
 *   ghi HTTP 405 + header Allow.
 * - KHÔNG lấy tên controller/method/đường dẫn file từ input người dùng để
 *   instantiate tùy ý. Handler chỉ chấp nhận callable đã đăng ký.
 *
 * Hook before (mục 1 của yêu cầu giai đoạn 2):
 * - before(callable) chạy TRƯỚC route handler.
 * - Nếu hook trả về Response (đối tượng App\Core\Response), dispatch dừng
 *   ngay, không gọi route handler; Response được FrontController ghi ra
 *   SAPI (status + headers + body).
 * - Nếu hook trả về null (hoặc không trả về), tiếp tục dispatch bình thường.
 * - Hook chỉ nhận Request, không có quyền đổi Request thành thứ khác
 *   (giữ nguyên hợp đồng: input user không instantiate tùy ý).
 *
 * Default handler trả về mảng (không echo) để:
 *  - Test đơn vị dễ xác nhận hành vi (assertSame trên mảng).
 *  - routes/legacy.php có thể override bằng handler riêng để render HTML
 *    thân thiện với người dùng cuối.
 */
final class Router
{
    /** @var array<string, array<string, callable>> */
    private array $routes = [];

    /** @var Closure|null */
    private ?Closure $notFoundHandler = null;

    /** @var Closure|null */
    private ?Closure $methodNotAllowedHandler = null;

    /** @var list<Closure> */
    private array $beforeHooks = [];

    public function get(string $path, callable $handler): self
    {
        return $this->add('GET', $path, $handler);
    }

    public function post(string $path, callable $handler): self
    {
        return $this->add('POST', $path, $handler);
    }

    public function put(string $path, callable $handler): self
    {
        return $this->add('PUT', $path, $handler);
    }

    public function delete(string $path, callable $handler): self
    {
        return $this->add('DELETE', $path, $handler);
    }

    public function setNotFoundHandler(callable $handler): self
    {
        $this->notFoundHandler = Closure::fromCallable($handler);
        return $this;
    }

    public function setMethodNotAllowedHandler(callable $handler): self
    {
        $this->methodNotAllowedHandler = Closure::fromCallable($handler);
        return $this;
    }

    /**
     * Đăng ký hook chạy trước route handler.
     *
     * Hook có dạng `function (Request $r): ?Response`.
     * - Trả về Response → dispatch dừng, Response được trả về từ dispatch().
     * - Trả về null/không trả về → tiếp tục dispatch bình thường.
     */
    public function before(callable $hook): self
    {
        $this->beforeHooks[] = Closure::fromCallable($hook);
        return $this;
    }

    /**
     * Dispatch Request tới handler phù hợp.
     * Trả về mixed (kết quả do handler sinh) để test dễ quan sát.
     * Nếu hook before trả về Response, dispatch trả về Response đó.
     */
    public function dispatch(Request $request): mixed
    {
        // Chạy hook before. Hook trả Response → dừng dispatch.
        foreach ($this->beforeHooks as $hook) {
            $result = $hook($request);
            if ($result instanceof Response) {
                return $result;
            }
        }

        $method = $request->getMethod();
        $path = $request->getPath();

        if (!isset($this->routes[$path])) {
            return $this->handleNotFound($request);
        }

        $pathRoutes = $this->routes[$path];
        if (!isset($pathRoutes[$method])) {
            $allowed = array_keys($pathRoutes);
            return $this->handleMethodNotAllowed($request, $allowed);
        }

        return ($pathRoutes[$method])($request);
    }

    /**
     * @return array<string, array<string, callable>>
     */
    public function getRoutes(): array
    {
        return $this->routes;
    }

    /**
     * @return list<Closure>
     */
    public function getBeforeHooks(): array
    {
        return $this->beforeHooks;
    }

    private function handleNotFound(Request $request): mixed
    {
        http_response_code(404);
        if ($this->notFoundHandler !== null) {
            return ($this->notFoundHandler)($request);
        }
        return [
            'status' => 404,
            'method' => $request->getMethod(),
            'path' => $request->getPath(),
        ];
    }

    /**
     * @param list<string> $allowed
     */
    private function handleMethodNotAllowed(Request $request, array $allowed): mixed
    {
        http_response_code(405);
        header('Allow: ' . implode(', ', $allowed));
        if ($this->methodNotAllowedHandler !== null) {
            return ($this->methodNotAllowedHandler)($request, $allowed);
        }
        return [
            'status' => 405,
            'method' => $request->getMethod(),
            'path' => $request->getPath(),
            'allow' => $allowed,
        ];
    }

    private function add(string $method, string $path, callable $handler): self
    {
        if (!isset($this->routes[$path])) {
            $this->routes[$path] = [];
        }
        $this->routes[$path][$method] = Closure::fromCallable($handler);
        return $this;
    }
}
