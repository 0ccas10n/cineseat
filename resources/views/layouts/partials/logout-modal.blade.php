{{-- Popup xác nhận đăng xuất ngay trên trang hiện tại. Link "Đăng xuất" vẫn trỏ `/logout`:
    trang không nạp Bootstrap JS (`local_scripts_only`) hoặc tắt JS thì rơi về trang xác nhận riêng. --}}
<div class="modal fade" id="logout-modal" tabindex="-1" aria-labelledby="logout-modal-title" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-header border-0 pb-0">
                <h2 class="modal-title h4" id="logout-modal-title">{{ __('Đăng xuất') }}</h2>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="{{ __('Đóng') }}"></button>
            </div>
            <form method="post" action="/logout">
                <input type="hidden" name="_token" value="{{ csrf_token() }}">
                <div class="modal-body">{{ __('Bạn có chắc muốn đăng xuất khỏi tài khoản?') }}</div>
                <div class="modal-footer border-0 pt-0">
                    <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">{{ __('Hủy') }}</button>
                    <button type="submit" class="btn btn-danger">{{ __('Đăng xuất') }}</button>
                </div>
            </form>
        </div>
    </div>
</div>
