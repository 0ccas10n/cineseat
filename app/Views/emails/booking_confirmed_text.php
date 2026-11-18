<?php

declare(strict_types=1);

echo 'Xin chào ', $customerName, ",\n\n";
echo 'Đơn đặt vé ', $bookingCode, " đã được xác nhận.\n\n";
echo 'Phim: ', $movieTitle, "\n";
echo 'Rạp và phòng: ', $cinemaName, ' — ', $roomCode, "\n";
echo 'Giờ chiếu: ', $startsAtLocal, "\n\n";
echo "Ghế\n";
foreach ($seats as $seat) {
    echo '- ', $seat['seatCode'], ' (', $seat['seatType'], ")\n";
}
if ($concessions !== []) {
    echo "\nCombo\n";
    foreach ($concessions as $line) {
        echo '- ', $line['name'], ' × ', $line['quantity'], ' = ', $line['lineTotalText'], "\n";
    }
}
echo "\nTổng cộng: ", $totalText, "\n";
echo 'Xem đơn đặt vé: ', $link, "\n\n";
echo $appName, "\n";
