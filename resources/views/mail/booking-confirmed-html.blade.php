<!doctype html>
<html lang="vi">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Xác nhận đặt vé</title>
</head>
{{-- Email dùng bảng + style inline vì hầu hết trình đọc mail (Gmail, Outlook) bỏ qua <style> ngoài và CSS hiện đại. --}}
<body style="margin:0;padding:0;background:#f1f3f7;font-family:Arial,Helvetica,sans-serif;color:#1f2430;">
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:#f1f3f7;padding:24px 12px;">
    <tr>
        <td align="center">
            <table role="presentation" width="560" cellpadding="0" cellspacing="0" style="width:100%;max-width:560px;background:#ffffff;border-radius:12px;overflow:hidden;">
                <tr>
                    <td style="background:#14161f;padding:22px 28px;color:#ffffff;font-size:20px;font-weight:bold;letter-spacing:3px;">
                        {{ $appName }}
                    </td>
                </tr>
                <tr>
                    <td style="padding:28px 28px 8px;">
                        <p style="margin:0 0 16px;font-size:13px;font-weight:bold;color:#1a8f5a;text-transform:uppercase;letter-spacing:1px;">Đặt vé thành công</p>
                        <p style="margin:0 0 12px;font-size:16px;">Xin chào {{ $customerName }},</p>
                        <p style="margin:0;font-size:15px;line-height:1.5;color:#4a5060;">Đơn đặt vé của bạn đã được xác nhận. Mã đơn:</p>
                        <p style="margin:10px 0 0;padding:10px 14px;background:#f1f3f7;border-radius:8px;font-family:Consolas,Menlo,monospace;font-size:13px;word-break:break-all;"><strong>{{ $bookingCode }}</strong></p>
                    </td>
                </tr>
                <tr>
                    <td style="padding:20px 28px 0;">
                        <p style="margin:0 0 4px;font-size:22px;font-weight:bold;line-height:1.3;">{{ $movieTitle }}</p>
                        <table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="margin-top:12px;font-size:14px;">
                            <tr>
                                <td style="padding:8px 0;border-top:1px solid #e4e7ee;color:#6b7280;width:120px;">Rạp và phòng</td>
                                <td style="padding:8px 0;border-top:1px solid #e4e7ee;font-weight:bold;">{{ $cinemaName }} — {{ $roomCode }}</td>
                            </tr>
                            <tr>
                                <td style="padding:8px 0;border-top:1px solid #e4e7ee;color:#6b7280;">Giờ chiếu</td>
                                <td style="padding:8px 0;border-top:1px solid #e4e7ee;font-weight:bold;">{{ $startsAtLocal }}</td>
                            </tr>
                            <tr>
                                <td style="padding:8px 0;border-top:1px solid #e4e7ee;color:#6b7280;vertical-align:top;">Ghế</td>
                                <td style="padding:8px 0;border-top:1px solid #e4e7ee;">
                                    @foreach ($seats as $seat)
                                        <span style="display:inline-block;margin:0 6px 6px 0;padding:4px 10px;background:#eef1ff;color:#2b3a8c;border-radius:6px;font-weight:bold;">{{ $seat['seatCode'] }} ({{ $seat['seatType'] }})</span>
                                    @endforeach
                                </td>
                            </tr>
                            @if ($concessions !== [])
                                <tr>
                                    <td style="padding:8px 0;border-top:1px solid #e4e7ee;color:#6b7280;vertical-align:top;">Combo</td>
                                    <td style="padding:8px 0;border-top:1px solid #e4e7ee;">
                                        @foreach ($concessions as $line)
                                            <div style="margin-bottom:4px;">{{ $line['name'] }} × {{ $line['quantity'] }} = {{ $line['lineTotalText'] }}</div>
                                        @endforeach
                                    </td>
                                </tr>
                            @endif
                            <tr>
                                <td style="padding:12px 0;border-top:2px solid #14161f;font-size:15px;">Tổng cộng</td>
                                <td style="padding:12px 0;border-top:2px solid #14161f;font-size:20px;font-weight:bold;">{{ $totalText }}</td>
                            </tr>
                        </table>
                    </td>
                </tr>
                <tr>
                    <td align="center" style="padding:16px 28px 28px;">
                        <a href="{{ $link }}" style="display:inline-block;padding:13px 28px;background:#e5383b;color:#ffffff;text-decoration:none;font-weight:bold;font-size:15px;border-radius:8px;">Xem đơn đặt vé</a>
                    </td>
                </tr>
                <tr>
                    <td style="padding:16px 28px;background:#f8f9fb;color:#8a90a0;font-size:12px;text-align:center;">
                        {{ $appName }}
                    </td>
                </tr>
            </table>
        </td>
    </tr>
</table>
</body>
</html>
