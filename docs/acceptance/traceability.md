# Bảng truy vết ca nghiệm thu

Mỗi mã ở `docs/integration-plan.md` mục 4 trỏ tới test (`tên file::tên test`) hoặc bằng chứng thủ công. Tên test lấy từ
mã nguồn hiện tại; thư mục gốc là `tests/`. "Gián tiếp" nghĩa là ca được chứng minh bằng cấu trúc code cộng test của phần
liên quan, không có một test nào mang đúng kịch bản của ca. Hai ca có test mới ở M9: **U02** và **E04**.

Quy ước trạng thái: **Đạt** (có test chạy trong full suite), **Thủ công** (bằng chứng không phải test tự động, ghi rõ nơi
xem), **Chờ** (cần người dùng hoặc bước chưa chạy, ghi rõ).

## Schema, lịch, auth và UI

| ID | Trạng thái | Bằng chứng |
|---|---|---|
| A01 | Đạt | `Feature/Auth/AuthServiceIntegrationTest::testLoginSuccessGuestToAuthKeepsIdAndRotatesSecretAndInvalidatesOldSecret`; `Feature/Auth/LoginTest::test_login_keeps_guest_holds_and_bookings`; `Feature/Auth/LogoutTest::test_old_cookie_after_logout_is_guest_and_gets_new_visitor`; `Feature/Identity/AuthSessionBehaviourTest::test_hold_created_as_guest_belongs_to_user_after_login`; `Integration/Hold/HoldApiTest::testHoldSurvivesLoginRotation` |
| A02 | Đạt | `Feature/Auth/PermissionMatrixTest::testPermissionMatrix`, `::testClientSuppliedRoleOrPermissionIsIgnored`; `Feature/Auth/StaffRouteGuardTest::testCustomerCannotCallStaffApi`; `Integration/Admin/AdminRouteGuardTest`; `Integration/Admin/AdminRefundActionTest::testActorTakenFromSessionNotBody` |
| A03 | Đạt | `Feature/Payment/CsrfCoverageTest::test_every_post_route_except_ipn_requires_csrf`; `Integration/Hold/HoldApiTest::testCreateWithoutCsrfIsForbidden`; chữ ký IPN: `Integration/Payment/VnpayIpnTest::testUntrustedNotificationReturns97AndWritesNothing`, `Integration/Payment/PayosWebhookTest::testInvalidSignatureReturns400` |
| A04 | Đạt | `Integration/Account/AccountBookingRoutesTest::testShowOtherUsersBookingIs404`, `::testShowGuestBookingIs404EvenSameSession`, `::testNotFoundResponsesAreIdentical`; `Integration/GuestView/BookingAccessTokenLookupTest::testExpiredRevokedAndUnknownReturnNull`; `Integration/GuestView/GuestBookingViewRoutesTest::testInvalidTokensShareOneNotFound`; `Integration/Booking/BookingServiceTest::testOtherUsersBookingIsNotFound` |
| A05 | Đạt | `Feature/Public/HomePageTest` (kiểm `&lt;script&gt;` ở trang chủ), `Feature/Public/SeatMapTest`, `Integration/Home/HomeControllerIntegrationTest`; `Integration/Account/AccountBookingRoutesTest::test_names_are_escaped_on_both_pages`; `Feature/Http/SecurityHeadersTest::test_guest_view_page_blocks_remote_scripts`; `Unit/Security/ContentSecurityPolicyTest`. Ảnh TMDB chỉ nhận URL từ `Unit/Tmdb/TmdbImageConfigTest::test_rejects_unsafe_file_path` |
| D01 | Đạt | `Integration/Showtime/ShowtimeCreatorTest::testTwoProcessesCreatingSameRoomAndTimeProduceOneDraftAndOneRoomBusy` (hai process, một thắng), `::testTwoProcessesInSameRoomWithoutOverlapBothCreate` (không chồng nhau thì cả hai tạo được), `::testOverlappingExistingShowtimeIsRejected`; `Integration/Showtime/ShowtimeUpdaterTest::testUpdatePublishRaceEndsOpenWithExactlyOneSchedule` |
| D02 | Đạt | `Integration/Showtime/ShowtimeCreatorTest::testAdjacentOccupiedIntervalsAreAllowed`, `::testCrossMidnightShowtimeKeepsMicroseconds`, `::testOverlappingExistingShowtimeIsRejected`; `Integration/Showtime/ShowtimeUpdaterTest::testAdjacentWindowIsAllowed`, `::testCrossMidnightScheduleRollsDerivedColumnsToNextDay` |
| D03 | Đạt | `Integration/Database/Wave2Test::testFailsWhenShowtimeSeatsSeatMissing`, `::testFailsWhenShowtimeSeatsDuplicatePk`, `::testFailsWhenShowtimeDuplicateIdRoom`; `Feature/Models/ShowtimeSeatKeyTest`; rollback publish: `Integration/Showtime/ShowtimePublisherTest` |
| D04 | Đạt | `Integration/Admin/AdminMovieUpdateTest::testEditingTitleAndDurationDoesNotRewriteShowtimeSnapshotsOrInventory`; `Integration/Showtime/ShowtimeCreatorTest::testChangingMovieAfterCreateDoesNotChangeDraftSnapshot`; `Integration/Catalog/CatalogImportServiceTest::testReimportKeepsStatusSlugAndShowtimeSnapshots` |
| U01 | Đạt (jsdom), Chờ (Edge) | `JavaScript/SeatMapRovingTabindexTest.mjs` (một điểm dừng Tab, mũi tên, không vào ghế khóa); nhãn `aria-label` từng ghế: `Feature/Public/SeatMapTest`. Kiểm bàn phím trên Edge 375 px: `docs/acceptance/browser-checklist.md` |
| U02 | Đạt (mới ở M9) | `JavaScript/SeatMapLoadErrorTest.mjs`: mất mạng, HTTP 500, `ok:false`, thân hỏng, suất ngừng bán không thành "hết ghế", khóa chọn, thử lại được; mất mạng khi giữ ghế không báo "đang giữ" và không tự gửi lại |

