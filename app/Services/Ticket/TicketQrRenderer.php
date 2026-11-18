<?php

declare(strict_types=1);

namespace App\Services\Ticket;

use chillerlan\QRCode\Common\EccLevel;
use chillerlan\QRCode\Output\QRMarkupSVG;
use chillerlan\QRCode\QRCode;
use chillerlan\QRCode\QROptions;
use InvalidArgumentException;

/** Mã hóa token thành hình QR để nhúng trực tiếp vào trang vé. */
final class TicketQrRenderer
{
    private readonly QROptions $options;

    public function __construct()
    {
        $this->options = new QROptions([
            'eccLevel' => EccLevel::M,
            'outputInterface' => QRMarkupSVG::class,
            'outputBase64' => false,
        ]);
    }

    public function dataUri(string $rawToken): string
    {
        if ($rawToken === '') {
            throw new InvalidArgumentException('Token vé rỗng.');
        }

        $svg = (new QRCode($this->options))->render($rawToken);
        return 'data:image/svg+xml;base64,' . base64_encode($svg);
    }
}
