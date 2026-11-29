<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Console\Commands\Concerns\BoundedOptions;
use App\Services\Payment\PaymentException;
use App\Services\Payment\PaymentReviewResolver;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Người vận hành đóng một review sau khi đã đối chiếu trên trang quản trị của cổng và thấy không thu tiền.
 * Exit: 0 đã đóng, 1 bị từ chối hoặc lỗi, 2 tham số sai. Không in lại nội dung `--reference`.
 *
 * `--reference` chỉ ghi mã hồ sơ đối soát (nó nằm trong lịch sử shell, review và audit): không dán bí mật hay
 * dữ liệu khách. Chỉ chạy khi cổng đã chốt lượt cũ và lượt đó không còn thu được tiền.
 */
final class ResolvePaymentReview extends Command
{
    use BoundedOptions;

    protected $signature = 'cinema:resolve-payment-review
        {review : ID dòng payment_reviews}
        {--reference= : Mã hồ sơ đối soát cho thấy cổng không thu tiền, 1..128 ký tự, không chứa bí mật}';

    protected $description = 'Đóng review thanh toán khi cổng đã chốt lượt đó và không còn thu được tiền';

    public function handle(): int
    {
        $review = (string) $this->argument('review');
        $reference = (string) $this->option('reference');
        if (preg_match('/\A[1-9][0-9]{0,17}\z/D', $review) !== 1
            || preg_match('/\A[^\p{C}]{1,128}\z/Du', $reference) !== 1 || trim($reference) === '') {
            $this->errorLine('[resolve-payment-review] Dùng <id review> --reference="bằng chứng, 1..128 ký tự".');

            return self::INVALID;
        }

        try {
            $result = (new PaymentReviewResolver(DB::connection()))->resolveNotCaptured((int) $review, $reference);
        } catch (PaymentException $e) {
            $this->errorLine('[resolve-payment-review] review=' . $review . ' lỗi: ' . $e->reason());

            return self::FAILURE;
        } catch (Throwable $e) {
            $this->errorLine('[resolve-payment-review] review=' . $review . ' lỗi: ' . get_class($e));

            return self::FAILURE;
        }
        $this->line('review=' . $review . ' result=' . $result);

        return self::SUCCESS;
    }
}