## Ghế và booking (nhiều kết nối MySQL)

| ID | Trạng thái | Bằng chứng |
|---|---|---|
| H01 | Đạt | `Integration/Hold/HoldRaceTest::testTwentySessionsRaceForOneSeat`, `::test_two_processes_same_seat_exactly_one_wins` |
| H02 | Đạt | `Integration/Hold/HoldRaceTest::testOverlappingSetsOneWinsCompletely` |
| H03 | Đạt | `Integration/Hold/HoldServiceTest::testCreateValidatesSeatSet`; `Integration/Hold/HoldApiTest::testErrorMapping` (chín ghế, trùng ghế, không phải mảng, số lẻ: 422 `invalid_seats`) |
| H04 | Đạt | `Integration/Hold/HoldIdempotencyApiTest`, `Integration/Hold/HoldIdempotencyServiceTest`, `Integration/Hold/IdempotencyRaceTest` |
| H05 | Đạt | `Integration/Hold/HoldServiceTest::testCreateReclaimsExpiredHoldsUnderMutex`, `::testExpiredOwnHoldDoesNotBlockNewHold` |
| H06 | Đạt | `Integration/Hold/ExpireHoldsCliTest`; `Integration/Booking/BookingServiceTest::testStaleExpiryDoesNotFreeNewOwnerSeats`; `Integration/Payment/PaymentServiceApplyVerifiedTest::testStaleExpiryDoesNotCloseFutureBookingAttempt` |
| H07 | Đạt | `Integration/Hold/ExpireHoldsCliTest`, `Integration/Booking/ExpireBookingsCliTest`, `Integration/Outbox/QueueWorkerCliTest::testKilledWorkerLeavesTheJobForTheNextWorkerAfterRetryAfter` (dùng `Support/KilledArtisanTrait`) |
| H08 | Đạt | `Integration/Hold/HoldApiTest::testOtherSessionCannotTouchHold`; `Integration/Hold/HoldServiceTest::testReplaceOrReleaseOtherSessionsHoldIsNotFound` |
| H09 | Đạt | `Integration/Hold/HoldServiceTest::testReplaceKeepsOldSetWhenNewSeatTaken` |
| H10 | Đạt | `Integration/Hold/HoldServiceTest::testReplaceSwapsSetAtomicallyWithoutExtending`, `::testReplaceSameSetIsUnchanged`, `::testReplaceOnExpiredHoldReturnsExpiredAndFreesSeats`; `Integration/Hold/HoldRaceTest::testConcurrentReplacesSerialize` |
| B01 | Đạt | `Integration/Booking/BookingRaceTest`, `Integration/Booking/BookingKeyRaceTest`; `Integration/Booking/BookingServiceTest::testSecondCreateFromSameHoldReturnsSameBooking` |
| B02 | Đạt | `Integration/Booking/BookingApiTest::testRejectsClientPricingFields` (API từ chối trường giá, tổng, số lượng vé từ client); `Integration/Booking/BookingServiceTest::testConcessionTotalComputedServerSide` (API chỉ nhận id combo và số lượng, không nhận giá); `Integration/Booking/BookingModelTest::testTotalMustEqualSubtotalMinusDiscount`; `Integration/Booking/BookingConcessionModelTest::testLineTotalMustEqualQuantityTimesUnitPriceRejectedByDb`; một vé mỗi ghế: `Integration/Payment/PaymentServiceApplyVerifiedTest::testTicketIssuerIssuesOneTicketPerBookingItemWithDistinctRawTokens` |
| B03 | Đạt | `Integration/Booking/BookingServiceTest::testExpiredHoldCreatesNothing`, `::testReleasedHoldIsNotActive`, `::testForeignOrMalformedHoldIsNotFound`, `::testShowtimeNotOnSaleCreatesNothing` |
| B04 | Đạt | `Integration/Booking/BookingRaceTest`; `Integration/Payment/PaymentServiceApplyVerifiedTest::testBookingCancelRaceWithLateCaptureResolvesExactlyOnce`, `::testCancelAndQueryCaptureRaceHasOneValidAllocationState` |

