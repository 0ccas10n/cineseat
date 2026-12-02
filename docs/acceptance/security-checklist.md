# Checklist bảo mật

Mỗi dòng ghi biện pháp và bằng chứng. Tên test tính từ thư mục `tests/`; "Thủ công" nghĩa là bằng chứng không phải test tự
động. Dòng nào chưa có test riêng thì ghi rõ thay vì viện dẫn rộng.

## Xác thực và phân quyền

| Biện pháp | Bằng chứng |
|---|---|
| Mật khẩu băm bcrypt, đăng nhập sai không lộ email có tồn tại | `Feature/Auth/AuthServiceIntegrationTest::testLoginUnknownEmailBurnsTimeAndReturns422` |
| Giới hạn thử đăng nhập và đăng ký theo email, IP và phiên | `Feature/Auth/AuthRateLimitTest` |
| Đổi khóa phiên khi đăng nhập, thu hồi khi đăng xuất, cookie cũ vô hiệu | `Feature/Auth/AuthServiceIntegrationTest::testLoginSuccessGuestToAuthKeepsIdAndRotatesSecretAndInvalidatesOldSecret`, `Feature/Auth/LogoutTest` |
| Vai trò lấy từ database mỗi request, thu hồi có hiệu lực ngay, không nhận vai trò từ client | `Feature/Auth/PermissionMatrixTest::testRoleRevokedMidSessionIsForbiddenOnNextRequest`, `::testClientSuppliedRoleOrPermissionIsIgnored` |
| Mọi route admin và staff phải có quyền khai báo | `Feature/Auth/PermissionMatrixTest::testProtectedRoutesMatchPermissionMapExactly` |
| Khách không đọc được đơn của người khác | `Integration/Account/AccountBookingRoutesTest::testShowOtherUsersBookingIs404`, `Integration/GuestView/GuestBookingViewRoutesTest` |
| Token xem đơn chỉ để đọc, hết hạn được kiểm theo giờ database | `Integration/GuestView/GuestBookingViewRoutesTest::testViewTokenCannotCancelOrCheckIn`, `Integration/GuestView/BookingAccessTokenLookupTest::testBoundaryUsesDatabaseClock` |

## Dữ liệu vào và ra

| Biện pháp | Bằng chứng |
|---|---|
| Chống CSRF cho mọi POST trừ IPN (IPN dùng chữ ký) | `Feature/Payment/CsrfCoverageTest::test_every_post_route_except_ipn_requires_csrf` |
| Chống XSS: Blade `{{ }}`, JS dùng `textContent`; tiêu đề phim có HTML hiển thị an toàn | `Feature/Public/HomePageTest`, `Integration/Account/AccountBookingRoutesTest::test_names_are_escaped_on_both_pages`, `Unit/Security/ContentSecurityPolicyTest` |
| Chống SQL injection: giá trị người dùng chỉ đi vào tham số ràng buộc; 13 chỗ dùng SQL thô đã rà tay: chỉ hằng (`UTC_TIMESTAMP(6)`) hoặc `?` ràng buộc | Thủ công (rà `grep` ngày 02/12/2026). **Không có test SQL injection riêng** |
| Header bảo mật (CSP, nosniff, frame, referrer) trên mọi phản hồi PHP, đúng một lần; file tĩnh chỉ có `nosniff` | `Feature/Http/SecurityHeadersTest`, `Integration/Security/ApacheSecurityHeadersTest::testPhpResponseCarriesEachHeaderExactlyOnce`, `::testStaticAssetCarriesNosniffOnce` |
| Validate trên server tại ranh giới, mã lỗi cố định | `Integration/Hold/HoldApiTest::testErrorMapping`, `Integration/Admin/AdminTmdbApiTest::testInvalidQueryIsRejected` |

## Bí mật, nhật ký và hạ tầng

| Biện pháp | Bằng chứng |
|---|---|
| Không truy cập được `.env`, mã nguồn, log, bản sao lưu qua web | `Integration/Security/WebExposureTest` |
| Credential cổng thanh toán chỉ trong `.env` (đã gitignore); quét bí mật | `scripts/security_scan.sh` (Gitleaks), kết quả ở plan M8b |
| Quét phụ thuộc và image | `composer audit` sạch; Grype: kết quả và phần chấp nhận ở plan M8b mục "Nâng cấp sau scan" |
| Production không bật cổng `fake` hay `vnpay` | `Integration/Security/FrontControllerBootTest::testBootFailsWhenProductionConfigListsFake`, `Unit/Payment/PaymentGatewayRegistryTest` |
| Production thiếu hoặc sai khóa thì 503 trước khi chạy app, không lộ khóa | `Integration/Security/FrontControllerBootTest::testProductionMissingKeyReturns503BeforeAppBoot`, `::testProductionInvalidKeyReturns503WithoutLeakingKey` |
| Log không chứa token, chữ ký, mã thanh toán, mật khẩu | `Integration/Security/LogLeakTest`, `Unit/Security/ErrorLogCallsiteTest` |
| Mã QR và token vé mã hóa khi lưu, không lưu dạng thô | `Unit/Services/Crypto/TokenVaultTest`, `Integration/Payment/PaymentServiceApplyVerifiedTest::testAccessTokenTableHasNoRawToken` |
| Nhật ký thao tác quản trị che dữ liệu nhạy cảm | `Unit/Services/Audit/AuditRedactorTest`, `Integration/Audit/AuditLoggerTest` |
| Dữ liệu demo chỉ chạy ở dev/test, cần tên database, mật khẩu từ `.env` | `Integration/Demo/DemoSeedCommandTest` |
| HTTPS ở production | Thủ công: README "Cổng và bí mật" (kết thúc TLS ở reverse proxy); chưa có hướng dẫn triển khai VPS |

## Thanh toán

| Biện pháp | Bằng chứng |
|---|---|
| Chỉ IPN hoặc truy vấn có chữ ký mới xác nhận đơn, trình duyệt không xác nhận được | `Integration/Payment/VnpayIpnTest::testUntrustedNotificationReturns97AndWritesNothing`, `Integration/Payment/PaymentRoutesTest::testReturnCannotConfirmFromBrowserSuccessFlag` |
| Chữ ký VNPay và payOS khớp vector tài liệu | `Unit/Payment/VnpayGatewayTest::testCanonicalAndSignatureMatchGoldenVectors`, `Unit/Payment/PayosGatewayTest::testDocumentedDataVector` |
| Sai số tiền, thu muộn, thu trùng đều có review và yêu cầu hoàn, không cấp vé | Xem `traceability.md` mục Payment (P05, P11, P12, P21) |
| Credential payOS và VNPay chỉ trong `.env`; payOS tắt khi demo cho người ngoài (tiền thật) | Thủ công: README và `demo-guide.md` |
