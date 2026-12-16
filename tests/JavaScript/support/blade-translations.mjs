/*
 * Các test jsdom dựng DOM từ view Blade bằng cách thay biểu thức in. View đã bọc chữ bằng `__()`; hàm này đưa
 * chúng về đúng HTML mà locale `vi` in ra (khóa chính là câu tiếng Việt), để test vẫn chỉ thay biến của trang:
 * - `{{ __('chữ') }}` → `chữ`
 * - `{{ __('chữ :a', ['a' => $x]) }}` → `chữ {{ $x }}`
 * - `{{ __($x) }}` → `{{ $x }}`
 */
const unquote = (text) => text.replace(/\\'/g, "'");

export function inlineTranslations(source) {
    return source.replace(/\{\{ __\((.+?)\) \}\}/g, (match, inner) => {
        const literal = inner.match(/^'((?:[^'\\]|\\.)*)'(?:, \[(.*)\])?$/);
        if (!literal) {
            return '{{ ' + inner + ' }}';
        }
        let text = unquote(literal[1]);
        if (literal[2] !== undefined) {
            for (const pair of literal[2].matchAll(/'(\w+)' => (.+?)(?=, '\w+' => |$)/g)) {
                text = text.replace(':' + pair[1], '{{ ' + pair[2] + ' }}');
            }
        }
        return text;
    });
}