## Payment

| ID | Trạng thái | Bằng chứng |
|---|---|---|
| P01 | Đạt | `Integration/Payment/PaymentServiceStartAttemptTest::testCreatingCaptureBeforeCreateResponseIsNotDowngraded`; `Integration/Payment/VnpayIpnTest::testIpnBeforeCreateResponseConfirms` |
| P02 | Đạt | `Integration/Payment/PaymentServiceStartAttemptTest::testGatewayUnknownOutcomeMarksAttemptUnknown`, `::testGatewayExceptionDuringCreatePaymentMarksAttemptUnknown`; `Integration/Payment/PaymentReconcilerTest::testGatewayTimeoutRecoveryReusesSameMerchantRef` |
| P03 | Đạt | `Integration/Payment/PaymentReconcilerTest::testStaleCreatingNotFoundBecomesUnknownWithoutSecondCreate`; `Integration/Payment/PaymentServiceApplyVerifiedTest::testExpirySchedulesCreatingPendingUnknownButKeepsSucceeded` |
| P04 | Đạt | `Integration/Payment/VnpayIpnTest::testUntrustedNotificationReturns97AndWritesNothing`, `::testRejectedIpnIsLimitedPerIpButSignedIpnStillConfirms`; `Integration/Payment/PayosWebhookTest::testRejectedWebhookIsLimitedPerIpButSignedWebhookStillConfirms`; `Integration/Payment/PaymentRoutesTest::testInvalidIpnSignatureRunsBeforeAnyMutation` |
| P05 | Đạt | `Integration/Payment/VnpayIpnTest::testAmountMismatchReturns04ThenReplays02`, `::testUnknownRefAndFakeAttemptRefReturn01`; `Integration/Payment/PaymentServiceApplyVerifiedTest::testNotificationForUnknownMerchantRefIsRejected` |
| P06 | Đạt | `Unit/Payment/VnpayGatewayTest::testCanonicalAndSignatureMatchGoldenVectors`; `Unit/Payment/PayosGatewayTest::testDocumentedDataVector`, `::testCreateRequestSignatureMatchesOpensslVector`. MoMo hoãn (Q20), không có adapter |
| P07 | Đạt | `Integration/Payment/PaymentServiceApplyVerifiedTest::testTenConcurrentCapturedNotificationsIssueOneTicketSetAndMailJob`; `Integration/Payment/VnpayIpnTest::testRepeatedIpnReturns02WithoutNewTicketOrMail` |
| P08 | Đạt | `Integration/Payment/PaymentRoutesTest::testReturnCannotConfirmFromBrowserSuccessFlag`; `Feature/Payment/GatewayReturnQueryTest::test_filter_runs_before_the_rest_of_the_web_group`; `Integration/Payment/VnpayIpnTest::testReturnMiddlewareDropsGatewayParametersFromRequest`; `Integration/Payment/PaymentReconcilerTest::testPendingQueryApiSuccessNeverIssuesTickets` |
| P09 | Đạt | `Unit/Payment/PaymentGatewayRegistryTest` (cổng bị khóa theo môi trường); `Integration/Payment/PayosWebhookTest::testRefOfAnotherProviderIsNotApplied`; `Integration/Payment/VnpayIpnTest::testUnknownRefAndFakeAttemptRefReturn01`; `Integration/Payment/PaymentServiceStartAttemptTest::testStartAttemptRejectsFakeProviderInProduction` |
| P10 | Đạt | `Integration/Payment/PaymentServiceApplyVerifiedTest::testExpiryAndCapturedIpnRaceReadsClockAfterMutex`, `::testConfirmRejectsCaptureAfterDeadlineEvenWhenAttemptStillOpen`, `::testCaptureExactlyAtDeadlineIsLateCapture` |
| P11 | Đạt | `Integration/Payment/PaymentServiceApplyVerifiedTest::testCaptureAfterCronExpiryIsLateCapture`, `::testCaptureAfterCancelIsLateCapture`; `Integration/Payment/PaymentReconcilerTest::testQueryCapturedAfterSeatsResoldLeavesNewOwnersTicketsUntouched`; kịch bản demo: `Integration/Demo/DemoScenariosCommandTest` |
| P12 | Đạt | `Integration/Payment/PaymentServiceApplyVerifiedTest::testDuplicateCaptureSecondAttemptOnConfirmedBookingRecordsReviewAndRefund`, `::testClosedLoserCaptureStillCreatesOneCompensation` |
| P13 | Đạt | `Integration/Payment/PaymentServiceApplyVerifiedTest::testStaleFailedSignalOnAlreadyTerminalAttemptIsIgnoredNoReview`; `Integration/Payment/PaymentReconcilerTest::testQueryFailedDoesNotDowngradeCapturedAttempt` |
| P14 | Đạt | `Integration/Payment/VnpayIpnTest::testStorageFailureReturns99AndKeepsState`; `Integration/Payment/PaymentServiceApplyVerifiedTest::testDeadlockFirstAttemptRetriesWithoutDuplicateFinancialRows`, `::testRetryIsBoundedAndRollbackLeavesNoPartialRows` |
| P15 | Đạt | `Integration/Payment/PaymentReconcilerTest::testQueryCapturedExpiredCreatesLateCaptureRefund`, `::testQueryCaptureUsesCommonPipelineFromEveryEligibleAttemptState`; `Integration/Payment/PaymentServiceApplyVerifiedTest::testQueryCapturedUnknownConfirmsBeforeDeadline` |
| P16 | Đạt | `Integration/Payment/PaymentServiceStartAttemptTest::testStartAttemptRejectsWhenLessThan120SecondsRemaining`, `::testNewAttemptRequiresFull120SecondsAtMicrosecondPrecision`, `::testConcurrentStartAttemptOnlyOneSucceeds`; `Integration/Payment/PaymentReconcilerTest::testQueryNotFoundDoesNotUnlockProviderSwitchBeforeExpiry` |
| P17 | Đạt | `Integration/Payment/PaymentServiceApplyVerifiedTest::testConfirmRejectsCaptureAfterDeadlineEvenWhenAttemptStillOpen` (cron chưa chạy, đơn còn `pending_payment`: không xác nhận, thu muộn), `::testExpiryAndCapturedIpnRaceReadsClockAfterMutex`, `::testCaptureAfterCronExpiryIsLateCapture` |
| P18 | Đạt | `Integration/Payment/PaymentServiceApplyVerifiedTest::testReplayedNotificationIsIdempotentNoOp`, `::testSecondCapturedSignalOnSucceededAttemptWithSameMoneyIsReplayed` |
| P19 | Đạt | `Integration/Payment/PaymentServiceStartAttemptTest::testUntrustedFakeCreateUrlBecomesUnknownWithoutRedirect`, `::testAcceptedCreateResultForClosedBookingNeverStoresOrReturnsUrl`, `::testCreateUnknownAfterEarlyCaptureDoesNotDowngradeSucceeded` |
| P20 | Đạt | `Integration/Payment/PaymentReconcilerTest::testQueryUsesPersistedMerchantRefRequestIdProtocolAndNullableProviderTimes`, `::testPendingQueryApiSuccessNeverIssuesTickets`; `Unit/Payment/VnpayQueryTest`, `Unit/Payment/PayosQueryTest` |
| P21 | Đạt | `Integration/Payment/PaymentServiceApplyVerifiedTest::testAmountMismatchCancelsPendingBookingRecordsReviewAndRefund`; `Integration/Payment/PaymentReconcilerTest::testQueryCapturedAmountMismatchUsesObservedMoneyAndOneCompensation`; `Integration/Payment/PayosWebhookTest::testUnderpaidCancelsAndRequestsRefund` |
| P22 | Đạt | `Integration/Payment/PayosWebhookTest::testUnknownOrderCodeReturns200WithoutStateChange`, `::testRefOfAnotherProviderIsNotApplied` |
| P23 | Đạt (gián tiếp) | `Integration/Payment/PayosWebhookTest::testUnpaidWebhookChangesNothing`, `::testUnknownOrderCodeReturns200WithoutStateChange` (payload mẫu khi đăng ký URL mang `orderCode` không ánh xạ được: nhận 200, không đổi gì) |

