<div class="text-center py-5">
    <h1 class="display-1 text-warning">405</h1>
    <h2>Phương thức không được phép</h2>
    <p class="text-muted">
        Phương thức <code>{{ $method }}</code> không được phép tại
        <code>{{ $path }}</code>.
    </p>
    <p>Phương thức được phép: <code>{{ implode(', ', $allow) }}</code></p>
    <a href="/" class="btn btn-primary">Về trang chủ</a>
</div>{{-- Fragment 405 không layout. --}}