## Hoàn tiền bù trừ

| ID | Trạng thái | Bằng chứng |
|---|---|---|
| R01 | Đạt | `Integration/Payment/PaymentServiceApplyVerifiedTest::testDuplicateCaptureSecondAttemptOnConfirmedBookingRecordsReviewAndRefund`, `::testExistingReviewAndRefundAreReused`; `Integration/Demo/DemoScenariosCommandTest` (review `open`, refund `requested`, không có vé) |
| R02 | Đạt | `Integration/Payment/RefundApproveRaceTest::testConcurrentApproveKeepsSumWithinCapture`, `Integration/Payment/RefundLedgerTest::testApproveRejectsWhenReservedSumExceedsCapture` |
| R03 | Đạt | `Integration/Payment/RefundLedgerTest::testUnknownKeepsReservation` |
| R04 | Đạt | `Integration/Payment/RefundLedgerTest::testSucceededRequiresRefundIdEvidenceAndPastTime`, `::testRefundCannotPredateCustomerPayment`, `::testBadTransferredAmountWritesNothing`; `Integration/Admin/AdminRefundActionTest::testTransferredAmountContradictingSuccessRejected` |
| R05 | Đạt | `Integration/Payment/RefundLedgerTest::testReplaySameResultIsNoopAndOtherRowSameIdConflicts`, `::testExternalReplayReturnsSameRowAndForeignIdConflicts` |
| R06 | Đạt | `Integration/Admin/AdminRefundActionTest::testStaffCannotApproveOrRecord`; `Integration/Payment/RefundLedgerTest::testOnlyStaffActorAccepted`; hủy đơn đã trả bị chặn: `Integration/Payment/PaymentServiceApplyVerifiedTest::testBookingCancelRaceWithLateCaptureResolvesExactlyOnce` (BOOKING_NOT_CANCELLABLE); không có route hủy vé đã thanh toán |
| R07 | Đạt | `Integration/Payment/RefundLedgerTest::testFullRefundResolvesCaptureReviews`, `::testFailedAllowsNewRequestWithNewRef`, `::testUnknownKeepsReservation`, `::testLateFailedMismatchAfterFullRefundDoesNotReopenMoneyReview` |
| R08 | Đạt | `Integration/Payment/RefundLedgerTest::testPartialExternalThenRequestRemainder`, `::testShortTransferIsRecordedAsExternalAmount`; `Integration/Payment/ManualReconciliationTest` |

## Email, vé, vận hành

| ID | Trạng thái | Bằng chứng |
|---|---|---|
| E01 | Đạt | `Integration/Outbox/QueueWorkerCliTest::testSmtpRefusalReleasesTheJobWithBackoff`; `Feature/Payment/SendBookingConfirmedMailTest::test_queue_worker_retries_with_backoff_and_records_one_failed_job`, `::test_sending_runs_outside_transactions_and_changes_no_booking_state`; `Feature/Payment/MailQueueDurabilityTest` |
| E02 | Đạt | `Integration/Outbox/QueueWorkerCliTest::testSecondWorkerLeavesAJobThatIsBeingSent`, `::testLateReleaseByAStaleWorkerRequeuesTheJob`; token không lộ: `Feature/Payment/SendBookingConfirmedMailTest::test_real_worker_never_records_secrets_from_smtp_errors`, `Integration/Security/LogLeakTest` |
| E03 | Đạt | `Integration/Checkin/TicketCheckinServiceTest::testSecondScanIsAlreadyCheckedIn`, `::testConcurrentScansCheckInExactlyOnce`, `::testUnknownOrMalformedTokenIsNotFound`; `Feature/Ticket/CheckinRaceTest::test_checkin_exactly_once_concurrent` |
| E04 | Đạt (mới ở M9) | `Integration/GuestView/GuestBookingViewRoutesTest::testViewTokenCannotCancelOrCheckIn` (phiên khách gửi token ở body: hủy trả 404, check-in 401, đơn và vé không đổi; chưa có ca staff gửi token xem đơn vào luồng soát vé); `::testPostTokenInQueryIsIgnored`; token chỉ được đọc ở `Services/Ticket/TicketQueries` cho `POST /api/bookings/view` |
| T01 | Đạt | `Unit/Tmdb/TmdbClientTest::test_maps_status_to_reason`, `::test_rate_limit_waits_once_then_succeeds`, `::test_rate_limit_gives_up`, `::test_client_error_is_not_retried`; `Integration/Admin/AdminTmdbApiTest::testTmdbFailuresAreFixedCodesWithoutToken`; `Integration/Catalog/CatalogImportServiceTest::testMissingRuntimeNeedsAdminDuration` |
| T02 | Đạt | `Integration/Catalog/CatalogImportServiceTest` (ca T02 ghi trong test; `Support/tmdb_import_worker.php` cho hai admin đồng thời), `Integration/Catalog/CatalogImportServiceTest::testReimportKeepsStatusSlugAndShowtimeSnapshots` |
| O01 | Thủ công | Diễn tập sao lưu và khôi phục trên stack riêng, M8b: `docs/runbooks/backup-restore.md`, `scripts/drill/`, mục "Kết quả thực thi" của `docs/plans/2026-12-01-m8b-ops.md`. Bản khôi phục được kiểm bằng `scripts/drill/restore_check.php` (FK, allocation, hàng đợi thư) |
| O02 | Đạt | `Integration/Security/WebExposureTest` (52 ca: `.env`, mã nguồn, log, sao lưu, thư mục ẩn); `.dockerignore` danh sách cho phép |
| O03 | Thủ công | `scripts/security_scan.sh` (Gitleaks, Grype, `composer audit`); kết quả và phần lỗ hổng nền còn lại được chấp nhận: plan M8b, mục "Nâng cấp sau scan" |
| O04 | Thủ công | `scripts/drill/load_test.php`, số đo p95, thời gian chờ khóa, 409 và timeout: plan M8b, mục "Kết quả thực thi" |

## Tóm tắt

- 66 ca: 63 có test tự động (U02 và E04 là test mới ở M9; U01 còn phần kiểm bàn phím trên Edge ở checklist trình duyệt),
  3 Thủ công (O01, O03, O04) có bằng chứng ở plan M8b. Chưa có ca nào thiếu bằng chứng.
- Ngoài bảng: thanh toán VNPay sandbox và payOS thật do người dùng tự chạy theo `docs/acceptance/e2e-demo.md`.
