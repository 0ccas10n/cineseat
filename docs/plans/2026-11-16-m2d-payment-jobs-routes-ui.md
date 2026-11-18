# M2d — Payment jobs, QueryResult, routes và UI (TASKS 9.4) Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.
>
> **Trạng thái: ĐÃ CHỐT HƯỚNG và U1–U5 ngày 16/11/2026, chia 4 batch M2d1a→M2d1b→M2d2→M2d3. M2d1a đã review độc lập PASS và commit. M2d1b đã review độc lập PASS, commit C1 `7c9211d` / C2 `850eec2`. M2d2 đã review độc lập PASS và commit C1 `3100585` / C2 `1c24491`. M2d3 đã triển khai, review độc lập 4 vòng (vòng 4 PASS 18/11/2026), G4 trình duyệt người dùng PASS 6/6 ngày 18/11/2026, dữ liệu demo đã dọn; commit C1/C2 và đóng 9.4 theo duyệt cùng ngày (xem mục cuối "G4 — kết quả"). Phần quyền chỉ-plan tiếp theo là snapshot lịch sử trước thực thi; bàn giao runtime mới ở cuối file.** Dòng hướng dẫn skill phía trên là khuôn của `writing-plans`, không phải xác nhận runtime có các skill `superpowers:*`; không cài skill, tạo worktree hay dispatch sub-agent. Một writer tại một thời điểm và reviewer độc lập. Quyền lượt lập plan chỉ cho đọc + Git read-only và ghi duy nhất file này; không Docker/DB/PHPUnit, sửa code/TASKS/HANDOFF hoặc Git mutation. Áp dụng thêm S2 (read service/replay theo consumer M2d2) và S3 (F1 xử lý trước mutation confirm, không thêm rollback từng phần/seam mới).

**Goal:** Hoàn tất M2 với expiry/reconciliation phục hồi từ DB, API thanh toán có idempotency và ACK sau commit, fake chỉ dev/test, checkout chọn cổng và trang chờ polling 3 giây; demo đặt → fake → confirmed + tickets.

**Architecture:** Giữ `PaymentService` là nơi duy nhất áp bằng chứng IPN/query vào invariant tiền/booking/vé. Reconciler dùng claim transaction ngắn với lease có fencing, query adapter ngoài transaction, rồi áp kết quả trong transaction mới theo mutex showtime. Controller chỉ validate/auth/CSRF, gọi service và dựng Response; GET trạng thái/return chỉ đọc. Mở rộng scheduler F1d bằng config, không thêm worker service.

**Tech Stack:** PHP 8.2+ (runtime hiện tại PHP 8.4), MVC thuần/PDO MySQL 8.4, Bootstrap 5, JavaScript hiện có; PHPUnit 10.5 trong verify stack và Node/jsdom trên host. Không dependency mới.

**Spec:** `docs/plans/2026-11-04-full-project-completion-roadmap.md:273–298`; `docs/database-design.md:102–130,260–281`; `docs/integration-plan.md:91,97–116`; `docs/requirements.md:206,217`; `HANDOFF.md` Phiên 63, 61–62 khi cần. Các đường dẫn/dòng trong plan là snapshot lập plan, phải đọc lại khi thực thi.

## Snapshot và cách chia đã được người dùng chốt

- Đã kiểm bằng Git read-only: branch `feature/m2c-payment-review-refund`, tip `52a5c1b1aace9ae376e0ff5fb37803a52d8dfa75`; `main` = `fd8f93ab2ca1370080b722a8868be34956c310f4`. C1 M2c `3a387d1`, C2 `52a5c1b`; `e7052aa` là docs graphify, không phải thay đổi payment.
- Đề xuất branch mới `feature/m2d-payment-jobs-routes-ui` tách **từ `52a5c1b`**, sau khi được duyệt riêng; không tạo branch trong lượt này. Không gộp main hay thay lịch sử nhánh xếp chồng.
- M2d1a: nợ service M2c, IPN creating, đóng attempt, F1/U1, mốc120s microsecond, URL fake không tin→unknown, P07 2/10worker, race expiry↔IPN. **Chưa có reconcile hoặc QueryResult.** C1 `feat(payment): resolve service debts and harden early notifications (M2d1a)`.
- M2d1b: PaymentQuery/QueryResult mở rộng, applyVerified nhánh query, reconcile lease/fencing/takeover, CLI và scheduler3job. C1 `feat(payment): add fenced reconciliation and query outcomes (M2d1b)`.
- M2d2: read service + replayAttempt theo consumer controller; API/public/fake routes + guard lớp2 + ACK + HTML khung fake/return. Deliverable kiểm qua Router thật, dùng service M2d1a/M2d1b. C1 `feat(payment): add payment routes, fake guard and post-commit acknowledgements (M2d2)`.
- M2d3: UI chọn cổng + polling + fake interaction + browser/demo. Commit `feat(payment): complete checkout payment flow and status polling (M2d3)`.
- Lý do chia: M2d1a sửa các invariant service đang tồn tại trước khi thêm job/query; M2d1b kiểm lease/đối soát độc lập; ACK/auth có gate riêng; jsdom không chứng minh giao dịch DB hay browser layout. Bốn batch phụ thuộc tuyến tính, **không viết song song** các path dùng chung.
- Mỗi batch có C1 implementation/plan và C2 **chỉ TASKS.md + HANDOFF.md** riêng khi được cấp quyền. C2 lần lượt dự kiến `docs: record M2d1a service debt completion`, `docs: record M2d1b reconciliation completion`, `docs: record M2d2 payment route completion`, `docs: close Task 9.4 payment jobs routes and UI (M2d3)`. Ba C2 đầu chỉ ghi tiến độ9.4, không đóng toàn task; C2 cuối chỉ đóng sau browser/demo/full suite. Không tự stage/commit, không ghi hai file trạng thái trong lượt này.

## Global Constraints

- `public/` là web entry duy nhất; không PHP/Composer trên Windows host. Comment mới bằng tiếng Việt, PSR-12, PDO prepared statements, escape view; không đưa secret/token/signature/payment URL vào log/audit/JSON status.
- Giữ D2: hold 5 phút; booking tối đa 10 phút, hard cap 15 phút từ hold; chỉ **tạo attempt mới** khi còn ít nhất 120 giây. Không kéo dài `expires_at`/`hard_expires_at` để chờ gateway. So thời gian đủ microsecond, không trừ hai `getTimestamp()` rồi vô tình cho 119.999999 giây thành 120.
- Acceptance time là DB UTC now đọc bằng statement mới **sau khi có khóa showtime**; `now >= expires_at` hoặc `now >= sales_close_at` là quá hạn. Không dùng `provider_paid_at` để nới hạn.
- Khóa showtime → hold (nếu cần thao tác hold) → booking ID tăng → attempt ID tăng → ghế seat_id tăng → review/refund/ticket/outbox. Bỏ qua hold consumed bất biến khi không sửa nó. Không claim attempt bằng `FOR UPDATE SKIP LOCKED` trước rồi quay lại showtime.
- Không gọi `createPayment`/`query`/HTTP/email trong transaction; không retry một create không biết outcome. Chỉ retry toàn transaction DB 1213/1205 một lần sau rollback xác nhận; commit/rollback outcome unknown dừng, loại connection, không dùng nó để đọc phân giải.
- D2 M2c giữ nguyên: capture hợp lệ từ attempt terminal vẫn confirm khi booking còn hạn, kể cả attempt khác active. Replay khoản thắng không refund; unknown_outcome không refund. Refund dừng ở `requested`, không thực thi/duyệt refund.
- GET payment-status, return và fake pay không DML, không tạo/refresh session, không gọi gateway query, không tạo vé; chỉ load session bằng SELECT nếu cần ownership. IPN không dựa session/CSRF của khách, xác thực bằng chữ ký.
- Production guard đủ 3 lớp: registry không tạo fake + config explicit fake fail boot; Router không đăng ký fake; service allowlist từ chối fake trước ghi. Không fake ledger mới và không sandbox VNPay/MoMo trong M2d.
- Manifest là dự kiến có ranh giới; phát sinh path ngoài manifest phải nêu và được duyệt trước khi ghi. Bảo toàn AGENTS.md, docs/ai-tooling.md, .gitignore và untracked legacy; không cleanup residue.

## Bản đồ source đã đọc

| Source hiện tại | Ý nghĩa cho thiết kế |
|---|---|
| `app/Services/Payment/PaymentService.php:107–217` | applyVerified nhận VerifiedNotification; dedupe sau showtime/booking/attempt; deferred xử lý lại trong tx. Giữ cấu trúc này. |
| `PaymentService.php:219–391` | Ghi capture rồi phân loại; F1 hiện ném và rollback capture; D3 dùng amount đã ghi và gateway ID hoặc NULL. |
| `PaymentService.php:447–610` | Complete idempotency resource `payment_transaction` ngay tx tạo creating; create ngoài tx; response muộn chỉ UPDATE WHERE creating. Chưa có API replay attempt/URL. |
| `app/Models/PaymentTransaction.php:13–19,26–40` | Có đủ cột reconciliation/lease/metadata; insert chưa lên lịch rõ và provider_created_at/raw đang NULL. |
| `app/Contracts/Payment/{PaymentQuery,QueryResult}.php` | Query chỉ ref/provider/merchant/gateway ID; result chỉ status/nullable amount/rawSafe; chưa có validation hay ngữ nghĩa trong service. |
| `app/Services/Payment/FakeGateway.php:49–65,97–113` | URL fake ký ref+amount; query luôn not_found, không có external ledger. Không giả vờ fake query biết đã thu. |
| `app/Services/BookingExpiry.php:29–60`, `BookingService.php:266–331` | Expiry/cancel hiện thả ghế nhưng không đóng attempt. Phải sửa code dùng chung, không chỉ sửa CLI. |
| `bin/expire-bookings.php`, `config/scheduler.php:17–24` | CLI gọi BookingService; scheduler tick 30s, timeout từng job 25s, đã có expire-holds và expire-bookings. |
| `routes/web.php:195–216` | Hook mọi `/api/bookings/*` load **và refresh** session; status mới phải tách trước nhánh này để thực sự read-only. |
| `app/Core/Request.php:155–163` | Có getRawBody và attribute `__rawBody` cho test; không cần đọc php://input trong controller hoặc sửa Request. |
| `public/index.php:65–76` | Đăng ký route hiện ngoài try dispatch. Nếu registry boot lỗi khi đăng ký, phải có catch boot trả 503 an toàn, không stack trace/ACK. |
| `CheckoutController`, `app/Views/booking/checkout.php`, `public/assets/js/checkout.js` | Khung `/checkout?showtime_id=`, JSON do JS tải; state created đã lưu booking code theo suất. Giữ M1c tạo/hủy/combo; thêm payment sau tạo đơn. |
| `IdempotencyService.php:57,139,154`, `BookingController.php:99–213` | Claim tx riêng, complete cùng business tx, fail chỉ 4xx xác định chưa có resource; replay đọc resource hiện tại, không lưu response secret. |
| `tests/Integration/Hold/SchedulerCliTest.php:75,102` | Assert exact hai job trong heartbeat; thêm job phải cập nhật assertion, không coi đây là regression ngoài scope. |

Graph AST có sẵn được tra đọc-only để định hướng; CLI graphify không có trong PATH/module của host. Source thật ở trên là căn cứ, không lấy graph làm bằng chứng invariant.

## Quyết định suy ra từ spec / convention hiện có

| # | Quyết định trong hướng đã duyệt | Lý do / nguồn cụ thể | Batch |
|---|---|---|---|
| D1 | Giữ một applyVerified cho IPN và QueryResult; public call cũ tương thích. Normalize observation nội bộ, không tạo pipeline tiền thứ hai trong job. | roadmap:281; database-design.md:273; P15/P20 integration-plan.md:111,116. | 1b |
| D2 | Query captured đi đúng D1–D3 M2c, gồm terminal/creating; query failed không hạ succeeded; pending/not_found/unknown không ghi captured hoặc cấp vé. | database-design.md:262–269; integration-plan.md:97–99,109,111,116. | 1b |
| D3 | Expiry và cancel đóng active creating/pending/unknown ở helper/model dùng chung trước release ghế; next_reconcile_at=now, reconciliation_state=pending; status expired chỉ là local close. M2d1a chỉ ghi lịch bền vững; job tiêu thụ ở1b. | roadmap:286; database-design.md:112,277–279. Không chỉ thêm UPDATE vào bin. | 1a |
| D4 | Sau mismatch, F1 cancellation hoặc confirm thắng, local close attempt khác còn active, vẫn giữ lịch query ref cũ; không hủy tiền đã succeeded, không đổi confirmed_payment_id. | database-design.md:112,267–269; HANDOFF Phiên63 L2. D2 M2c cho phép attempt terminal thắng. | 1a |
| D5 | IPN verified cho phép creating→succeeded/failed. applyCreateResult vẫn WHERE creating và đọc lại status hiện tại; response muộn không tái mở hoặc redirect sau succeeded. | integration-plan.md:97,115 (P01/P19); roadmap:280; database-design.md:253–257. | 1a |
| D6 | Claim và apply đều khóa showtime→booking→attempt; lease owner ngẫu nhiên theo **mỗi claim** trong reconcile_locked_by, recheck owner+until trong tx apply; không chỉ hostname/PID. Query ngoài tx. | database-design.md:102,128–130; roadmap:286,296. Owner làm fencing bằng schema có sẵn, không thêm token column. | 1b |
| D7 | Persist/reuse merchant_ref/request_id/protocol/merchant, không gọi create từ reconcile. gateway_expires_at NULL không phải bằng booking.expires_at, không chứng minh provider đã đóng. | database-design.md:116; P02/P03/P16/P20 integration-plan.md:98–99,112,116. | 1b |
| D8 | Pay dùng session owner + CSRF từ hook booking; Idempotency-Key tùy chọn giống API booking, UI luôn gửi key cho pay. Replay dựng từ attempt resource, không gọi gateway/create lần nữa. | roadmap:280,288; IdempotencyService.php:139; BookingController.php:99–213; database-design.md:120. | 2 |
| D9 | Status và return đọc DB/owner, Cache-Control no-store; return không tin success/result trên query. Status không refresh session như hook cũ. | roadmap:288; database-design.md:130,273; integration-plan.md:104 (P08). | 2 |
| D10 | IPN verify signature trước mọi DML; ACK accepted chỉ sau applyVerified đã return từ commit. 8 outcome đều ACK; exception không ACK accepted. | roadmap:278,296; database-design.md:262–264; P14 integration-plan.md:110. | 2 |
| D11 | Fake routes chỉ đăng ký trong development/test và fake được bật; production explicit fake fail boot, production cấu hình hợp lệ thì hai path 404. Registry + service guards giữ nguyên. | requirements.md:206; roadmap:279,287,294; P09 integration-plan.md:105. | 2 |
| D12 | Checkout thêm chọn provider, trang chờ dùng return page; poll tuần tự mỗi 3000ms, không query provider từ browser. Khách đóng browser thì scheduler/IPN vẫn xử lý. | roadmap:288,297–298; integration-plan.md:104; M1c plan:147 browser G4. | 3 |
| D13 | Không migration theo U1 đã chốt; dùng unknown_outcome + notes allocation_integrity, giữ CHECK hiện tại. Không thêm reason mới trong M2d. | database-design.md:104; requirements.md:178; migration 004 ck_payment_reviews_reason; chốt người dùng U1. | 1a |

## Quyết định không suy ra từ docs — U1–U5 ĐÃ CHỐT

Người dùng đã chốt cả5 mục ngày16/11/2026. U4 dưới đây **thay thế hoàn toàn** đề xuất tái dùng audit ở bản đầu; không còn quyết định U nào chờ chọn. Opus còn soát bản cuối trước khi cấp quyền thực thi M2d1a.

| # | Quyết định đã chốt | Lý do và hệ quả / nguồn | Batch |
|---|---|---|---|
| U1 | **ĐÃ CHỐT:** reason unknown_outcome, notes allocation_integrity; giữ capture, cancel pending, chỉ release allocation thuộc đơn; review status=open, attempt reconciliation_state=manual_review; KHÔNG refund, không migration. | E4 cuối (database-design.md:271), CHECK4reason (104); giữ unknown_outcome không refund. S3: xử lý ngay tại kiểm tập ghế trước confirmPending. | 1a |
| U2 | **ĐÃ CHỐT:** creating60s, lease60s, requery30s, horizon24h từ created_at→manual_review + unknown_outcome review không refund; limit20/budget20s/query≤5s. Scheduler giữ30s/25s. | roadmap:286 không cho số; đây là policy vận hành người dùng đã duyệt, không phải SLA provider. Không coi horizon/not_found là terminal proof. | 1b |
| U3 | **ĐÃ CHỐT:** fake query not_found, không ledger; core query kiểm adapter double, demo thành công bằng IPN. | FakeGateway.php:97–101; P15/P20 chứng minh core, không chứng minh fake có sổ tiền ngoài app. | 1b/3 |
| U4 | **ĐÃ CHỐT THAY THẾ:** gặp attempt có deferred_review→reconciliation_state=manual_review dưới showtime→booking→attempt; không tái dùng audit, không query thay chứng cứ, không tạo review/refund mới. Giữ notification, xử lý con người ởM7; đúng1test. | Người dùng xác nhận M2b không có route, M2c không còn sinh deferred_review: không có orphan thật ngoài DB test. Không cần pipeline phục hồi audit. | 1b |
| U5 | **ĐÃ CHỐT:** status/return/fake page chỉ owner session/user; return là trang chờ; không tự cấp guest khi hết session; guest token liên thiết bị đểM5. | BookingAccessPolicy, roadmap:283, database-design.md:120. Public route không đồng nghĩa dữ liệu công khai. | 2/3 |

## Review Focus

1. Worker chết/lost lease lúc query, worker cũ về sau owner mới: không dùng stale response để ghi hoặc xóa lease của owner mới; test M2d1b lease takeover có barrier.
2. Tiền đã capture nhưng kiểm tập allocation thiếu/sai trước confirm: U1 giữ tiền, không vé/refund nhầm, không thả ghếB; test F1 M2d1a. markSold lệch bất thường vẫn lỗi rollback toàn bộ, không che bằng policy U1.
3. Key pay completed khi create chưa trả/lost ACK: replay không tạo attempt/HTTP lần hai, không trả URL hết hạn hoặc URL không tin; core early IPN/URL ở1a, replay consumer/test ởM2d2.
4. Polling/return vô tình refresh session, cấp vé hoặc leak URL/token: snapshot DB + no-store + no cookie + không gateway call, test Router M2d2 và jsdom M2d3.
5. ACK sau commit uncertain/rollback lỗi: không accepted dù DB có thể đã commit; retry cùng event chỉ một vé/outbox, test fault injection + Router M2d2.

## Hợp đồng observation, state và lease (M2d1b)

### Interfaces khóa giữa các batch

- Giữ `PaymentGateway::query(PaymentQuery $query): QueryResult`; giữ interface acknowledge hiện có (`NotificationOutcome` → `GatewayAckResponse`). Không nhận Model DB trong adapter.
- Mở rộng `PaymentQuery` bằng trailing optional fields: `?string $requestId=null, ?string $protocolVersion=null, ?string $providerCreatedAt=null, ?string $providerCreatedAtRaw=null, ?string $gatewayExpiresAt=null`. Bốn argument hiện tại giữ nguyên; metadata null của fake giữ null, **không giả vờ timestamp chưa gửi là provider_created_at**. VNPay/MoMo gửi timestamp cụ thể phải persist trước HTTP ở M3/M4.
- Mở rộng `QueryResult(string $status, ?int $capturedAmountVnd, array $rawSafe, ?string $gatewayTransactionId=null, ?string $providerPaidAt=null)`; validate status thuộc captured/pending/failed/not_found/unknown, captured amount integer >0; noncaptured không được chứa captured amount. Không suy captured từ mã API thành công.
- `PaymentService::applyVerified(string $provider, VerifiedNotification|QueryResult $observation, string $rawBody, string $source, ?int $attemptId=null, ?string $reconcileOwner=null): ApplyOutcome`. Call IPN cũ 4 tham số giữ nguyên, source ipn; QueryResult bắt buộc source query + attemptId + owner token đã claim; không cho HTTP client tự chọn QueryResult/source.
- Normalize query bằng metadata từ attempt đã khóa. Cùng branch tài chính với IPN; FAILED query không có observed amount thì lưu NULL, không lấy expected giả làm số tiền provider báo. `ApplyOutcome::IGNORED` dùng cho nonfinancial pending/not_found/unknown, không thêm outcome gây vỡ bảng ACK.
- `PaymentReconciler(Database $database, PaymentGatewayRegistry $registry, PaymentService $payments)`; `run(int $limit=20, int $budgetSeconds=20): array{claimed:int,queried:int,resolved:int,deferred:int,failed:int}`. Lease token là `bin2hex(random_bytes(16))`, mỗi claim mới; DB UTC clock dùng cho due/lease/horizon; monotonic host clock chỉ giới hạn budget.
- Model methods reconcile sản xuất ở1b: `findDueReconcileIds(string $now,int $limit,int $creatingGraceSeconds):array` (cold IDs, loại attempt có deferred_review), `claimReconcile(int $id,string $owner,string $now,string $until):int`, `finishReconcile(int $id,string $owner,string $state,?string $nextAt,string $now):int` (WHERE owner+lease live). Method `setReconciliation(int $id,string $state,?string $nextAt,string $now):int` có từ1a, chỉ khi caller đã giữ attempt lock. Số rows khác1 khi đang sở hữu phải fail-closed, không trả OK giả.
- Read service, fakePayment/availableProviders/status, model snapshot đọc và replayAttempt **chỉ thêm ởM2d2** cùng controller consumer (S2), không thuộc interface implementation của1a/1b.

### Map QueryResult (không coi các nhãn local là chứng cứ provider)

| Query status | Mutation tài chính / booking | Reconciliation sau commit |
|---|---|---|
| captured | Validate binding provider/merchant/protocol và amount >0; creating/pending/unknown/failed/expired→succeeded với số thật; xử lý confirm/late/duplicate/mismatch/F1 như IPN. Succeeded dùng D3 replay/unknown, không overwrite capture cũ. | confirmed/cùng capture replay không có open review→settled; compensation/F1/conflict→manual_review; next=NULL, clear lease của mình. |
| failed | creating/pending/unknown→failed, captured vẫn NULL; giữ booking pending cho retry nếu còn hạn. succeeded/failed/expired không downgrade (ignored). Booking đã quá hạn phải được expiry đúng hạn. | Terminal proof đáng tin→settled, trừ current row/review yêu cầu manual_review. IPN capture đến sau vẫn được apply dù settled. |
| pending | Không capture/không vé; creating→pending không URL nếu provider đã nhận; unknown giữ unknown; expired/failed không tái mở; succeeded không downgrade. | pending + next=now+30s; nếu DB đã succeeded thì derive settled/manual_review từ DB, không dùng pending query cũ để mở lại. |
| not_found | Không coi là failed; creating quá 60s→unknown; không repeat create/ref. Các trạng thái khác không tái mở. | Reschedule; nếu quá horizon U2→manual_review + review unknown_outcome. |
| unknown hoặc lỗi query transport | Không đoán capture/terminal; creating quá ngưỡng→unknown, pending/unknown giữ; ghế vẫn hết hạn độc lập. | Reschedule/horizon như not_found. Transport error không được giả là query failed terminal. |

- Với mọi kết quả query thành công, cập nhật last_queried_at, next_reconcile_at/state/lease cùng tx apply. Query transport fail: tx riêng theo cùng thứ tự khóa, chỉ reschedule khi token vẫn của mình; không emit notification captured giả.
- `payment_notifications` của query thành công: source=query, signature_valid đánh dấu bằng chứng adapter đã xác thực (không phải chữ ký IPN), safe_payload allowlist; stable event key hash 32 byte của `query + provider + merchant + ref + status + captured amount/null + gateway id/null`. Không dùng timestamp/lease/random cho capture dedupe, không dedupe chỉ merchant_ref. Các query nonfinancial dùng result_code ignored; lặp cùng semantic event vẫn cập nhật last_queried_at/schedule dù financial apply được skip. IPN và query dùng namespace key riêng, D3 chặn phát vé/refund lần hai giữa hai namespace.
- Tất cả đường apply kể cả query replay re-read attempt/review hiện tại để derive reconciliation; không để query pending cũ ghi đè manual_review/settled của IPN succeeded. ACK IPN không phụ thuộc worker có query được hay không.

### Thuật toán claim/query/apply

1. Cold SELECT không khóa: due `reconciliation_state=pending AND (next_reconcile_at IS NULL OR <= DB now)`; creating chỉ claim sau60s; bao gồm failed/expired chưa có terminal proof, **loại attempt có deferred_review**. Thứ tự `COALESCE(next_reconcile_at, created_at), id`, LIMIT: NULL đến hạn ngay theo predicate, dùng created_at làm mốc đã chờ để không ưu tiên NULL vô hạn trước mọi due time khác. Safety scan quarantine cũng dùng thứ tự này; không giữ transaction khi duyệt danh sách. Safety quarantine U4 là bước riêng bên dưới, không nhánh phục hồi audit trong claim.
2. Với từng candidate: lookup showtime/booking IDs không khóa → begin READ COMMITTED → showtime → DB now mới → booking → attempts ID tăng → recheck identity, due, state, lease trống/hết hạn và không có deferred_review; claim bằng owner mới và until=now+60s; commit. Không claim settled/manual_review/lease live; candidate stale chỉ skip.
3. Dựng PaymentQuery từ DB đã lưu, provider registry phải khớp merchant/protocol trước gọi; không ghi metadata từ client. Query adapter **sau commit**, assert `pdo()->inTransaction()===false`.
4. Apply QueryResult: khóa lại showtime→now→booking→attempts; check `owner===reconcile_locked_by && now<reconcile_locked_until`. Token hết hạn/đổi → không ghi audit/tiền/lease bằng response cũ, báo deferred; owner mới phải query lại. Nếu IPN đã giải quyết row/clear lease, không dùng result cũ. Không giữ/extend lease bằng tác vụ không còn sở hữu.
5. Apply tiền/dedupe/schedule cùng commit; settlement clear only matching token. Infrastructure exception rollback và propagate, lease tự hết hạn; lỗi commit unknown không dùng lại connection để release. Kill job sau claim/query phục hồi được sau lease, không cần xóa row.
6. Budget tối đa20s tính từ đầu run: claim/quarantine chỉ bắt đầu khi còn ít nhất1,1s (MySQL chờ khóa theo giây nguyên +100ms dự phòng đóng transaction), không ép timeout lên1s khi không đủ thời gian. Sau mutex/toàn bộ khóa và ngay trước mutation kiểm deadline, hết budget rollback không ghi; trước commit kiểm lại, rollback DML chưa commit nếu deadline đã qua. Chờ mutex tối đa floor((remaining−100ms)/1s), cap5s; khóa booking/attempt tiếp theo không chờ thêm, session timeout phục hồi trước nghiệp vụ/commit. Query cần5s+100ms apply reserve; fake trả ngay. Query apply/defer dùng timeout0 suốt statement trong transaction (kể cả DML/unique lock), phục hồi setting trong finally trước commit/rollback; sau retry1205 an toàn mà vẫn tranh khóa thì báo deferred, lease tự hết hạn để query lại, không mở tx khác để clear lease. Lỗi rollback/commit không xác nhận vẫn propagate. `reconcile-payments` arguments `--limit=1..20`, `--budget=1..20`; invalid→exit2 trước DB. In counters trên một dòng hợp regex F1d; exit1 nếu có infrastructure failure, 0 nếu chỉ pending/manual; log class/reason an toàn, không request/URL/secret. Không sửa timeout scheduler toàn cục để che job không kết thúc.

### Đóng attempt và F1-debt (M2d1a, chưa có reconciler)

- Thêm `PaymentTransaction::lockByBookingId(int $bookingId): array` (ORDER BY id FOR UPDATE), `closeActive(array $ids,string $now): int` (chỉ creating/pending/unknown, status expired, local_closed_at=COALESCE(local_closed_at,now), reconciliation pending/next=now), `setReconciliation(int $id,string $state,?string $nextAt,string $now):int`. Claim/finish lease/query methods chỉ thêm1b; Model giữ SQL, không business branch.
- BookingExpiry đã khóa suất; lock mọi booking due ID tăng, rồi attempts của các booking đó theo attempt ID tăng **trước vòng release seats**. BookingService::cancelPending khóa attempt của booking trước ghế; common expiry của các caller Hold/Booking cũng dùng logic này. CLI hiện tại vẫn gọi expireDueBookings; chỉ đổi comment/counters nếu cần, không duplicate thuật toán trong CLI.
- PaymentService locks toàn bộ attempt của booking theo ID trước mutate/review/ghế, gồm attempt incoming; không khóa incoming ID lớn rồi quay lại attempt ID nhỏ. Close other active chỉ sau quyết định business, không chặn terminal attempt thắng D2. Cả nhánh inline expire và mismatch/F1 dùng cùng model closure; không có booking expired/cancelled nhưng attempt active bị bỏ vì CLI chỉ chọn pending booking. Reconcile cũng nhận candidate active còn sót của booking terminal và close dưới khóa trước query.
- F1 U1: sau ghi capture nhưng trước confirm, lấy seatIds từ lockByBooking và BookingItem::findSeatIdsByBooking; tập trống/khác → cancel pending + release **chỉ pending allocation đúng booking**, review unknown_outcome notes allocation_integrity, reconciliation manual_review, không vé/token/outbox/refund. Không động booking/items/seats của B.
- S3: F1 so khớp đầy đủ tập ghế dưới FOR UPDATE **trước confirmPending**, nên lúc phát hiện lệch chưa có mutation confirm nào. Xử lý U1 ngay tại đó, không thêm rollback từng phần hoặc seam affected-row. Sau khi đã kiểm và giữ khóa, markSold bình thường phải đổi đủ tập; nếu vẫn lệch thì giữ INCONSISTENT_STATE và rollback toàn transaction như M2c (kể cả capture). FK/DB/issuer/token/outbox/commit error cũng không bị nuốt thành review/ACK; đây là ranh giới lỗi bất thường được chốt.

### Safety quarantine deferred_review (U4, M2d1b)

- Người dùng xác nhận M2b chưa có route và M2c không sinh deferred_review mới, nên không có orphan thật ngoài DB test; không xây pipeline tái dùng audit.
- Đầu run, safety scan không khóa tìm attempt có notification deferred_review và state khác manual_review, dùng chung limit/budget của run. Với từng ID: showtime→clock→booking→attempts→notification nếu cần locking recheck; đặt reconciliation_state=manual_review, next_reconcile_at=NULL, clear lease để fence response cũ; **không đổi status/captured/booking/allocation, không query, không thêm review/refund/notification, không sửa notification cũ**. Không claim để query các ID này; query selection có NOT EXISTS deferred_review và recheck dưới khóa.
- Đúng1 test `testDeferredReviewAttemptIsQuarantinedWithoutQueryOrFinancialWrites`: seed1 deferred row thuộc fixture, chạy reconciler, query-call-count=0; attempt state manual_review/nextNULL, không lease; status/amount/booking/seats/notification nguyên vẹn, review/refund count không tăng; chạy lại vẫn không side effect. Resolution con người thuộcM7, không đánh dấu deferred đã được giải quyết chỉ vì job exit0.

## M2d1a — nợ service, CHƯA CÓ reconcile

### Manifest C1 M2d1a đã mở rộng được duyệt (13 path, gồm plan)

| Hành động | Path |
|---|---|
| Modify | `app/Services/Payment/FakeGateway.php` (verifyPaymentLink; query giữ nguyên not_found) |
| Modify | `app/Services/Payment/PaymentGatewayRegistry.php` (verifyFakePaymentLink dùng guard/config tin cậy, không phụ thuộc testOverrides) |
| Modify | `app/Models/PaymentTransaction.php` (creating transition, lock/close/reconciliation state) |
| Modify | `app/Services/Payment/PaymentService.php` |
| Modify | `app/Services/BookingExpiry.php` |
| Modify | `app/Services/BookingService.php` |
| Modify | `bin/expire-bookings.php` (comment về attempt expiry; vẫn delegate service) |
| Modify | `tests/Integration/Payment/PaymentServiceApplyVerifiedTest.php` |
| Modify | `tests/Integration/Payment/PaymentServiceStartAttemptTest.php` |
| Modify | `tests/Unit/Payment/FakeGatewayTest.php` |
| Modify | `tests/Unit/Payment/PaymentGatewayRegistryTest.php` (guard disabled/production, secret cấu hình, giữ hành vi override/allowlist) |
| Modify | `tests/Support/payment_apply_worker.php` (expiry action và 2/10worker, chưa query) |
| Modify | `docs/plans/2026-11-16-m2d-payment-jobs-routes-ui.md` |

Người dùng đã duyệt thêm registry (11→12) và cho phép unit test trực tiếp nếu cần (12→13). Dùng13path để chứng minh guard/HMAC không lệ thuộc override; không đổi forProvider/enabledProviders, không trả secret. Không QueryResult/PaymentQuery mới, reconciler/lease, read service, replayAttempt, CLI reconcile hoặc scheduler config. Không sửa FaultInjectingPdo/Statement; các seam lỗi hiện có đủ dùng. Expiry/cancel tests đặt trong PaymentServiceApplyVerifiedTest qua consumer thật, không dựa class reconciler chưa có. C2 riêng chỉ TASKS.md/HANDOFF.md, ghi tiến độ1a và nợ1b/2/3, không đóng9.4.

### Task 1a — D3/D4/D5, U1, S3 và boundary service

**Consumes:** contracts VerifiedNotification và transaction helper M2c. **Produces:** applyVerified vẫn signature4args IPN, creating→succeeded/failed; lockByBookingId/closeActive/setReconciliation; F1 handler trước confirm; `FakeGateway::verifyPaymentLink(array $query):array{merchantRef:string,amountVnd:int}`. Chỉ ghi next_reconcile_at/state bền vững để1b tiêu thụ, chưa chạy query.

- [x] RED trước production: `testCreatingCaptureBeforeCreateResponseIsNotDowngraded` (P01, callback xen trong double create; accepted response muộn không hạ succeeded/không URL); `testCreatingFailureBeforeCreateResponseStaysFailed`; `testCreateUnknownAfterEarlyCaptureDoesNotDowngradeSucceeded` (P19 phần fake).
- [x] RED `testNewAttemptRequiresFull120SecondsAtMicrosecondPrecision` (119.999999s bị chặn, đúng120s cho phép); `testUntrustedFakeCreateUrlBecomesUnknownWithoutRedirect`. Signed-link unit `testPaymentLinkBindsRefAmountAndSignature`; UPDATE creating→unknown cho URL không tin, không encrypt/redirect nó. Test double accepted dùng URL ký hợp lệ; không thay guard bằng allowlist lỏng để giữ test cũ xanh.
- [x] RED `testAllocationMismatchPreservesCaptureAndCreatesIntegrityReview` data provider missing_seat/same_count_wrong_seat/empty_set và attempt pending/terminal: capture thật còn, booking cancelled, chỉ release allocation đúng đơn; review unknown_outcome notes allocation_integrity, attempt recon manual_review; 0 ticket/token/outbox/refund. Thay expectation2 test M2c đang khóa rollback ở F1 bằng U1. Kiểm tập ghế FOR UPDATE trước confirmPending; không thêm mutation confirm hoặc cơ chế rollback từng phần trước handler.
- [x] RED `testAmountMismatchClosesOtherActiveAttemptAndSchedulesReconciliation`, `testTerminalWinnerClosesCompetingAttemptWithoutBlockingConfirmation`, `testClosedLoserCaptureStillCreatesOneCompensation`, `testCancelClosesAttemptsBeforeReleasingSeats` (B04), `testExpirySchedulesCreatingPendingUnknownButKeepsSucceeded`, `testStaleExpiryDoesNotCloseFutureBookingAttempt`; kiểm local_closed_at/next/state, không coi local expired là provider failed.
- [x] RED `testExpiryAndCapturedIpnRaceReadsClockAfterMutex` và `testTenConcurrentCapturedNotificationsIssueOneTicketSetAndOutbox` data provider2/10worker theo protocol chung bên dưới; xác nhận đúng row wait và không GRANTED payment lock trước mutex. Đây là consumer service/worker, chưa HTTP.
- [x] Dựng/self-check worker action expire_bookings trước RED nghiệp vụ; giữ production cũ khi quan sát lỗi assertion. Chạy nhóm RED theo đúng test/file, lưu output thật; không lấy worker_error/missing helper/setup guard làm bằng chứng tái hiện.
- [x] Implement từng slice: lock toàn bộ attempts ID tăng trước ghế; close active trên expiry/cancel/mismatch/confirm/F1; tạo capture và xử lý F1 trước confirm mutation. markSold lệch bất thường vẫn INCONSISTENT_STATE rollback toàn bộ; không đổi policy này bằng seam mới. URL verify dùng phương thức fake đã định nghĩa; so deadline đủ microsecond.
- [x] GREEN từng slice rồi regression Payment/Booking/Hold + FakeGatewayTest + SchedulerCliTest hiện tại (vẫn2job); 1213/1205/commit/rollback kiểm bằng FaultInjectingPdo hiện có, không sửa helper. So amount độc lập từ notification/fixture, không lấy expected từ field vừa UPDATE.
- [ ] Gate1a: lint/hash/diff manifest + source review độc lập + người dùng duyệt riêng C1/C2. Snapshot và bàn giao rõ chưa QueryResult/reconcile/read routes. Không bắt đầu1b chỉ vì1a source được duyệt.

## M2d1b — QueryResult, reconcile và scheduler3job

### Manifest C1 dự kiến (14 path, gồm plan)

| Hành động | Path |
|---|---|
| Modify | `app/Contracts/Payment/PaymentQuery.php` |
| Modify | `app/Contracts/Payment/QueryResult.php` |
| Modify | `app/Models/PaymentTransaction.php` |
| Modify | `app/Models/PaymentNotification.php` (query audit/dedupe và deferred existence read) |
| Modify | `app/Services/Payment/PaymentService.php` (union QueryResult, giữ4args IPN) |
| Create | `app/Services/Payment/PaymentReconciler.php` |
| Create | `bin/reconcile-payments.php` |
| Modify | `config/scheduler.php` |
| Modify | `tests/Integration/Payment/PaymentServiceApplyVerifiedTest.php` |
| Create | `tests/Integration/Payment/PaymentReconcilerTest.php` |
| Create | `tests/Unit/Payment/QueryResultTest.php` |
| Modify | `tests/Integration/Hold/SchedulerCliTest.php` |
| Modify | `tests/Support/payment_apply_worker.php` (reconcile/query actions) |
| Modify | `docs/plans/2026-11-16-m2d-payment-jobs-routes-ui.md` |

Không read service/replayAttempt hoặc test của chúng (S2), không thay fake query semantics, không sửa FaultInjectingPdo/Statement. Không schema/Compose/bin/scheduler.php. SchedulerCliTest cập nhật expected heartbeat3job. Fixture HoldFixtureTrait đã có đúng bảng và thứ tự FK; dùng lại, chưa thêm path cleanup. C2 riêng chỉ TASKS.md/HANDOFF.md, ghi hoàn tất1b và phần2/3 còn lại, chưa đóng9.4.

### Task 1b — D1/D2/D6/D7, U2/U3/U4 đã chốt

**Consumes:** lock/close/U1 và4args IPN từ1a; registry testOverrides. **Produces:** PaymentQuery/QueryResult mở rộng, applyVerified union, PaymentReconciler::run, CLI + scheduler registration. Không sản xuất read DTO cho controller chưa có consumer.

- [ ] RED `QueryResultTest::testCapturedRequiresPositiveAmount`, `testNonCapturedCannotCarryCapturedAmount`, `testRejectsUnknownStatus`; `testQueryUsesPersistedMerchantRefRequestIdProtocolAndNullableProviderTimes` (P20).
- [ ] RED `testQueryCapturedUnknownConfirmsBeforeDeadline`, `testQueryCapturedExpiredCreatesLateCaptureRefund` (P15), `testQueryCapturedAfterSeatsResoldLeavesNewOwnersTicketsUntouched` (P11), `testPendingQueryApiSuccessNeverIssuesTickets`, `testQueryFailedDoesNotDowngradeCapturedAttempt`; provider đủ5query statuses và creating/pending/unknown/expired/failed/succeeded nơi áp dụng.
- [ ] RED `testStaleCreatingNotFoundBecomesUnknownWithoutSecondCreate` (P03), `testGatewayTimeoutRecoveryReusesSameMerchantRef` (P02), `testQueryNotFoundDoesNotUnlockProviderSwitchBeforeExpiry` (P16), `testUnresolvedAtHorizonBecomesManualReviewWithoutRefund` (U2), `testNullGatewayExpiryDoesNotBecomeLocalExpiryProof`; clock fixture kiểm đúng mốc60s/60s/30s/24h, CLI20/20 và query≤5s.
- [ ] RED `testQueryRunsOutsideTransactionAndDoesNotHoldShowtimeLock`: double asserts inTransaction false; secondary PDO NOWAIT lấy được showtime/booking/attempt trong query-stage barrier rồi rollback, không chỉ kiểm boolean.
- [ ] RED `testExpiredLeaseCanBeTakenOver`, `testStaleOwnerCannotApplyOrClearNewOwnersLease`, `testCrashAfterClaimIsRecoveredAfterLeaseExpiry`, `testIpnDuringQueryCannotBeDowngradedByLatePendingResult`; hai process/barrier sau claim, worker khác lấy lease đúng thứ tự, response cũ không được ghi/clear token mới.
- [ ] RED duy nhất cho U4: `testDeferredReviewAttemptIsQuarantinedWithoutQueryOrFinancialWrites` theo contract safety quarantine. Không tái dùng audit, không query thay chứng cứ, không review/refund mới. Quarantine trước claim; normal candidates có NOT EXISTS deferred_review và recheck dưới khóa.
- [ ] RED `testReplayedQueryStillAdvancesLastQueriedAndNextDue`, `testSchedulerRunsReconcilePaymentsAndReportsThreeJobs`, `testReconcileCliRejectsArgumentsBeforeOpeningDatabase`, `testReconcileClaimAndIpnRaceNeverLocksAttemptBeforeShowtime`, `testCancelAndQueryCaptureRaceHasOneValidAllocationState`, `testTwoReconcileWorkersClaimSameAttemptOnlyOneQueries`.
- [ ] Self-check worker query/reconcile action và barriers trước RED nghiệp vụ; dùng adapter double hiện hữu qua registry, không test-only flag ở CLI production. Implement claim→commit→query→new tx apply và nhánh quarantine riêng, dùng schema đã có, không thêm ledger.
- [x] GREEN từng nhóm; regression Payment/Booking/Hold + SchedulerCliTest/SchedulerLoopTest + Security/LogLeakTest; race/F2 mutation cho claim với kiểm data_locks. 1213/1205/commit/rollback fault dùng helper hiện có, không thêm seam.
- [ ] Gate1b riêng: lint/hash/diff14path + source review độc lập + người dùng duyệt C1/C2; run scheduler chỉ khi đã có quyền exec. Không đóng9.4 khi HTTP/UI chưa làm.

## Chứng minh thứ tự khóa và race (mọi batch dùng cùng protocol)

| Đường | Thứ tự và điểm tránh deadlock |
|---|---|
| Expiry | Cold showtime candidate → tx showtime → clock → due bookings ID tăng → toàn bộ attempts ID tăng → ghế ID tăng; không INSERT review trong cold scan. |
| Reconcile claim/apply (1b) | Cold attempt ID → showtime → clock → booking → attempts tăng → notification/review/refund; query nằm giữa hai tx đã đóng. Không lấy attempt/refund S/X-lock trước mutex kể cả từ INSERT FK. Quarantine U4 là đường riêng cùng thứ tự khóa, không gọi query/không thêm chứng từ tiền. |
| Pay/create-result | Claim idempotency tx riêng xong mới showtime → booking → attempts; INSERT creating sau booking lock; complete idempotency ở cuối business tx. Create response phase đổi sang cùng lock order trước UPDATE nếu cần đọc booking/attempt state, không attempt→showtime. |
| IPN/cancel/F1 | Như M2c, nâng lock attempt incoming thành cả tập ID tăng trước ghế; cancel/F1 close attempts trước release. Không gọi BookingService để mở nested tx từ PaymentService. |

- M2d1a chỉ mở rộng `payment_apply_worker.php` bằng action `expire_bookings` và harness2/10worker. M2d1b mới thêm `reconcile_once`, `apply_query` và query-stage barrier; adapter double/scripted result dựng trong worker, không thêm flag override vào production CLI. Giữ action cũ và verify DB guards.
- `testExpiryAndCapturedIpnRaceReadsClockAfterMutex`: coordinator khóa đúng showtime, khởi hai process, ready chứa connection IDs; chờ performance_schema.data_lock_waits xác nhận **cả hai** đang đợi chính RECORD/PRIMARY showtimes của coordinator. Kiểm data_locks của cả hai worker: không có GRANTED lock trên payment_transactions/payment_notifications/payment_reviews/refunds trước nhả mutex. Giữ khóa qua deadline dùng DB clock; nhả rồi outcome late_capture và expired, không vé; không phụ thuộc sleep đoán worker đã tới.
- `testReconcileClaimAndIpnRaceNeverLocksAttemptBeforeShowtime` và `testCancelAndQueryCaptureRaceHasOneValidAllocationState`: cùng barrier thật; nhận một trong hai trạng thái tuần tự hợp lệ, không vừa sold vừa available, đúng capture/review/refund count. Gateway query stage có barrier riêng ngoài tx để IPN/cancel được chen thực sự, không chỉ cùng chờ showtime.
- `testTwoReconcileWorkersClaimSameAttemptOnlyOneQueries`: không đủ chỉ thấy hai exit0. Assert counter query qua worker result/counter fixture test-owned, đúng một owner/1 query trong cửa sổ lease, worker2 skipped; sau takeover worker cũ không ghi. Không dùng ca mutex này làm chứng cứ retry deadlock.
- `testTenConcurrentCapturedNotificationsIssueOneTicketSetAndOutbox` (P07): data provider2 và **10** worker cùng một event/capture, tất cả ready và có wait thật trước nhả mutex; đúng1 confirmed, còn lại replayed, 1 notification/1 outbox/N vé. M2d1a mở rộng PaymentServiceApplyVerifiedTest + worker; M2d2 kiểm route ACK cho replay. Không thay requirement10 bằng test hai worker.
- RED mutation F2 có kiểm soát: đưa notification INSERT/claim UPDATE trước mutex → test phải đỏ ở assertion GRANTED lock, không chấp nhận chỉ timeout. Mutation đi vào test harness có finally khôi phục nguyên bytes + hash, được duyệt riêng trước chạy; không commit mutation. GREEN sau khôi phục. Retry-once chứng minh riêng bằng fault injection 1213/1205, lần2 lỗi phải propagate; commit/rollback fault không retry.
- Harness phải xác nhận process và MySQL session đã hết trước DELETE fixtures; timeout/unreaped worker → cleanupBlocked, giữ artifact, không xóa DB. Tất cả rows/counters test thuộc showtime/session fixture; cleanup refunds→reviews→notifications→attempts sau gỡ FK confirmed_payment_id đúng khuôn hiện có. Không kill session/cleanup residue ngoài ownership.

## M2d2 — routes, guard, auth/idempotency và ACK

### Manifest C1 dự kiến (18 path, gồm plan)

| Hành động | Path |
|---|---|
| Create | `app/Controllers/PaymentController.php` |
| Create | `app/Services/Payment/PaymentReadService.php` |
| Modify | `app/Services/Payment/PaymentService.php` (replayAttempt theo consumer) |
| Modify | `app/Models/PaymentTransaction.php` (snapshot đọc cho status) |
| Modify | `app/Core/AppContext.php` (getter appEnv từ appConfig, không nguồn env khác nhau giữa các guard) |
| Modify | `public/index.php` (boot failure trả 503 an toàn khi route/registry config lỗi) |
| Modify | `routes/web.php` |
| Modify | `config/payment.php` |
| Modify | `app/Services/Payment/FakeGateway.php` |
| Create | `app/Views/payment/fake.php` |
| Create | `app/Views/payment/return.php` |
| Create | `tests/Integration/Payment/PaymentRoutesTest.php` |
| Create | `tests/Integration/Payment/PaymentReadServiceTest.php` |
| Modify | `tests/Unit/Payment/FakeGatewayTest.php` |
| Modify | `tests/Unit/Payment/PaymentGatewayRegistryTest.php` |
| Modify | `tests/Integration/Security/FrontControllerBootTest.php` |
| Modify | `tests/Integration/Security/LogLeakTest.php` |
| Modify | `docs/plans/2026-11-16-m2d-payment-jobs-routes-ui.md` |

S2: read service và replayAttempt chỉ xuất hiện ởbatch này khi controller cần chúng; không DB access trong controller. Các helper FaultInjectingPdo/Statement chỉ dùng sẵn, không sửa. C2 riêng chỉ TASKS.md/HANDOFF.md, ghi tiến độ2 và nợUI/browser/demo, chưa đóng9.4.

### Task 3 — API và public read routes

**Interfaces:** `PaymentController(AppContext $context, PaymentReadService $reads, IdempotencyService $idempotency, PaymentGatewayRegistry $registry, View $view, \Closure $paymentServiceFactory)`; closure không argument, trả `PaymentService`, chỉ gọi trong pay/replay/IPN. Public methods `pay(Request):Response`, `status(Request):Response`, `returned(Request):Response`, `fakePay(Request):Response`, `fakeIpn(Request):Response`. `AppContext::appEnv():string` đọc đúng appConfig đã dùng auth/session. DI factory nhỏ này theo pattern closure routes sẵn có để read routes không bắt buộc crypto key.

**Interfaces sản xuất tại M2d2 (S2):**

- `PaymentReadService(Database $database, PaymentGatewayRegistry $registry)`; `status(?int $userId,int $sessionId,string $bookingCode):array`, `availableProviders():array`, `fakePayment(?int $userId,int $sessionId,string $merchantRef):array{bookingCode:string,merchantRef:string,amountVnd:int}`. availableProviders chỉ trả adapter đã triển khai+enabled; fakePayment bind fake/merchant/owner, không bypass bằng ref của cổng khác.
- `PaymentService::replayAttempt(?int $userId,int $sessionId,int $attemptId):array{outcome:string,paymentCode:string,redirectUrl:?string,status:string}`: đọc owner và trạng thái/ciphertext hiện tại; không create/query. Shape cùng startAttempt để API replay resource payment_transaction.
- `PaymentTransaction::findBookingStatusSnapshot(string $bookingCode):?array`: một SELECT booking/owner + winning-or-active-or-latest attempt + reconciliation_state + EXISTS review + DB clock; read service kiểm quyền/project JSON. `requires_review` đúng khi attempt có reconciliation_state=manual_review **hoặc** có review chưa giải quyết, để U4 vẫn được hiển thị khi không tạo review mới. Model chỉ SQL, không dựng Response.

| Route | Contract |
|---|---|
| POST /api/bookings/pay | Form-urlencoded strings booking_code (48 hex) + provider enabled; reject array/forbidden amount/status/actor/redirect fields. Existing hook load+refresh session, CSRF form/header, owner enforced under service lock. Optional Idempotency-Key pattern F1a, canonical payload đúng 2 field, scope session:id và route POST /api/bookings/pay. 201 khi tạo resource lần đầu, replay200 + Idempotent-Replayed:true; body `{ok,outcome,payment:{code,status,redirect_url},booking_code}`. redirect URL chỉ trả qua authenticated pay/replay, no-store. |
| GET /api/bookings/payment-status?code= | Owner valid session/user, load-only before booking hook; response200 `{ok:true,server_now,booking:{code,status,expires_at},payment:{code,status,provider}|null,providers:[{code,label}],requires_review:boolean}`. expires/status hiệu lực tính tại cùng snapshot đọc DB; ưu tiên confirmed_payment_id, rồi active, rồi latest attempt. Không raw QR/view token/ref/URL/PII. Missing session401, malformed code422, missing/not-owner404, DB503; tất cả no-store. |
| GET /payments/return?provider=&code= | provider phải enabled/triển khai; code là booking public_code (khác fake code=merchant_ref), owner check. Render payment/return read-only từ status, bỏ qua success/result/amount do browser đưa; chỉ page này dùng polling. Không redirect theo URL client. |
| GET /payments/fake/pay?code=&amount=&sig= | code vẫn merchant_ref như FakeGateway URL hiện có; verify link HMAC ref+amount, bind DB fake+merchant+amount và owner session trước render. Không đánh dấu paid, không tạo/refresh session. View form trả/không trả; chỉ chứa payload đã ký cho fake (không secret), escaped + no-store + Referrer-Policy:no-referrer. |
| POST /api/payments/fake/ipn | Không session/CSRF hook. Form-urlencoded, cap raw body 8KiB và field string; rawBody từ Request; verifyNotification của registry fake trước DML, bind fake merchant/ref từ DB qua service, apply source ipn. Sai sig400, ref thuộc provider khác/notfound404 và không cập nhật booking/capture (unmatched audit verified vẫn theo service policy); quá lớn413, content-type sai415. Không leak merchant lookup. |

- Read service dùng một SELECT snapshot booking+chosen payment+EXISTS review và UTC_TIMESTAMP(6), không FOR UPDATE; ưu tiên correlated subquery xác định chosen payment để không đọc booking và attempt ở hai thời điểm khác nhau. Ownership BookingAccessPolicy::canAccess giữ guest cùng session sau login, không gắn đơn theo email. Test login rotation vẫn giữ quyền bằng session id.
- PaymentReadService::status/fakePayment/availableProviders và replayAttempt được thêm cùng controller consumer tại M2d2; dùng chung cho return/fake/API, không bypass/không query DB trong Controller.
- Pay replay chỉ chấp nhận resourceType payment_transaction và owner hiện tại. creating/unknown→response không URL và UI chờ; pending→decrypt URL từ row hiện tại nếu booking còn pending/chưa deadline và gateway_expires_at không quá hạn; terminal→URL null. Không serialize CreateResult cũ hoặc gọi gateway để dựng lại URL. Replay sau session mất quyền không lộ URL.
- Map lỗi pay: missing session401, CSRF403, malformed booking/provider/key422, forbidden fields400, BOOKING_NOT_FOUND/not-owner404, BOOKING_NOT_PENDING/ATTEMPT_IN_PROGRESS/PAYMENT_WINDOW_TOO_SHORT và conflict/in-progress key409; StaleIdempotencyLease409, DB/commit unknown503. Không trả HTTP201/ok=true để che lỗi key hoặc commit; status failed từ gateway sau khi resource đã commit vẫn là resource response, không báo booking paid.
- Idempotency complete đã commit cùng creating, nên lỗi create/phase2 không được fail/release key rồi tạo attempt mới. Chỉ fail key sau 4xx xác định trước tx tạo, chưa có resource và rollback xác nhận; commit unknown/StaleIdempotencyLease/5xx không release bằng stale token. Same key khác provider409, active attempt provider khác409, 119.999999s không mở mới, đúng120s được mở nếu các guard khác đạt.
- URL fake phải đúng relative path/params ký; sai host/path/ref/amount/signature từ create result→unknown/query, không encrypt/redirect URL không tin. Chưa có adapter thật nên HTTPS host allowlist VNPay/MoMo cụ thể để M3/M4, không nhận URL tùy ý từ browser. Test P19 phần fake không được gắn nhãn đã kiểm signature response create của provider thật.
- Config default providers production là rỗng; development/test fake. Explicit env rỗng phải là rỗng, phân biệt getenv false với chuỗi rỗng, không `?: 'fake'` trong production. Route registration dựng registry một lần từ config và AppContext::appEnv; invalid production explicit fake gây boot503 an toàn, còn production hợp lệ routes fake không tồn tại thật. Không chỉ handler trả403. TokenVault boot guard hiện có giữ nguyên.
- Factories payment dựng lazy bằng closure trong interface trên; TokenVault lấy app_keys đúng config hiện có. Không instantiate crypto/service cho GET status hoặc trang chủ chỉ để thiếu key dev làm hỏng route chỉ đọc; **không thêm fallback key bí mật**. RED `testStatusAndHomeDoNotRequirePaymentEncryptionKeyInDevelopment`; pay/IPN khi thiếu key cần thiết trả503, không mutation/ACK giả. Registry config boot guard vẫn chạy cả khi crypto factory chưa được gọi.

### Task 4 — fake demo và ACK

**Consumes:** verifyPaymentLink từ M2d1a. **Produces:** FakeGateway-specific `notificationFields(string $merchantRef,int $amountVnd,string $result):array` cho success/fail payload ký HMAC. Controller chỉ gọi sau registry fake instance và bind owner/DB; không đưa secret xuống JS. Không thêm API ký nội dung tùy ý cho client.

| applyVerified sau commit | NotificationOutcome → fake ACK |
|---|---|
| confirmed | accepted=true, reason=confirmed → HTTP200 application/json `{"ok":true}` |
| failed | accepted=true, reason=failed → 200 `{"ok":true}` |
| replayed | accepted=true, reason=replayed → 200 `{"ok":true}` |
| late_capture | accepted=true, reason=late_capture → 200 `{"ok":true}` |
| duplicate_capture | accepted=true, reason=duplicate_capture → 200 `{"ok":true}` |
| amount_mismatch | accepted=true, reason=amount_mismatch → 200 `{"ok":true}` |
| unknown_outcome | accepted=true, reason=unknown_outcome → 200 `{"ok":true}`; accepted nghĩa xử lý/audit xong, không phải booking confirmed |
| ignored | accepted=true, reason=ignored → 200 `{"ok":true}` |
| PDO1213/1205 còn sau retry | Controller trả503 + Retry-After:1, `{ok:false}`; không gọi acknowledge accepted |
| COMMIT_OUTCOME_UNKNOWN / ROLLBACK_FAILED / TRANSACTION_CLOSE_FAILED | 503 `{ok:false}`, không đọc lại cùng connection/không ACK; provider retry/query bằng request mới |
| InvalidSignature / input / unsupported binding | 4xx `{ok:false}` theo bảng route, không ACK accepted và không business mutation |
| Throwable khác | 503 `{ok:false}`, ExceptionSummary an toàn, không ACK giả/không nuốt thành replay |

Controller không gọi FakeGateway::acknowledge(false) (hàm hiện tại trả200 ok:false); lỗi luôn dựng error Response trực tiếp theo bảng trên, không để response200 bị coi là accepted transport. Chỉ acknowledge(true, reason) sau commit. VNPay/MoMo ACK contract-specific để M3/M4, không copy fake 200 sang adapter thật.

- [ ] RED trong PaymentReadServiceTest: `testPaymentReadServiceSelectsWinningAttemptAndPreservesOwnerBoundary`, `testReplayAttemptReturnsCurrentCiphertextUrlOnlyWhilePayable`, `testFakePaymentReadBindsOwnerProviderAndMerchant`, `testAvailableProvidersExcludesUnimplementedAndDisabledAdapters`; implement read/replay ởbatch2, không tạo trước ở1a/1b.
- [ ] RED `testPayRequiresSessionCsrfAndOwner`, `testPayRejectsForbiddenFields`, `testPaySameKeyReplaysWithoutSecondCreate`, `testPayKeyConflictAndInProgressAre409`, `testPayLostCreateAckReplaysCreatingAndNeverCreatesAgain`. `testPayExact120SecondBoundary` và `testPayRejectsUntrustedFakeRedirect` thêm mới ở Router để kiểm contractHTTP trên core1a đãGREEN; không buộc revert core để dựng RED giả.
- [ ] RED `testPaymentStatusIsNoStoreAndPerformsNoWrites` (snapshot cả user_sessions/attempts/bookings/notifications; không Set-Cookie, no gateway call), `testPaymentStatusRequiresOwnerIncludingGuestSession`, `testReturnCannotConfirmFromBrowserSuccessFlag`, `testReturnAndFakePageAreReadOnly`, `testSessionExpiryDoesNotCreateReplacementGuest`.
- [ ] RED `testFakeRoutesNotRegisteredInProduction` dựng Router thật env production với provider config hợp lệ không fake, dispatch GET fakepay/POST fakeipn→404 và route inventory không có; tách `testBootFailsWhenProductionConfigListsFake` kiểm503 boot, không dùng lỗi boot để giả chứng minh404.
- [ ] Giữ/đọc lại GREEN guards registry/service có sẵn, bổ sung RED `testVnpayRefOnFakeEndpointRejected`, `testFakeLinkSignatureAndAmountAreBoundToAttempt`, `testInvalidIpnSignatureRunsBeforeAnyMutation`, `testIpnDoesNotRequireBrowserSessionOrCsrf`, `testOversizedIpnRejectedBeforeMutation`.
- [ ] RED `testIpnAcknowledgesEveryCommittedApplyOutcome` data provider đủ8 outcome, seed state thật không stub ApplyOutcome; `testIpnCommitFailureNeverAcknowledgesAccepted`, `testLostCommitAckRetryReplaysExactlyOnce`, `testIpnExhausted1213And1205Return503`, `testIpnOtherExceptionsDoNotBecomeSuccessfulAck`, `testIpnRollbackFailureDoesNotRetryOnPoisonedConnection` (FaultInjectingPdo).
- [ ] Implement controller/routes/config/boot/fake form theo contract; RED→GREEN đúng nhóm; regression BookingApiTest/CheckoutPageTest + FrontControllerBootTest + registry/fake unit + log leak. Test Router thật cho auth/routing; injected controller + registry overrides cho fault cases, không thêm production querystring test seam.
- [ ] Gate2: source review độc lập + verification riêng + người dùng duyệt C1/C2. Không đóng9.4 chỉ vì routes xanh.

## M2d3 — UI, browser và demo

### Manifest C1 dự kiến (14 path, gồm plan)

| Hành động | Path |
|---|---|
| Modify | `app/Controllers/CheckoutController.php` (truyền allowlist provider code/label từ registry/read service) |
| Modify | `routes/web.php` (factory checkout nhận dependency mới, không đổi guard batch2) |
| Modify | `app/Views/booking/checkout.php` |
| Modify | `public/assets/js/checkout.js` |
| Modify | `app/Views/payment/return.php` |
| Modify | `app/Views/payment/fake.php` |
| Create | `public/assets/js/payment-status.js` |
| Create | `public/assets/js/fake-payment.js` |
| Modify | `tests/JavaScript/CheckoutPageTest.mjs` |
| Create | `tests/JavaScript/PaymentStatusPageTest.mjs` |
| Create | `tests/JavaScript/FakePaymentPageTest.mjs` |
| Modify | `tests/Integration/Booking/CheckoutPageTest.php` |
| Modify | `tests/Integration/Payment/PaymentRoutesTest.php` (demo HTTP + page assertions) |
| Modify | `docs/plans/2026-11-16-m2d-payment-jobs-routes-ui.md` |

C2 riêng chỉ TASKS.md/HANDOFF.md; chỉ đóng9.4 khi browser/demo và full suite đạt, nếu thiếu phải ghi trạng thái còn mở. Không tự commit hoặc push từ quyền lập plan.

### Task 5 — chọn cổng và poll đúng trạng thái

**Consumes:** Task3 JSON/schema + provider allowlist. **Produces:** checkout pay handler, payment-status.js (DOM contract `#payment-status-panel` có data-status-api/data-booking-code/data-provider), fake-payment.js submit signed form.

- [ ] RED jsdom `payUsesServerEnabledProvidersOnly`, `paySendsCsrfAndStableIdempotencyKey`, `payNetworkErrorDoesNotCreateNewKeyOrClaimSuccess`, `reloadReusesKeyForSameBookingAndProvider`, `pay409DoesNotOfferProviderSwitch`, `noProvidersShowsUnavailableWithoutFakeOption`, `paymentControlsRespectBookingDeadline`. Giữ test create booking M1c không gửi Idempotency-Key: key mới chỉ cho pay, không đổi contract cũ ngầm.
- [ ] Implement chọn provider bằng radio/label, nút thanh toán sau created; form không cho amount/redirect từ client. Lưu key `checkout:pay:<bookingCode>:<provider>` trong sessionStorage; cùng thao tác/lỗi mạng/reload dùng lại key, đổi provider chỉ khi server cho không active. Nếu storage bị chặn, giữ key in-memory và khóa double-submit; server UQ vẫn chặn duplicate sau reload, không tự lách409.
- [ ] Khi pay pending có URL hợp lệ do server trả, điều hướng gateway; creating/unknown/terminal URL null thì tới return với booking code/provider để đọc. Không hiển thị raw redirect URL ra status/log. Không dùng query success để hiển thị thành công.
- [ ] RED `pollsEvery3000msWithoutOverlappingFetches`, `slowOrOutOfOrderResponseCannotOverwriteTerminalState`, `pollFailureShowsRetryWithoutSuccess`, `confirmedStopsPolling`, `expiredOrCancelledStopsPollingAndShowsReviewWhenPresent`, `unknownOutcomeShowsReviewNotPaid`, `session401StopsPollingAndRequestsReauthentication`, `destroyOrPageHideCancelsTimerAndFetch`.
- [ ] Implement recursive setTimeout 3000ms sau mỗi fetch settled (không setInterval chồng request), AbortController khi rời trang; render textContent. Stop khi booking confirmed/expired/cancelled hoặc requires_review; failure503 giữ trạng thái gần nhất + nút retry, không báo paid. Trang chờ không tự POST/create/query provider. server_now offset để countdown, hết giờ đọc lại status thay vì tự mutate đơn.
- [ ] RED `fakeSubmitUsesOnlyServerSignedFields`, `fakeAckFalseOr503DoesNotRedirectAsSuccess`, `fakeAcceptedAckNavigatesToReadOnlyReturn`, `fakeDoubleSubmitIsDisabled`; fake-payment.js fetch form action IPN rồi điều hướng return **chỉ khi HTTP2xx và ok=true**. ACK accepted vẫn đọc DB để biết late/review; không tự diễn dịch accepted thành confirmed. Nút không trả về chỉ link return, không mutation; fail thanh toán gửi signed result=fail (khác abandon).
- [ ] GREEN jsdom và PHPUnit page/route regression; keyboard label/focus + aria-live, giữ 375px và các thao tác combo/hủy M1c. Không thêm npm dependency/harness ngoài repo nếu jsdom hiện có dùng được.

### Task 6 — checklist trình duyệt người dùng (G4) và M2 acceptance

- [ ] Chỉ sau khi người dùng duyệt runtime/browser setup riêng: expose app verify theo khuôn M1c (không tự lifecycle stack), xác minh compose identity/DB/UUID; browser dùng fixture do test/demo sở hữu, không DB dev. Cấp dữ liệu demo/cleanup là quyền riêng, không suy từ quyền lập plan.
- [ ] Người dùng chạy: giữ ghế → checkout combo/contact → tạo booking → thấy provider chỉ env cho phép → bấm trả fake → success → return đọc DB confirmed; số tickets = booking_items, sold đúng tập, đúng1 outbox; guest đúng1 access token/user0. Chỉ kiểm count/hash/ciphertext, không in raw token/signature.
- [ ] Fake fail: booking còn pending nếu còn hạn, attempt failed, đủ ≥120s mới có thể tạo attempt mới; abandon/đóng browser không tự confirm; pending/unknown không đổi cổng mù.
- [ ] Reload/double click pay và retry IPN: một resource cho key, vé/outbox không trùng; giả success=true trên return không xác nhận.
- [ ] Đợi qua hạn: scheduler thu hồi allocation/đóng active attempt/reconcile; capture sau hạn thành review+refund requested, không vé. Ghế A được B dùng thì B giữ nguyên. UI hiển thị cần đối soát, không thông báo hoàn tiền đã thực hiện.
- [ ] Mất mạng/503 trên poll hoặc IPN: không báo thành công giả; retry hữu hạn/khôi phục đọc đúng. Session hết hạn không tạo guest mới hay lộ đơn; login cùng session ID giữ quyền theo policy.
- [ ] 375px không tràn, radio/nút thao tác hoàn toàn bằng bàn phím, focus/error/aria-live rõ; bỏ trang thì không còn poll nền.
- [ ] Ghi từng bước PASS/FAIL và bằng chứng người dùng báo; chưa chạy thì ghi NOT_RUN. Chỉ official close 9.4 sau tất cả acceptance và full suite dưới đây; nếu G4 thiếu thì ghi tiến độ chưa đóng.

## Verification riêng từng batch (chưa chạy trong lượt lập plan)

| Batch | Targeted RED/GREEN | Regression và gate |
|---|---|---|
| M2d1a | PaymentServiceApplyVerifiedTest/StartAttemptTest + FakeGatewayTest; RED earlyIPN/close/F1/120s/URL; expiry↔IPN và P07 2/10worker. | Payment/ + Booking/ + Hold/; SchedulerCliTest hiện tại2job; F2 payment-lock mutation; 1213/1205/commit fault dùng helper sẵn. Lint/hash/diff13path; review và C1/C2 riêng. |
| M2d1b | QueryResultTest + PaymentReconcilerTest + query cases PaymentServiceApplyVerifiedTest + SchedulerCliTest3job; U4 đúng1test. | Payment/ + Booking/ + Hold/ + Unit/Bin/SchedulerLoopTest + Security/LogLeakTest; takeover/query-stage race và F2 claim-lock mutation. Lint/hash/diff14path; review và C1/C2 riêng. |
| M2d2 | PaymentReadServiceTest + PaymentRoutesTest; FakeGatewayTest/PaymentGatewayRegistryTest; FrontControllerBootTest; fault ACK đủ8 outcomes. | Payment/ + Booking/BookingApiTest + Security/LogLeakTest + permission matrix existing (public routes không thêm quyền admin); production hợp lệ404fake, invalid config503. Lint/hash/diff18path; review và C1/C2 riêng. |
| M2d3 | CheckoutPageTest.mjs + PaymentStatusPageTest.mjs + FakePaymentPageTest.mjs; CheckoutPageTest.php/PaymentRoutesTest demo. | JavaScript existing regressions; Payment/Booking/Hold; full suite mặc định **hai lần liên tiếp** cùng code; G4 browser/demo người dùng. Lint/hash/diff14path; review và C1/C2 riêng, chỉ đóng9.4 sau mọi gate. Không dự đoán số test mới. |

Các lệnh dưới đây **chỉ là lệnh dự kiến**, cần quyền Docker exec/PHPUnit riêng ở lượt thực thi. Trước chạy đọc skill run-tests và verification-before-completion; không lấy identity từ bộ nhớ cũ hoặc tự lấy UUID hiện tại làm expected.

```powershell
# Bước đầu: kiểm read-only branch/HEAD/index/status + AGENTS + hash manifest của batch.
# Sau khi được duyệt exec, kiểm compose project/đường dẫn .env/app+DB env/name/server UUID theo run-tests.
# UUID expected lấy từ hồ sơ verify đã được người dùng xác nhận, không tự điền từ cùng server đang test.
$m2dExpectedVerifyUuid = '<UUID lấy từ hồ sơ đã được duyệt>'
if ($m2dExpectedVerifyUuid -notmatch '\A[0-9a-fA-F]{8}(-[0-9a-fA-F]{4}){3}-[0-9a-fA-F]{12}\z') { throw 'Chưa điền UUID expected đã được duyệt' }
$m2dTestTarget = 'tests/Integration/Payment/PaymentReconcilerTest.php'
docker compose -f compose.verify.yaml -p cbcancelapiverify20261030a exec -T -e "CINEMA_VERIFY_SERVER_UUID=$m2dExpectedVerifyUuid" app vendor/bin/phpunit --colors=never --display-skipped --display-warnings --display-deprecations --display-incomplete $m2dTestTarget
# Target1a: tests/Integration/Payment/PaymentServiceApplyVerifiedTest.php
# Target1b (ví dụ ở trên): tests/Integration/Payment/PaymentReconcilerTest.php
# Target2: tests/Integration/Payment/PaymentReadServiceTest.php rồi PaymentRoutesTest.php
# Target3: tests/Integration/Payment/PaymentRoutesTest.php + JS/page tests của manifest3
# Full suite: bỏ target. Chạy tuần tự, không hai suite cùng lúc.
```

Mỗi slice dùng `--filter <tên-test>` + đúng file ở manifest; record lệnh/exit/output thật RED và GREEN. Fault double không thay chứng cứ race MySQL hai process. Lint `php -l <path>` chạy trong container app. Kiểm hash host/container **từng PHP/JS/view/config trong manifest**; kế tiếp git diff --check chỉ scope batch. Không chạy migration/destructive suite với phương án không migration; không tự reset DB để có suite xanh.

Trước RED nghiệp vụ cần seam/worker action mới, dựng harness nhỏ và self-check khả năng chạy/tiêm lỗi trên đường kiểm soát, giữ production chưa sửa. RED chấp nhận phải fail assertion invariant (capture mất, state sai, ACK sai hoặc granted lock sớm), không lấy missing helper/method worker, lỗi parse hay setup guard làm bằng chứng tái hiện. Bằng chứng parser/harness và RED nghiệp vụ ghi riêng.

JS host (không cài PHP hoặc npm package mới):

```powershell
$env:NODE_PATH = (Join-Path (Get-Location) 'storage/logs/jsdom/node_modules')
node tests/JavaScript/CheckoutPageTest.mjs
node tests/JavaScript/PaymentStatusPageTest.mjs
node tests/JavaScript/FakePaymentPageTest.mjs
```

Exit0 và mọi check đạt mới GREEN; exit2 thiếu jsdom là setup blocked, không tự npm install. jsdom không thay browser G4. Khi đã được phép sửa PHP/JS, `graphify update .` AST-only theo AGENTS; nếu CLI không có thì tìm interpreter đúng hoặc `python -m graphify update .`, không build docs/semantic graph không cờ. Không coi graph update là test.

Commit gate từng batch: writer bàn giao diff/manifest/hash/output/phần chưa kiểm → reviewer phiên độc lập source + báo evidence class → người dùng duyệt Git mutation trong lượt đó → git add từng path của manifest, cached name-only khớp tuyệt đối → C1; C2 chỉ TASKS/HANDOFF khi có quyền. Không tự push. Không tái dùng kết quả 1949/28410 của M2c làm verification M2d. Nếu guard MySQL Killed tái xuất hiện, giữ nguyên fail-closed, ghi PREFLIGHT_BLOCKED và chẩn đoán có quyền riêng; không sửa guard cho suite qua.

## Ma trận coverage spec và nợ

| Yêu cầu | Batch/task/test chính | Phần còn giới hạn |
|---|---|---|
| Jobs expiry, creating recovery P02/P03/P15/P20 | M2d1a/Task1a đóng attempts/ghi lịch; M2d1b/Task1b QueryResult map, lease/recovery, scheduler3job | Real provider API/encoding/signature query M3/M4; fake query không ledger U3. |
| P01/P19 early IPN + late create response | M2d1a/Task1a succeeded/failed tạo sớm + URL fake; M2d2/Task3–4 HTTP/IPN | Response create golden vectors/HTTPS allowlist host provider thật M3/M4; fake malicious URL đã có test. |
| P09/Q7 guard3 lớp, provider binding | 2/Task3–4; production routes thật404 + config explicit fake503 + cross-ref | Không quảng cáo vnpay/momo đã chạy. |
| P10/B04/mutex/deadlock | M2d1a expiry↔IPN/cancel; M2d1b reconcile↔IPN/takeover; fault1213/1205 tách riêng; M2d2 ACK503 | Không tự coi 2process mutex test là đã tạo deadlock; F2 check data_locks bắt buộc ở1a/1b. |
| P14 ACK/lost commit/rollback | 2/Task4; error bảng ACK + faults | Exact ACK provider thật M3/M4. |
| P16 + D2 min120/hard expiry | M2d1a close + mốc120s microsecond; M2d1b query không mở lại; M2d2 replay/idempotency; M2d3 UI giữ hạn | Local expired không chứng minh gateway đã ngừng thu; capture sau đó vẫn bù trừ. |
| F1-debt giữ capture/integrity review | M2d1a/Task1a U1/S3: FOR UPDATE exact seat set trước confirmPending, mismatch xử lý ngay | unknown không auto-refund; markSold lệch bất thường vẫn INCONSISTENT_STATE/rollback toàn bộ như M2c. Resolution review ởM7. |
| L2 đóng attempt khác | M2d1a/Task1a mismatch/confirm/cancel/expiry; M2d1b tiêu thụ lịch reconcile | Không gọi gateway cancel khi interface chưa có; chỉ local close + reconcile. |
| Deferred_review safety | M2d1b/Task1b U4: đúng1test, chỉ quarantine attempt manual_review | Không có orphan thật ngoài DBtest theo chốt người dùng; không tái dùng audit/query thay chứng cứ, không tạo review/refund mới. Xử lý con người M7. |
| UI + return read-only + polling3s + fake demo | 2/Task3 read contract; 3/Task5–6 | Email thực/guest token liên thiết bị/QR page M5, không fake link thành vé đầy đủ ở M2d. |
| R01 requested không giảm doanh thu | Refund requested invariants giữ qua1a/1b/2 | Công thức dashboard/đối soát doanh thu M7, không claim đã test R01 hoàn chỉnh. |
| Full M2 acceptance tickets/token/outbox/active/expiry | M2d1a/1b/2 automated; M2d3 demo/full suite; P07 2/10worker ở1a và ACK replay ở2 | Không chỉ happy path hoặc chỉ hai worker thay requirement10. |
| S2 read service/replay theo consumer | Chỉ M2d2/Task3, manifest18path và PaymentReadServiceTest | Không có read service/replayAttempt hoặc test của chúng trong manifest1a/1b. |

## Chưa kiểm / rủi ro còn lại

- Lượt này chỉ SOURCE_INSPECTION + lập plan. Không code, test/lint/runtime, Docker/DB, browser, migration hoặc commit; không có số test M2d thực tế. M2c 1949/28410 là writer-reported lịch sử, không bằng chứng mới.
- Cách chia4batch và U1–U5 đã chốt; bản cuối vẫn chờ Opus soát, sau đó người dùng mới cấp quyền M2d1a. Lượt này không thực thi dù hướng đã duyệt; không migration theo U1, không mở lại lựa chọn reason mới.
- Reconcile fake not_found không có khả năng tự biết capture chưa từng tới app; demo thành công dùng IPN đã ký. Adapter double chứng minh core query contract, không chứng minh reliability mạng/gateway thật. U2 horizon24h là giới hạn vận hành đã duyệt, không chứng cứ không còn tiền.
- U1 chỉ xử lý lệch tập ghế được phát hiện dưới FOR UPDATE trước confirmPending. markSold lệch bất thường/SQL/issuer/token/outbox lỗi vẫn INCONSISTENT_STATE hoặc lỗi gốc và rollback toàn bộ, có thể mất capture local như M2c; không thêm cơ chế rollback từng phần hay seam mới để đổi policy này. Commit unknown không ACK, retry/query bằng connection mới; không nuốt lỗi hạ tầng thành unknown_outcome rồi ACK.
- U4 chỉ quarantine attempt có deferred_review, không giải quyết nghiệp vụ của audit đó; xử lý con người ởM7. Theo người dùng không có orphan thật ngoài DBtest (M2b không route, M2c không sinh deferred_review), nên không xây replay/query recovery từ audit. Quarantine không tạo review/refund mới; không nhầm với U2 horizon tạo unknown_outcome review cho query unresolved bình thường.
- Query P20 timestamp/protocol provider thật chỉ hoàn tất ở M3/M4; NULL metadata fake không được lấp timestamp tưởng tượng. M3/M4 phải đặt timeout HTTP ≤ budget đã duyệt trước khi bật adapter trong scheduler.
- Default production providers rỗng giúp fake không tự bật, nhưng cấu hình thật explicitfake vẫn phải fail-closed. Boot 503 không được dùng làm bằng chứng Router không đăng kýfake; hai test độc lập.
- Session status load-only có thể hết idle sớm hơn checkout POST; UI phải nói hết phiên, không âm thầm keepalive để vi phạm read-only. Guest link email cross-device là M5 theo U5.
- Scheduler integration chạy config thật có thể chạm due rows ngoài fixture nếu verify DB có residue; fixture guard baseline/ownership phải fail-closed trước DML. Không tự xóa residue, kill session hoặc nới guard để kiểm demo.
- M2c suite từng có session Killed chưa rõ nguồn; chưa sửa nguyên nhân. M2d full suite cần hai lần liên tiếp trên cùng code; failure vẫn ghi thật, không bỏ lần lỗi khỏi báo cáo.
- Chưa merge nhánh xếp chồng về main và không push. Plan không thay thế review code hay phê duyệt Docker/DB/PHPUnit/Git trong lượt thực thi.

## Self-review plan (đã thực hiện bằng đọc source, không sub-agent)

- [x] Chia4batch đúng chốt:1a service/P07/expiry race chưa reconcile;1b QueryResult/lease/jobs/scheduler;2 read/replay+routes;3 UI/browser/demo. Mỗi batch có manifest/test RED–GREEN/verification/C1/C2 riêng; số C1 path lần lượt13/14/18/14, C2 luôn chỉ2file TASKS/HANDOFF khi được cấp quyền.
- [x] Spec coverage: jobs, query5status, scheduler,5route,guard3lớp, ACK8outcome+errors,polling3s,browser/demo/full suite đều có owner; P01/P02/P03/P09/P10/P14/P15/P16/P19/P20/B04 và P07 2/10worker được map.
- [x] U1–U5 đã chốt đúng phiên bản mới; U4 chỉ quarantine/1test, không phương thức tái dùng audit, không query thay chứng cứ/review/refund mới. Phần con người hoãnM7 rõ ràng.
- [x] S2: PaymentReadService, replayAttempt và test thuộcM2d2 có controller consumer; không còn trong manifest/test1a/1b. S3: không rollback từng phần, không seam affected-row, FaultInjectingPdo/Statement không thuộc manifest nào; F1 trước confirm và markSold bất thường vẫn rollback toàn bộ.
- [x] Type/caller consistency:1a applyVerified4args;1b mới unionQueryResult với trailing optional;2 mới replay resource payment_transaction. Query contracts trailing optional không phá double; acknowledge giữ GatewayAckResponse.
- [x] Review Focus đủ5; race có DB lock evidence, takeover có query-stage barrier, fault retry kiểm riêng. Kiểm RED business không lấy missing harness/setup làm bằng chứng.
- [x] Chỉ sửa file plan được phép; checkbox thực thi còn trống. Đã duyệt hướng không đồng nghĩa đã cấp quyền code/runtime/Git; chờ Opus soát bản cuối rồi cấp quyền1a riêng.

## Bàn giao bản cuối cho Opus soát

Hướng và U1–U5 đã chốt; bản cuối đã áp dụng4batch + S2/S3. Opus soát các manifest11/14/18/14path, policy U4 chỉ quarantine và ranh giới F1/markSold; sau đó người dùng mới cấp quyền thực thi M2d1a. Chưa code, chưa tạo branch, chưa runtime/Git mutation. Khi thực thi vẫn một writer, reviewer độc lập ở mỗi gate, C1/C2 từng batch và không push tự động.

## Checkpoint thực thi M2d1a — 16/11/2026, chờ duyệt path phát sinh

**Writer: Codex (không phải Sol; runtime không cung cấp định danh model cụ thể để ghi chính xác hơn).** Người dùng đã duyệt plan SHA256 `b957a3ca8090b28d6cb0322b87b3b6db23dca783c33453918f2f34c24fd0eeb0` và cấp quyền thực thi riêng M2d1a trong lượt sau. Các câu "chưa code/chưa tạo branch" ở phần bàn giao plan phía trên là snapshot trước quyền thực thi; checkpoint này ghi trạng thái mới, không phải gate1a PASS.

- Đã tạo branch `feature/m2d-payment-jobs-routes-ui` từ `52a5c1b1aace9ae376e0ff5fb37803a52d8dfa75`; HEAD giữ nguyên, không stage/commit/push. Plan pin khớp trước khi ghi. Docker chỉ exec verify project `cbcancelapiverify20261030a`; app env trả `1 / test / cinema_booking_test`. Expected UUID lấy từ hồ sơ HANDOFF: `ac980b57-d44b-11f1-bed6-eea7761b6d84`; baseline và mọi integration case đều đi qua fixture guard identity trước DML. Không DB query ngoài fixture, lifecycle, cleanup residue hoặc kill session.
- File đã sửa ở checkpoint: `app/Models/PaymentTransaction.php`, `app/Services/Payment/PaymentService.php`, `tests/Integration/Payment/PaymentServiceStartAttemptTest.php` và file plan này. Creating→succeeded/failed nhận IPN sớm; response create không downgrade. Mốc120s dùng DateTime đủ microsecond thay trừ getTimestamp(). Chưa sửa URL/F1/close-attempt/race, chưa bắt đầu1b.

Prefix lệnh PHPUnit thực tế (PowerShell):

```powershell
docker compose -f compose.verify.yaml -p cbcancelapiverify20261030a exec -T -e CINEMA_VERIFY_SERVER_UUID=ac980b57-d44b-11f1-bed6-eea7761b6d84 app vendor/bin/phpunit --colors=never
```

Mỗi dòng dưới thêm `--filter <filter>` và file `tests/Integration/Payment/PaymentServiceStartAttemptTest.php` vào prefix trên; không chạy đồng thời suite.

| Lệnh/filter | Exit | Output thật và invariant |
|---|---:|---|
| `testStartAttemptCreatesPendingWithRedirectUrl` baseline trước sửa | 0 | `OK (1 test, 20 assertions)` |
| `testCreatingCaptureBeforeCreateResponseIsNotDowngraded\|testCreatingFailureBeforeCreateResponseStaysFailed\|testCreateUnknownAfterEarlyCaptureDoesNotDowngradeSucceeded` RED trước sửa transition | 1 | `Tests: 3, Assertions: 33, Failures: 3.` Callback trên creating bị INCONSISTENT_STATE: "Không ghi nhận được capture." / "Outcome/trạng thái attempt chưa hỗ trợ." Assertion ngoài catch gateway nên không bị nuốt; không phải lỗi harness. |
| Cùng filter earlyIPN sau sửa | 0 | `OK (3 tests, 54 assertions)` |
| `testNewAttemptRequiresFull120SecondsAtMicrosecondPrecision` RED trước sửa phép so | 1 | `Tests: 2, Assertions: 24, Failures: 1.` Dataset119.999999s không ném PAYMENT_WINDOW_TOO_SHORT; dataset120s đạt. Clock fixture xác nhận microsecond=500000. |
| Cùng filter boundary sau sửa | 0 | `OK (2 tests, 25 assertions)` |

**Phát sinh cần duyệt trước khi sửa tiếp:** manifest11path thiếu `app/Services/Payment/PaymentGatewayRegistry.php`. Secret ký fake nằm trong fakeConfig của registry; testOverrides thay adapter bằng double, nên service không thể gọi FakeGateway::verifyPaymentLink trên adapter đó hay tự lấy secret từ nguồn env khác. Đề xuất thêm đúng path registry (11→12), method `verifyFakePaymentLink(array $query):array{merchantRef:string,amountVnd:int}` dùng fakeConfig tin cậy và guard fake enabled hiện có, bỏ qua testOverrides chỉ ở bước xác minh link; PaymentService vẫn gọi gateway double/adapter đúng một lần. Test HMAC/unit ở FakeGatewayTest và URL integration ở StartAttemptTest đã thuộc manifest, không cần thêm path test khác. Chưa ghi registry; đã hỏi người dùng và dừng sửa production theo ranh giới manifest. Nếu giữ11path, cần Opus sửa thiết kế trước khi tiếp tục, không thêm constructor option hoặc bypass chữ ký để lách scope.

**Chưa kiểm/đang còn việc:** URL slice; F1/U1; close-attempt expiry/cancel/mismatch/confirm; P07 2/10worker + expiry↔IPN; F2 mutation; regression Payment/Booking/Hold/FakeGatewayTest/SchedulerCliTest; full suite2lần liên tiếp; lint/hash host-container mọi PHP; graphify update. Chưa có gate1a PASS, review độc lập hay commit/official close. TASKS/HANDOFF ngoài quyền ghi và được giữ nguyên.

### Tiếp tục sau duyệt registry — checkpoint cleanup F2

- Người dùng đã duyệt registry và unit test trực tiếp khi cần; manifest M2d1a hiện13path (12PHP+plan), không đổi forProvider/enabledProviders. Đã thêm unit guard disabled/production + config secret/override, nên dùng quyền13path. Writer vẫn Codex, chưa stage/commit/push, chưa1b.
- URL:9ca external/path/ref/amount/signature/array/extra/fragment/duplicate đỏ vì pending thay unknown, ca hợp lệ đạt. Sau sửa HMAC/binding qua registry và helper fake, startAttempt+FakeGatewayTest+RegistryTest GREEN57/452; chỉ gọi create1lần, không trả/lộ secret.
- F1/U1: lần RED đầu6error INCONSISTENT_STATE là lỗi business thật; đã tăng độ rõ của test và chạy RED lại trước sửa:6failure vì captured_amount_vnd NULL thay150000. GREEN6/222; cả pending/terminal, missing/same_count/empty; ghếB/bookingB giữ nguyên, không refund.
- Close attempts: RED10case/8failure vì attempt còn creating/pending/unknown thay expired; GREEN10/231. Lock toàn bộ attempts theoID trước ghế/review, common expiry khóa toàn tập due bookings/attempts trước vòngrelease. Không có query/reconciler.
- Worker expiry self-check1/21; race baseline3/114 gồm2/10worker và expiry↔IPN. Worker trả reviewId/refundId thật; kiểm data_locks trước mutex và queryPROCESSLIST theo connectionIDs trước DELETE.

| Lượt chạy tiếp theo (prefix PHPUnit như trên, trừ lint/mutation) | Exit | Output thật |
|---|---:|---|
| url_RED | 1 | Tests: 10, Assertions: 122, Failures: 9. |
| url_GREEN | 0 | OK (57 tests, 452 assertions) |
| integrity_RED | 1 | Tests: 6, Assertions: 78, Errors: 6. |
| integrity_RED_money_assertion | 1 | Tests: 6, Assertions: 90, Failures: 6. |
| integrity_GREEN | 0 | OK (6 tests, 222 assertions) |
| close_attempts_RED | 1 | Tests: 10, Assertions: 151, Failures: 8. |
| close_attempts_GREEN | 0 | OK (10 tests, 231 assertions) |
| expiry_worker_selfcheck | 0 | OK (1 test, 21 assertions) |
| race_harness_baseline_GREEN | 0 | OK (3 tests, 114 assertions) |
| F2_mutation_RED | 0 | Tests: 1, Assertions: 15, Failures: 2.; MUTATION_PHPUNIT_EXIT=1; F2_BYTE_HASH_RESTORED=True |
| lint_hash_checkpoint | 0 | PHP_LINT=12/12; HOST_CONTAINER_SHA256=12/12 |

- **F2 mutation:** INSERT notification được đưa trước mutex. Assertion bắt đúng3GRANTED locks thay0; nhưng có thêm1failure cleanupBlocked do harness chờ MySQL session kết thúc trong khi coordinator vẫn giữ mutex. PHPUnit exit1 (1test/15assertions/2failures), orchestrator exit0 chỉ vì RED được quan sát và finally khôi phục thành công; **F2_BYTE_HASH_RESTORED=True**, không gọi đó là testGREEN.
- Đã sửa harness trong đúng path test: sau khi worker process thoát, rollback transaction coordinator sở hữu để nhả mutex **trước** chờ server session kết thúc; chưa DELETE gì thêm. Không sửa Auth/Hold fixture guard, không kill MySQLsession. Chưa chạy DBtest lại vì mutation để lại bộ fixture cần duyệtcleanup riêng.
- Artifact `/tmp/paymentapplyrace-46d24487799e/job_expiry.json` đọc file-only xác nhận **showtime_id=23509**. Đã hỏi người dùng duyệt dọn duy nhất fixture này theo identity/prefix/FK/ownership, giữ residue khác; đang chờ, không tự cleanup. Sau duyệt cần precheck, cleanup owned, xác nhận sạch rồi chạy lại mutationF2 và GREEN phục hồi trước regression/fullsuite.
- Lint12PHP + hashhost/container12/12 đạt ở checkpoint sau sửa harness (không phải verification cuối). gitdiff--check scope không báo lỗi. Graphify CLI không có trong PATH; interpreter ghi ởgraphify-out/.graphify_python không truy cập được; fallback python-B-mgraphifyupdate. báo No module named graphify. Không cài, không claim graph đãupdate.
- **Còn việc bắt buộc:** cleanup được duyệt; F2 RED đúng assertion và không cleanupBlocked + GREEN sau phục hồi; regressionPayment/Booking/Hold/FakeGatewayTest/SchedulerCliTest2job; fullsuite2lần liên tiếp cùng số; lint/hash cuối và postflight. Chưa gate1aPASS, chưareviewđộc lập, chưacommit/officialclose. TASKS/HANDOFF không ghi.

#### Lệnh thật của các slice tiếp tục

- **url_RED:** `docker compose -f compose.verify.yaml -p cbcancelapiverify20261030a exec -T -e CINEMA_VERIFY_SERVER_UUID=ac980b57-d44b-11f1-bed6-eea7761b6d84 app vendor/bin/phpunit --colors=never --filter testUntrustedFakeCreateUrlBecomesUnknownWithoutRedirect tests/Integration/Payment/PaymentServiceStartAttemptTest.php`
- **url_GREEN:** `docker compose -f compose.verify.yaml -p cbcancelapiverify20261030a exec -T -e CINEMA_VERIFY_SERVER_UUID=ac980b57-d44b-11f1-bed6-eea7761b6d84 app vendor/bin/phpunit --colors=never tests/Integration/Payment/PaymentServiceStartAttemptTest.php tests/Unit/Payment/FakeGatewayTest.php tests/Unit/Payment/PaymentGatewayRegistryTest.php`
- **integrity_RED:** `docker compose -f compose.verify.yaml -p cbcancelapiverify20261030a exec -T -e CINEMA_VERIFY_SERVER_UUID=ac980b57-d44b-11f1-bed6-eea7761b6d84 app vendor/bin/phpunit --colors=never --filter testAllocationMismatchPreservesCaptureAndCreatesIntegrityReview tests/Integration/Payment/PaymentServiceApplyVerifiedTest.php`
- **integrity_RED_money_assertion:** `docker compose -f compose.verify.yaml -p cbcancelapiverify20261030a exec -T -e CINEMA_VERIFY_SERVER_UUID=ac980b57-d44b-11f1-bed6-eea7761b6d84 app vendor/bin/phpunit --colors=never --filter testAllocationMismatchPreservesCaptureAndCreatesIntegrityReview tests/Integration/Payment/PaymentServiceApplyVerifiedTest.php`
- **integrity_GREEN:** `docker compose -f compose.verify.yaml -p cbcancelapiverify20261030a exec -T -e CINEMA_VERIFY_SERVER_UUID=ac980b57-d44b-11f1-bed6-eea7761b6d84 app vendor/bin/phpunit --colors=never --filter testAllocationMismatchPreservesCaptureAndCreatesIntegrityReview tests/Integration/Payment/PaymentServiceApplyVerifiedTest.php`
- **close_attempts_RED:** `docker compose -f compose.verify.yaml -p cbcancelapiverify20261030a exec -T -e CINEMA_VERIFY_SERVER_UUID=ac980b57-d44b-11f1-bed6-eea7761b6d84 app vendor/bin/phpunit --colors=never --filter 'testAmountMismatchClosesOther\|testTerminalWinnerCloses\|testClosedLoserCapture\|testIntegrityMismatchCloses\|testCancelCloses\|testExpirySchedules\|testStaleExpiryDoesNotClose' tests/Integration/Payment/PaymentServiceApplyVerifiedTest.php`
- **close_attempts_GREEN:** `docker compose -f compose.verify.yaml -p cbcancelapiverify20261030a exec -T -e CINEMA_VERIFY_SERVER_UUID=ac980b57-d44b-11f1-bed6-eea7761b6d84 app vendor/bin/phpunit --colors=never --filter 'testAmountMismatchClosesOther\|testTerminalWinnerCloses\|testClosedLoserCapture\|testIntegrityMismatchCloses\|testCancelCloses\|testExpirySchedules\|testStaleExpiryDoesNotClose' tests/Integration/Payment/PaymentServiceApplyVerifiedTest.php`
- **expiry_worker_selfcheck:** `docker compose -f compose.verify.yaml -p cbcancelapiverify20261030a exec -T -e CINEMA_VERIFY_SERVER_UUID=ac980b57-d44b-11f1-bed6-eea7761b6d84 app vendor/bin/phpunit --colors=never --filter testExpiryWorkerActionUsesRealBookingService tests/Integration/Payment/PaymentServiceApplyVerifiedTest.php`
- **race_harness_baseline_GREEN:** `docker compose -f compose.verify.yaml -p cbcancelapiverify20261030a exec -T -e CINEMA_VERIFY_SERVER_UUID=ac980b57-d44b-11f1-bed6-eea7761b6d84 app vendor/bin/phpunit --colors=never --filter 'testExpiryAndCapturedIpnRaceReadsClockAfterMutex\|testTenConcurrentCapturedNotificationsIssueOneTicketSetAndOutbox' tests/Integration/Payment/PaymentServiceApplyVerifiedTest.php`

## Bàn giao thực thi M2d1a — trạng thái cuối 16/11/2026

**Writer: Codex, không phải Sol. Runtime không công bố model ID cụ thể; không tự suy đoán tên model.** Một writer, không dispatch sub-agent. Đã dùng hướng dẫn skill TDD, run-tests, verification-before-completion; harness thực chạy là PHPUnit và payment_apply_worker.php. Chưa review độc lập, chưa commit hay official close. Dừng tại gate1a; không QueryResult/reconciler/read service/routes/UI của1b/2/3. TASKS/HANDOFF ngoài quyền ghi, giữ nguyên.

**File đã đổi:** đúng13path trong manifest M2d1a (12PHP+plan). Registry và RegistryTest là hai path được người dùng duyệt bổ sung11→13; guard production/disabled dùng cấu hình tin cậy, không xuất secret, không dùng testOverrides để kiểm chữ ký; forProvider/enabledProviders giữ hành vi. Các thay đổi AGENTS.md/docs/ai-tooling.md và untracked legacy có trước được bảo toàn.

### F2 và cleanup23509 — đã giải quyết

- Lần mutation đầu: PHPUnit exit1, `Tests: 1, Assertions: 15, Failures: 2.` Một failure đúng invariant (3 GRANTED locks trước mutex thay0); failure còn lại cleanupBlocked do coordinator còn giữ mutex khi chờ server session kết thúc. Không tính đó là RED sạch. Production được finally khôi phục byte/hash; fixture23509 còn lại được báo và xin phép riêng.
- Được duyệt cleanup duy nhất23509. Preflight và cleanup đều exit0: `IDENTITY_GUARD=PASS`, `WORKERS=0; MYSQL_SESSIONS=0`, `TEST_PREFIX=PASS; EXTERNAL_FK_ROWS=0`. Kiểm metadata mọi FK inbound và ownership trước DELETE, dùng guard/deleteOwned hiện có, kiểm baseline ngoài fixture trước commit. Không kill session, không sửa guard, không dọn residue khác.
- Harness sửa trong PaymentServiceApplyVerifiedTest.php: khi worker process đã thoát, coordinator rollback transaction của mình để nhả mutex trước chờ MySQL session biến mất; sau đó mới cleanup. Chờ session trong khi còn giữ mutex khiến disconnect chưa được server xử lý.
- Trước mutation và sau finally SHA256 PaymentService.php cùng `31cbb9d4b2d128e918fe3a3621060093dab37b10bdd81c657b9fe2938f01a9e1`; xác nhận byte khôi phục. Artifact `/tmp/paymentapplyrace-46d24487799e/job_expiry.json` xác nhận23509.

| Bảng fixture | Trước cleanup | Sau cleanup |
|---|---:|---:|
| refunds | 0 | 0 |
| payment_reviews | 0 | 0 |
| payment_notifications | 0 | 0 |
| payment_transactions | 1 | 0 |
| tickets | 0 | 0 |
| outbox_messages | 0 | 0 |
| booking_access_tokens | 0 | 0 |
| bookings | 1 | 0 |
| booking_items | 1 | 0 |
| booking_concessions | 0 | 0 |
| idempotency_keys | 0 | 0 |
| showtime_seats | 10 | 0 |
| seat_holds | 1 | 0 |
| showtimes | 1 | 0 |
| rooms | 1 | 0 |
| cinemas | 1 | 0 |
| seat_types | 1 | 0 |
| seats | 10 | 0 |
| movies | 1 | 0 |
| users | 1 | 0 |
| user_roles | 1 | 0 |
| user_sessions | 1 | 0 |
| auth_rate_limits | 0 | 0 |

Cleanup output: `CLEANUP_23509=PASS; OUTSIDE_FIXTURE_UNCHANGED`. Sau sửa harness chạy lại mutation F2 trên test `testExpiryAndCapturedIpnRaceReadsClockAfterMutex`: PHPUnit exit1, `Tests: 1, Assertions: 15, Failures: 1.` Chỉ assertion3-vs0 đúng invariant, không cleanupBlocked, teardown baseline đạt, không residue. Orchestrator exit0 do quan sát đúng RED và khôi phục; `F2_BYTE_HASH_RESTORED=True`. Không coi orchestrator0 là PHPUnit GREEN.

### Verification cuối — lệnh, exit và output thật

Prefix PHPUnit đúng verify stack/UUID như checkpoint trên. Các RED/GREEN earlyIPN,120s,URL,F1,close đã ghi cả lệnh/filter và output ở trên; đều RED trên production chưa sửa tương ứng, không lấy lỗi setup/harness làm bằng chứng. P07 2/10worker dùng barrier và lock-wait thật; F2 mutation chứng minh assertion khóa không pass vô nghĩa.

| Lệnh sau prefix PHPUnit | Exit | Output thật |
|---|---:|---|
| `--filter 'testExpiryAndCapturedIpnRaceReadsClockAfterMutex\|testTenConcurrentCapturedNotificationsIssueOneTicketSetAndOutbox\|testApplyVerifiedConcurrentWithStartAttemptNoDeadlock' tests/Integration/Payment/PaymentServiceApplyVerifiedTest.php` (nhóm sau khôi phục,4case) | 0 | `OK (4 tests, 136 assertions)` |
| `--display-skipped --display-warnings --display-deprecations --display-incomplete tests/Integration/Payment/ tests/Integration/Booking/ tests/Integration/Hold/ tests/Unit/Payment/FakeGatewayTest.php tests/Unit/Payment/PaymentGatewayRegistryTest.php` | 0 | `OK (316 tests, 7196 assertions)`; `Time: 02:51.404` |
| `--display-skipped --display-warnings --display-deprecations --display-incomplete` (default full suite lần1) | 0 | `OK (1984 tests, 29147 assertions)`; `Time: 05:48.571, Memory: 64.00 MB` |
| Cùng lệnh default full suite lần2, liên tiếp trong cùng PowerShell loop | 0 | `OK (1984 tests, 29147 assertions)`; `Time: 05:53.248, Memory: 64.00 MB` |

Hai full suite không có source mutation/test xen giữa; `FULL_SUITE_1_CODE_HASH_UNCHANGED=12/12`, `FULL_SUITE_2_CODE_HASH_UNCHANGED=12/12`, `TWO_CONSECUTIVE_FULL_SUITES_MATCH=TRUE`; outer script exit0. Không PREFLIGHT_BLOCKED, không summary skipped/warnings/deprecations/incomplete. Regression bao gồm SchedulerCliTest trong Hold/, scheduler vẫn2job, chưa đăng ký reconcile.

Lint/hash cuối: với từng path PHP trong manifest, chạy `docker compose -f compose.verify.yaml -p cbcancelapiverify20261030a exec -T app sh -c 'php -l "$1" && sha256sum "$1"' sh <path>`, đối chiếu `Get-FileHash -Algorithm SHA256` trên host. Exit0, `PHP_LINT=12/12; HOST_CONTAINER_SHA256=12/12`; tất cả `No syntax errors detected`.

Graphify: CLI không PATH; interpreter lưu trong graphify-out/.graphify_python chạy `-B -m graphify update .` thành công exit0 sau sandbox fallback. Output: `Updating code graph in . (no LLM needed)...`, re-extract11/279 scanned files, `Rebuilt: 4560 nodes, 14665 edges, 167 communities`, `Code graph updated.` Không cài package, không semantic extraction/label LLM; nhãn community cũ được công cụ cảnh báo và giữ cho lượt khác.

**Chưa kiểm / rủi ro:** chưa source review độc lập; chưa HTTP/browser/demo (batch2/3), chưa QueryResult/reconcile/lease/takeover (batch1b). F1 lỗi markSold bất thường/issuer/SQL vẫn rollback toàn bộ theo S3 đã chốt, không mở policy khác. Sự cố harness F2 đầu tiên và cleanup có thật được ghi đầy đủ, không bỏ khỏi báo cáo. Không dùng các kết quả này để tuyên bố cả M2d hoàn tất. Cần reviewer phiên mới; writer này không làm reviewer độc lập của chính diff.

Postflight: git diff --check exit0; plan untracked kiểm riêng không trailing whitespace. Index rỗng; branch feature/m2d-payment-jobs-routes-ui, HEAD 52a5c1b1aace9ae376e0ff5fb37803a52d8dfa75. Hash AGENTS.md, docs/ai-tooling.md, TASKS.md, HANDOFF.md khớp snapshot bảo vệ trước thực thi. Không stage/commit/push. Manifest13path:12PHP đã sửa và plan untracked; các dirty/untracked ngoài manifest giữ nguyên.

## Sửa finding P2 M2d1a — 17/11/2026

Người dùng yêu cầu sửa sau review độc lập CHANGES_REQUESTED (1 finding P2, Opus xác minh), giữ manifest13path. Phiên này chuyển sang writer theo quyền sửa và verification rõ ràng của người dùng; không tự review độc lập lại chính bản sửa, không C1/C2/commit. Chỉ sửa thêm PaymentService, hai integration test, payment_apply_worker và plan; TASKS/HANDOFF ngoài quyền ghi.

**Policy:** applyCreateResult cold-read attempt→booking để lấy ID, rồi tx showtime→DB UTC_TIMESTAMP(6) mới→booking→toàn bộ attempts ID tăng. Chỉ attempt creating mới áp result. Accepted chỉ encrypt/markPending/trả URL khi booking pending_payment và now nhỏ hơn cả expires_at, sales_close_at. Khi booking đóng/quá hạn, chọn closeActive: local expired + reconciliation_state=pending + next_reconcile_at=now, giữ merchant_ref để đối soát D3/D4; không tự coi provider chưa thu. Không cấp vé, không release ghế hoặc đổi booking trong phase response; expiry/capture handler tiếp tục sở hữu các việc đó. Model vẫn WHERE status='creating'; gateway vẫn ngoài transaction. Attempt terminal được giữ nguyên và không encrypt response muộn.

**Harness/seam:** public startAttempt thật; action start_attempt_delayed_create trong worker hiện có dùng gateway double barrier sau commit creating, trước response. Coordinator đợi ready ở gateway rồi khóa showtime, tự kiểm creating đã commit/ciphertext NULL, mới nhả barrier. Cùng data_lock_waits kiểm RECORD/PRIMARY đúng showtime/coordinator và data_locks không GRANTED trên payment tables trước nhả mutex. Cleanup vẫn nhả mutex trước chờ server session; giữ lỗi assertion gốc, fail-closed khi process/session chưa hết. Không thêm private-method reflection hoặc test seam production.

**Preflight:** branch feature/m2d-payment-jobs-routes-ui, HEAD52a5c1b1aace9ae376e0ff5fb37803a52d8dfa75; project cbcancelapiverify20261030a, compose.verify.yaml, app env1/test/cinema_booking_test; DB cinema_app@%, MySQL8.4.11, UUIDac980b57-d44b-11f1-bed6-eea7761b6d84 đối chiếu HANDOFF, active VIP type1; FIXTURE_RESIDUE=0, OPEN_OTHER_SESSIONS=0. Không lifecycle/migration/seed. Docker bị sandbox chặn pipe ở lần đầu; chạy lại ngoài sandbox theo quyền verification, không đổi stack.

Prefix lệnh PHPUnit các dòng dưới: `docker compose -f compose.verify.yaml -p cbcancelapiverify20261030a exec -T -e CINEMA_VERIFY_SERVER_UUID=ac980b57-d44b-11f1-bed6-eea7761b6d84 app vendor/bin/phpunit --colors=never`.

| Bước / arguments nối prefix | Exit | Output thật |
|---|---:|---|
| RED `--filter testCreateResultWaitsForShowtimeWithoutHoldingPaymentLocks tests/Integration/Payment/PaymentServiceApplyVerifiedTest.php` trên production chưa sửa | 1 | `Tests: 1, Assertions: 13, Failures: 1.` Assertion `Chưa thấy đủ 1 worker chờ khóa hàng showtimes.`; không setup/cleanup error. |
| GREEN cùng lệnh sau sửa lock | 0 | `OK (1 test, 20 assertions)` |
| RED `--filter testAcceptedCreateResultForClosedBookingNeverStoresOrReturnsUrl tests/Integration/Payment/PaymentServiceStartAttemptTest.php` sau sửa lock, trước guard booking | 1 | `Tests: 4, Assertions: 44, Failures: 4.` Cả expired/cancelled/booking_deadline/sales_deadline đều trả URL muộn thay NULL. |
| GREEN `--filter 'testAcceptedCreateResultForClosedBookingNeverStoresOrReturnsUrl\|testCreatingCaptureBeforeCreateResponseIsNotDowngraded\|testCreatingFailureBeforeCreateResponseStaysFailed\|testCreateUnknownAfterEarlyCaptureDoesNotDowngradeSucceeded' tests/Integration/Payment/PaymentServiceStartAttemptTest.php` | 0 | `OK (7 tests, 129 assertions)`; kiểm ciphertext NULL và close/reconcile metadata. |
| GREEN mutex lại sau guard, cùng lệnh đầu | 0 | `OK (1 test, 20 assertions)` |

Regression với `--display-skipped --display-warnings --display-deprecations --display-incomplete` và từng directory riêng, nối prefix trên; cả4process exit0, không summary skipped/warnings/deprecations/incomplete:

| Directory | Output thật |
|---|---|
| tests/Integration/Payment | `OK (87 tests, 1910 assertions)` |
| tests/Unit/Payment | `OK (31 tests, 71 assertions)` |
| tests/Integration/Booking | `OK (87 tests, 2558 assertions)` |
| tests/Integration/Hold | `OK (116 tests, 2752 assertions)` |

Lint12PHP qua PHP_BINARY -l trong app và hash_file('sha256', path), so từng hash với Get-FileHash host: exit0, `PHP_LINT=12/12; HOST_CONTAINER_SHA256=12/12`. Graph AST cập nhật bằng interpreter lưu ở graphify-out/.graphify_python, `-B -m graphify update .`, exit0: re-extract4/279, `Rebuilt: 4574 nodes, 14716 edges, 164 communities`, `Code graph updated.` Không semantic extraction/LLM; không chạy graphify label theo gợi ý công cụ.

**Hai full suite mặc định liên tiếp:** cùng prefix và `--display-skipped --display-warnings --display-deprecations --display-incomplete`, không filter/directory (phpunit.xml loại destructive). Cùng một PowerShell loop, không PHP mutation hoặc test xen giữa. Sau mỗi run, loop đối chiếu SHA256 toàn12PHP với snapshot trước run1; chỉ chạy run2 khi run1 exit0 và có summary OK sạch, chỉ báo MATCH khi cả hai summary giống hệt.

| Run | Exit | Output thật |
|---|---:|---|
| 1 | 0 | `OK (1989 tests, 29242 assertions)`; `Time: 05:59.744, Memory: 64.00 MB` |
| 2 | 0 | `OK (1989 tests, 29242 assertions)`; `Time: 05:59.220, Memory: 64.00 MB` |

`FULL_SUITE_1_CODE_HASH_UNCHANGED=12/12; FULL_SUITE_2_CODE_HASH_UNCHANGED=12/12; TWO_CONSECUTIVE_FULL_SUITES_MATCH=TRUE`; outer process exit0. Không summary skipped/warnings/deprecations/incomplete. Những dòng fault/seed guard là output các test có sẵn của default suite, không phải agent tự chạy lifecycle/migrate/seed riêng.

**Postflight:** cùng UUID/DB verify, `FIXTURE_RESIDUE=0; OPEN_OTHER_SESSIONS=0`; compose top app chỉ Apache/logger, không worker PHP. Không cần cleanup residue riêng. Hash21file ngoài phạm vi (AGENTS, ai-tooling, TASKS, HANDOFF và untracked legacy) khớp đầu lượt. Branch/HEAD và index giữ nguyên, không stage/commit/push. git diff --check theo manifest và kiểm whitespace plan untracked được chạy riêng. Hash13path cuối xuất trong báo cáo để reviewer so lại; 8PHP còn lại giữ hash đầu lượt, 4PHP + plan đổi ở lần sửa P2 này.

**Bàn giao:** implementation và verification P2 đã thực hiện; chờ reviewer phiên mới so lại bản sửa, chưa có source verdict độc lập mới, chưa C1/C2/commit/official close. Không bắt đầu M2d1b/2/3; không HTTP/browser verification. Cơ chế dùng thật: receiving-code-review, tdd, run-tests, verification-before-completion; test harness PHPUnit + payment_apply_worker gateway-stage barrier và MySQL lock evidence; AST graph update. Không sub-agent trong lượt sửa, không plugin/hook Ponytail runtime.

## Thực thi M2d1b — 17/11/2026, writer Codex

Quyền lượt mới: chỉ 14 path manifest1b, Git read-only, chỉ exec verify stack `cbcancelapiverify20261030a`; DB chỉ qua test/fixture `cinema_booking_test`. Không ghi TASKS/HANDOFF, không lifecycle/migration/seed/cleanup residue/kill session, không stage/commit/push hoặc bắt đầu M2d2. Nền `abb17d012668e9308cba034f6a99c75f984a48a7`, branch `feature/m2d-payment-jobs-routes-ui`; M2d1a đã re-review độc lập PASS và C1/C2 theo HANDOFF Phiên64.

**Kế hoạch thực thi theo seam đã được người dùng duyệt:** contracts QueryResult/PaymentQuery → applyVerified union dùng pipeline tiền hiện có → reconciler claim/commit/query/apply + owner fencing/U4 → CLI/scheduler → barriers/race/fault → regression/full suite liên tiếp/lint/hash/AST. Không thêm read service/controller/replayAttempt hoặc fake ledger. Test harness thực tế là PHPUnit và `payment_apply_worker.php`; adapter doubles chỉ thay biên gateway qua registry testOverrides. Các seam query/reconciler/CLI ban đầu có no-op để RED kiểm assertion nghiệp vụ, không dùng thiếu class/type error làm bằng chứng.

**Preflight mới:** HEAD/branch khớp; Docker exec trong sandbox bị chặn pipe, chạy lại đúng verify stack ngoài sandbox theo quyền đã cấp. Env `1/test/cinema_booking_test`; baseline early creating IPN exit0 `OK (1 test, 19 assertions)` qua fixture guard UUID `ac980b57-d44b-11f1-bed6-eea7761b6d84`, account/version/DB và teardown so toàn row. Hash29file ngoài phạm vi được chụp để kiểm postflight.

Prefix PHPUnit dưới đây: `docker compose -f compose.verify.yaml -p cbcancelapiverify20261030a exec -T -e CINEMA_VERIFY_SERVER_UUID=ac980b57-d44b-11f1-bed6-eea7761b6d84 app vendor/bin/phpunit --colors=never`.

| Slice | RED thật trước logic tương ứng | GREEN mới |
|---|---|---|
| QueryResult validation | exit1 `Tests: 3, Assertions: 3, Failures: 3.` Không ném InvalidArgumentException cho zero amount/noncaptured amount/unknown status. | exit0 `OK (3 tests, 3 assertions)` |
| Query captured vào pipeline | exit1 `Tests: 1, Assertions: 12, Failures: 1.` expected confirmed, actual ignored trên union no-op. | exit0 `OK (1 test, 21 assertions)` |
| Reconciler stale creating | exit1 `Tests: 1, Assertions: 11, Failures: 1.` queried expected1, actual0 trên run no-op. | exit0 `OK (1 test, 17 assertions)` |
| CLI/scheduler | exit1 `Tests: 2, Assertions: 31, Failures: 2.` CLI invalid args trả0 thay2; scheduler thiếu job3. | exit0 `OK (4 tests, 87 assertions)` |

**Checkpoint mở rộng:** reconciler25case exit0 `OK (25 tests, 369 assertions)`; sau thêm fault1213/1205/commit/rollback, requery30s và horizon24h đủ microsecond: exit0 `OK (36 tests, 527 assertions)`. Hai race claim thật (same attempt chỉ1query và claim↔IPN mutex/payment lock) exit0 `OK (2 tests, 50 assertions)`.

**Lỗi test/harness được phân biệt:** cancel đã clear lease nên response query của owner cũ phải bị fence; assertion mong capture ngay từ owner cũ là expectation sai, không sửa production để bỏ fencing. Test được đổi để xác minh owner cũ không ghi, rồi fresh claim cùng ref phục hồi late capture. Một lượt retry fresh worker dùng nhầm action delayed-query với startup mutex nên timeout readiness: exit1 `Tests: 3, Assertions: 74, Failures: 1.`, không cleanup error; đây là harness failure, không tính RED nghiệp vụ. Đổi fresh action thành reconcile_once; các query-stage interleaving/takeover còn lại đã đạt ở lượt đó. Kết quả sau chỉnh và các gate còn lại sẽ ghi tiếp dưới đây.

### Checkpoint sau sửa diagnostic và khi tiếp tục — chưa gate1b

- Query-stage sau sửa fresh action: exit0 `OK (3 tests, 81 assertions)` — cancel fence response cũ rồi fresh claim phục hồi late capture; NOWAIT/IPN trước pending response; hai process takeover với worker cũ không ghi/xóa lease mới.
- Budget mutex RED mới: exit1 `Tests: 1, Assertions: 18, Failures: 1.`, worker mất8624.97924ms với budget6s, expected<6500ms. Sau giới hạn session innodb_lock_wait_timeout theo budget và phục hồi setting trước nghiệp vụ/commit: exit0 `OK (1 test, 21 assertions)`. Không sửa server/global config.
- Budget hết sau claim RED mới: exit1 `Tests: 1, Assertions: 13, Failures: 1.`, last_queried_at có giá trị dù không gọi query. Sau tách queryAttempted khi defer do budget: exit0 `OK (1 test, 15 assertions)`, không audit/last_queried giả và không giữ lease.
- Query qua U1/mismatch: exit0 `OK (2 tests, 34 assertions)` — giữ captured thật, U1 manual_review không refund; mismatch dùng75001 observed và đúng1 compensation requested.
- Lint checkpoint trước các thay đổi diagnostic mới nhất: exit0 `PHP_LINT=13/13`; git diff --check manifest sạch. Đây chưa phải lint cuối. Graphify query đã chạy được qua Python3.12 ngoài sandbox (AST graph4574node); AST update chưa chạy.

**Diagnostic baseline và quyền bổ sung:** test mới đã giả định sai toàn DB rỗng; chạy exit1 ở assertion showtimes10≠0. Probe chỉ đọc qua fixture ghi `M2D1B_BASELINE={"showtimes":10,"bookings":2,"payment_transactions":0,"payment_notifications":0,"payment_reviews":0,"refunds":0,"tickets":0,"holdtest_showtimes":0,"holdtest_movies":0}`. Các teardown trước đó so toàn row với baseline và đạt; không cleanup dữ liệu có sẵn. Người dùng duyệt sửa riêng assertion trong PaymentReconcilerTest (thuộc manifest), yêu cầu không quét processlist toàn cục, chỉ kiểm worker/session theo connection ID đã ghi; phải xuất id/status/payment/reconciliation metadata hai booking và fail-closed trước DML nếu job có thể đụng attempt ngoài fixture.

Đã sửa source diagnostic thành `testVerifyFixtureBaselineHasNoOwnedResidue`, giữ guard identity/cleanup hiện có; bỏ assertion processlist toàn cục. Harness race vẫn kiểm PROCESSLIST theo đúng connection IDs do worker tạo. ReconcilerTest setUp chặn baseline có payment_transactions ngoài fixture trước DML; worker race chặn attempts không thuộc showtimes fixture; SchedulerCliTest chặn payment candidates và due hold/booking ngoài fixture trước exec. Diagnostic đã thêm SELECT chỉ đọc để xuất hai booking; **chưa có output id/status mới để báo**, không suy đoán từ tổng2.

**Runtime đang chặn:** lệnh diagnostic sau sửa chưa chạy do automatic approval review hết quota (không phải kết luận unsafe). Khi người dùng yêu cầu tiếp tục, biến prefix lưu ở runtime cũ đã mất nên một lệnh bị tạo sai `undefinedvendor/...`; automatic review chặn trước thực thi. Đã sửa thành lệnh Docker literal đúng stack, review cho chạy nhưng Docker trả exit1 `service "app" is not running`. Không tự up/down/build vì quyền chỉ exec. Đã hỏi người dùng khởi động lại stack hoặc duyệt riêng `docker compose -f compose.verify.yaml -p cbcancelapiverify20261030a up -d app db` (không build/down). Chưa F2 mutation, chưa regression đầy đủ, chưa hai full suite liên tiếp, chưa lint/hash host-container cuối hoặc gate1b. Git vẫn HEAD abb17d0, không mutation, chưa M2d2. TASKS/HANDOFF ngoài quyền ghi nên checkpoint nằm tại plan này.

**Kiểm độc lập trong lúc app dừng:** git diff --check manifest exit0, index rỗng. AST-only `py -3.12 -B -m graphify update .` exit0: re-extract12/282, `Rebuilt: 4683 nodes, 15143 edges, 159 communities`, `Code graph updated`; không semantic extraction, không chạy label theo gợi ý CLI. Config scheduler là data file nên extractor báo không symbol, không phải lint failure. Sau checkpoint lint13/13 trước đó chỉ chỉnh thêm source/diagnostic như mô tả, vì vậy vẫn phải lint/hash lại trong container khi stack sẵn sàng. Chưa có source review độc lập M2d1b; writer không tự nhận reviewer của chính diff.

### Tiếp tục sau khi người dùng start lại stack — runtime mới

Người dùng đã tự `docker compose start` (không build/down/tạo container mới). Agent chỉ xác nhận `ps`: app Up, db Up(healthy); env1/test/cinema_booking_test. Lệnh diagnostic qua fixture guard expectedUUID ac980b57-d44b-11f1-bed6-eea7761b6d84 exit0 `OK (1 test, 21 assertions)`, account cinema_app@%, MySQL8.4.11, DB/UUID khớp. Không agent lifecycle hoặc cleanup residue.

**Baseline đã xác minh:** 10showtimes/2bookings; holdtest_showtimes=0, holdtest_movies=0; payment_transactions/payment_notifications/payment_reviews/refunds/tickets=0. Hai booking **1877** và **1878** đều **cancelled**, mỗi row có payment_id=NULL/payment_status=NULL/reconciliation_state=NULL/next_reconcile_at=NULL; không attempt đến hạn để reconciler chạm vào. Guard test chỉ xác nhận owned fixture/payment residue, không yêu cầu xóa baseline. Session worker chỉ kiểm theo connection IDs do harness ghi, không quét tất cả processlist. Mọi teardown so toàn row với baseline; các test/scheduler fail-closed trước DML khi thấy candidate không thuộc fixture.

Slice hiện tại sau diagnostic/guard: QueryResult exit0 `OK (3 tests, 3 assertions)`; PaymentReconciler exit0 `OK (40 tests, 636 assertions)`; ApplyVerified exit0 `OK (68 tests, 1719 assertions)`; SchedulerCli exit0 `OK (4 tests, 96 assertions)`. Bổ sung expiry thật (booking expired, không dùng cancel thay thế), capture từ5status và creating nonfinancial không URL, default limit20 trên21attempt fixture: exit0 `OK (10 tests, 165 assertions)`.

**F2 claim-lock mutation mới:** PowerShell giữ original bytes, chèn đúng1 UPDATE payment_transactions trước showtime mutex trong PaymentReconciler, finally WriteAllBytes khôi phục. Original SHA256 `F334248BC657EE20AC295B608AE2517BD550AD78626F7E5FAE0597791C503EB9`; mutated `3CA8E0AF53134B1CF10C4B0FD8B36C0C29C7AFDCFB8EEEAD94F4F211CA74C772`. `--filter testReconcileClaimAndIpnRaceNeverLocksAttemptBeforeShowtime tests/Integration/Payment/PaymentServiceApplyVerifiedTest.php`: PHPUnit exit1 `Tests: 1, Assertions: 17, Failures: 1.`, failure duy nhất **F2: worker giữ khóa payment trước mutex showtime**, actual2 GRANTED locks thay0; không timeout/worker_error/cleanup error. `F2_BYTE_HASH_RESTORED=True`, restored SHA256 bằng original đầy đủ. Cùng test sau khôi phục exit0 `OK (1 test, 28 assertions)`; diagnostic sau đó exit0 `OK (1 test, 21 assertions)`, inventory và hai booking baseline không đổi. Orchestrator exit0 nghĩa là RED đúng invariant và restore/GREEN/postflight đạt, không diễn giải PHPUnit RED thành pass.

**Smoke CLI/scheduler có việc thật:** `testSchedulerReconcilesOwnedAttemptThroughRealCli` exit0 `OK (1 test, 24 assertions)`: scheduler gọi bin/reconcile-payments.php với1attempt fixture, stdout `claimed=1 queried=1 resolved=0 deferred=1 failed=0`, last_queried_at/next_reconcile_at được ghi, lease NULL, heartbeat đúng3job. Process dùng key test k1 trong env qua ProcessRunnerTrait (không sửa Compose/config secret hoặc thêm test flag production). Fake query vẫn not_found, không ledger; captured/pending/failed/unknown dùng adapter double qua testOverrides. Query timeout5s là contract của adapter; current fake không I/O, adapter HTTP M3/M4 phải đặt timeout trước khi bật scheduler như policy đã chốt. Reconciler giữ reserve5s và từ chối response vượt5s, không giả đó là failed terminal.

**Lint/hash hiện tại:** mọi13PHP chạy `php -l` và `sha256sum` trong app; so từng hash với Get-FileHash host: exit0 `PHP_LINT=13/13; HOST_CONTAINER_SHA256_MATCH=13/13; PHP_WHITESPACE=13/13` (gồm file mới untracked). AST update sau các test mới exit0, re-extract3/282, `Rebuilt: 4690 nodes, 15164 edges, 174 communities`; không LLM/label. Các regression và hai full suite sẽ chốt ở phần bàn giao cuối sau khi có output thật.

## Bàn giao M2d1b — 17/11/2026, dừng ở gate1b

**Writer: Codex.** Implementation và automated verification đã có bằng chứng runtime mới; **chưa source review độc lập, chưa C1/C2/commit/official close**. Reviewer phải ở phiên độc lập, không dùng writer này làm reviewer độc lập của chính diff. Chỉ batch1b; chưa bắt đầu M2d2/M2d3, không HTTP/browser/demo hoặc adapter provider thật.

**File thay đổi:** đúng14path manifest M2d1b ở trên (10modify, 4create: PaymentReconciler, reconcile-payments CLI, PaymentReconcilerTest, QueryResultTest). PaymentQuery thêm metadata optional giữ4argument cũ; QueryResult validation + optional gateway ID/provider paid time. applyVerified nhận union, call IPN4args giữ nguyên; query bind provider/merchant/protocol từ attempt dưới khóa, audit query namespace riêng và observed amount NULL khi noncaptured, không lấy expected giả làm observed. Capture/query failed dùng chung pipeline tài chính M2c/M2d1a; pending/not_found/unknown không tạo vé hoặc tái mở terminal. Dedupe query vẫn tiến clock/schedule; owner cũ không ghi/xóa lease mới.

Reconciler cold scan→showtime→DB now mới→booking→toàn bộ attempts ID tăng; claim commit trước query, apply tx mới kiểm owner+lease live. U2 creating60s/lease60s/requery30s/horizon24h (manual_review + unknown_outcome review, không refund), limit20/budget20s/reserve query5s; session lock wait được giới hạn và phục hồi. Fake query vẫn not_found, không ledger; financial statuses qua adapter double. U4 đúng1test: quarantine manual_review/nextNULL/clear lease, không query/replay/audit mới/review/refund; recheck deferred dưới mutex và loại khỏi cold query candidates. Scheduler chỉ thêm config job3, tick30s/timeout25s không đổi; không sửa bin/scheduler.php.

### Regression mới (mỗi target một process, cùng prefix PHPUnit)

Tất cả exit0, cùng flags `--display-skipped --display-warnings --display-deprecations --display-incomplete`; không summary skipped/warnings/deprecations/incomplete.

| Target | Output thật |
|---|---|
| tests/Integration/Payment | `OK (147 tests, 2960 assertions)` |
| tests/Unit/Payment | `OK (34 tests, 74 assertions)` |
| tests/Integration/Booking | `OK (87 tests, 2558 assertions)` |
| tests/Integration/Hold (gồm5case SchedulerCliTest/3job) | `OK (119 tests, 2817 assertions)` |
| tests/Unit/Bin/SchedulerLoopTest.php | `OK (6 tests, 89 assertions)` |
| tests/Integration/Security/LogLeakTest.php | `OK (8 tests, 106 assertions)` |

### Hai full suite LIÊN TIẾP trên cùng snapshot

Cùng một PowerShell loop, prefix PHPUnit và4flags ở trên, không filter/directory; default phpunit.xml loại destructive. Chỉ chạy run2 sau run1 exit0 và summary OK sạch; không PHP mutation hoặc test xen giữa. Sau mỗi run so SHA25613PHP + plan với snapshot trước run1.

| Run | Exit | Summary / thời gian |
|---|---:|---|
| 1 | 0 | `OK (2055 tests, 30360 assertions)`; `Time: 07:06.741, Memory: 66.00 MB` |
| 2 | 0 | `OK (2055 tests, 30360 assertions)`; `Time: 07:09.778, Memory: 66.00 MB` |

`FULL_SUITE_1_CODE_HASH_UNCHANGED=13/13; FULL_SUITE_2_CODE_HASH_UNCHANGED=13/13; PLAN_UNCHANGED=True; TWO_CONSECUTIVE_FULL_SUITES_MATCH=True`; outer exit0. Log seed/fault/guard là output các test mặc định hiện có; không agent migrate/seed/lifecycle riêng. Sau cả hai run mới chạy diagnostic postflight: exit0 `OK (1 test, 21 assertions)`, identity/UUID khớp, payment/holdtest residue0, baseline10showtimes và booking1877/1878 cancelled/no-attempt giữ nguyên. Không cleanup residue hoặc KILL session.

### Bằng chứng RED và giới hạn về thứ tự test-first

Các RED thực sự trước logic slice là validation QueryResult, query-capture union no-op, reconciler run no-op, CLI/scheduler2job, hai bug budget; F2 RED mutation đúng GRANTED-lock và restore/GREEN/postflight có output ở trên. Không suy diễn GREEN thành đã quan sát RED riêng từng ca mở rộng; giữ checkbox RED theo kế hoạch thay vì tick hàng loạt khi không có bằng chứng theo từng ca.

Riêng U4 ban đầu chỉ có GREEN sau implementation. Sau hai full suite đã kiểm thêm **RED replay trên scaffold no-op public seam ban đầu**: PHPUnit exit1 `Tests: 1, Assertions: 13, Failures: 1.`, expected manual_review, actual pending; không missing class/type/harness/cleanup error. Đây là kiểm độ nhạy regression sau implementation, **không gọi là TDD đã quan sát trước đó**. Scaffold SHA256 `2303239BA5ED5A4EF0B1A6179DD31A8A9E38748735C06586C01491F77B0CEACC`; finally phục hồi nguyên bytes và SHA256 PaymentReconciler `F334248BC657EE20AC295B608AE2517BD550AD78626F7E5FAE0597791C503EB9`, bằng snapshot của hai full suite. U4 sau restore exit0 `OK (1 test, 20 assertions)`; diagnostic sau đó exit0 `OK (1 test, 21 assertions)`, baseline/residue giữ nguyên. Không source PHP cuối nào khác snapshot đã lint/hash/full-suite; chỉ plan bổ sung bằng chứng sau chạy. Reviewer cần phân biệt RED trước logic và RED replay, không nhận tuyên bố test-first cho toàn bộ từng ca.

**Git/phạm vi:** HEAD `abb17d012668e9308cba034f6a99c75f984a48a7`, branch feature/m2d-payment-jobs-routes-ui; main `fd8f93ab2ca1370080b722a8868be34956c310f4`, index rỗng, không Git mutation. SHA25629file ngoài manifest khớp (TASKS/HANDOFF khớp blob nền C2; các path source1a/dirty/untracked legacy giữ nguyên). TASKS/HANDOFF ngoài quyền ghi, không tự sửa. Bàn giao kèm SHA256 đủ14path trong báo cáo cuối; reviewer chụp lại đầu/cuối để phát hiện thay đổi sau snapshot.

**Cơ chế đã dùng thật:** writing-plans (áp dụng plan đã duyệt, checkpoint tại chính file này), tdd (RED/GREEN slice và phân biệt replay như trên), run-tests, verification-before-completion; harness PHPUnit + worker2process/barrier/NOWAIT/data_lock_waits/data_locks + FaultInjectingPdo/Statement sẵn có; graphify query/update AST-only. Không sub-agent hoặc plugin/hook Ponytail runtime. Không cài dependency/skill/hook. Các phần HTTP/UI/query adapter thật và nghiệm thu toàn Task9.4 vẫn ngoài batch; chờ reviewer độc lập tại gate1b, không tự stage/commit hoặc tiến sang M2d2.

## Sửa F1/F2 sau review M2d1b — 17/11/2026

**Quyền lượt sửa:** người dùng giao sửa hai finding đã được Opus xác minh và chạy RED/GREEN, regression, hai full suite; chỉ manifest14path. Phiên này chuyển sang writer, không tự làm independent re-review. Không sửa TASKS/HANDOFF, AGENTS/docs tooling hoặc untracked legacy; không Git mutation, lifecycle/migrate/seed riêng. Verification dùng đúng stack đang chạy `cbcancelapiverify20261030a`, `compose.verify.yaml`, env1/test/cinema_booking_test, MySQL8.4.11, UUID `ac980b57-d44b-11f1-bed6-eea7761b6d84` theo HANDOFF; VIP2 active. Baseline10showtimes, booking1877/1878 cancelled/no-payment, payment/audit/review/refund/ticket/token/outbox và holdtest residue0.

**Diff sửa review:** PaymentReconciler (reserve1,1s cho cả claim/quarantine, bỏ ép tối thiểu1s, recheck trước ghi/commit và rollback khi hết deadline; query reserve5s+100ms, apply/defer không chờ tranh khóa); PaymentService (riêng QueryResult dùng session timeout0 suốt statement/query-DML, finally phục hồi trước commit/rollback; IPN giữ policy cũ); PaymentTransaction + PaymentNotification (cùng effective due time rồi ID); PaymentReconcilerTest (7case mới, gồm2dataset ordering); plan này (policy và bằng chứng). Tám path còn lại giữ snapshot review.

**F2/index:** NULL vẫn được chọn ngay bằng predicate `next_reconcile_at IS NULL`; `created_at` chỉ là khóa sắp thứ tự fallback, không trì hoãn due hoặc coi NULL là proof provider. Quarantine thường tự rời tập candidate sau manual_review nên không quay lại mỗi30s, nhưng vẫn dùng cùng ưu tiên due để budget/limit không phụ thuộc ID. EXPLAIN query mới trên verify: `p` access `range`, possible/key `idx_payment_transactions_recon_next`, `Using index condition; Using where; Using filesort`; notification dùng `idx_payment_notifications_tx_received`, `Not exists`. Index `(reconciliation_state,next_reconcile_at)` còn lọc được, **không cover ORDER BY COALESCE**; chấp nhận filesort, không thêm migration/index ngoài manifest. Đây là optimizer evidence trên baseline hiện tại, không phải benchmark backlog lớn.

**RED/GREEN thật, cùng PHPUnit10.5.66/PHP8.4.13, flags display-skipped/warnings/deprecations/incomplete:**

| Slice | RED trước sửa | GREEN sau sửa |
|---|---|---|
| F1 quarantine: hai candidate, coordinator giữ mutex candidate sau, budget2s | exit1 `Tests: 1, Assertions: 12, Failures: 1.`; elapsed2604.571907ms ≥2000 | exit0 `OK (1 test, 18 assertions)`; candidate bị chặn nguyên row, timeout session phục hồi |
| F2 public run limit1, ID ngược effective due, gồmNULL; query/quarantine | exit1 `Tests: 2, Assertions: 24, Failures: 2.`; chọn merchant_ref sai và oldest quarantine còn pending | exit0 `OK (2 tests, 30 assertions)` |
| F1 toàn run: coordinator lấy mutex trong callback query, apply không được chờ vượt6s | exit1 `Tests: 1, Assertions: 12, Failures: 1.`; elapsed8100.437803ms ≥6000 | exit0 nhóm3case quarantine/apply/deadline-sau-mutex `OK (3 tests, 54 assertions)` |
| F1 deadline qua giữa DML claim và commit | exit1 `Tests: 1, Assertions: 12, Failures: 1.`; lease/version bị commit muộn | exit0 `OK (1 test, 15 assertions)`; rollback nguyên row |
| F1 query financial DML tranh unique gateway ID với fixture khác | exit1 `Tests: 1, Assertions: 12, Failures: 1.`; elapsed9012.394227ms ≥6000 dù đã giới hạn mutex | exit0 `OK (1 test, 21 assertions)`; giữ timeout0 suốt query transaction, rollback audit/tiền, row fixture khác nguyên vẹn |

Ca recheck sau mutex thêm sau guard, không nhận đã quan sát RED trước guard cho riêng ca này. Hai ca FaultInjectingPdo sleep qua deadline kiểm rollback/no-commit, không dùng elapsed do sleep tiêm này làm bằng chứng bound thời gian I/O. Lỗi commit/rollback không xác nhận vẫn propagate; không clear lease bằng connection không còn đáng tin. Apply tranh mutex1205 sau retry an toàn chỉ deferred và giữ lease tự hết hạn, không ghi audit/tiền từ response bị bỏ; worker sau phải query lại.

**Checkpoint targeted:** exit0 `OK (55 tests, 883 assertions)` cho toàn PaymentReconcilerTest; lint13/13 PHP và git diff --check exit0. Đang chạy regression và hai full suite; chưa có kết quả mới cho các bước đó tại checkpoint này. Hash rows toàn30table baseline trước regression (serialize hỗ trợ cột binary, chỉ xuất digest): `77d8b8e8078cb5f886aac382588e180172c359d4ea6683c869c7edc2517c6cc1`.

### Regression bản PHP cuối sau mở rộng timeout0 đến query-DML

Mỗi target một PHPUnit process trên verify nêu trên; cùng4flags, tất cả exit0, không summary skipped/warnings/deprecations/incomplete. Vòng regression trước khi thêm ca unique-lock cũng đạt nhưng không dùng thay cho kết quả bản cuối dưới đây.

| Target | Summary thật |
|---|---|
| tests/Integration/Payment | `OK (154 tests, 3080 assertions)` |
| tests/Unit/Payment | `OK (34 tests, 74 assertions)` |
| tests/Integration/Booking | `OK (87 tests, 2558 assertions)` |
| tests/Integration/Hold | `OK (119 tests, 2817 assertions)` |
| tests/Unit/Bin/SchedulerLoopTest.php | `OK (6 tests, 89 assertions)` |
| tests/Integration/Security/LogLeakTest.php | `OK (8 tests, 106 assertions)` |
| tests/Integration/Hold/SchedulerCliTest.php | `OK (5 tests, 120 assertions)` |

13PHP đã lint lại đủ sau thay đổi cuối và git diff --check exit0. Từ đây giữ nguyên PHP và plan trong khi chạy hai full suite liên tiếp; chưa ghi nhận full suite mới tại checkpoint này.

### Hai full suite liên tiếp và postflight của lượt sửa F1/F2

Cùng PowerShell loop, cùng prefix `docker compose -f compose.verify.yaml -p cbcancelapiverify20261030a exec -T -e CINEMA_VERIFY_SERVER_UUID=ac980b57-d44b-11f1-bed6-eea7761b6d84 app vendor/bin/phpunit` và4flags ở bảng regression; không filter/directory, default phpunit.xml loại destructive. Không PHP/plan mutation hoặc test xen giữa hai run. Không lifecycle/migration/seed riêng; các log seed/fault/guard là ca test mặc định trong full suite.

| Run | Exit | Summary / thời gian |
|---|---:|---|
| 1 | 0 | `OK (2062 tests, 30480 assertions)`; `Time: 07:58.161, Memory: 68.00 MB` |
| 2 | 0 | `OK (2062 tests, 30480 assertions)`; `Time: 07:46.699, Memory: 68.00 MB` |

Sau mỗi run: `CODE_HASH_UNCHANGED=13/13; PLAN_UNCHANGED=True`. Cuối loop: `TWO_CONSECUTIVE_FULL_SUITES_MATCH=True`, outer exit0; không summary skipped/warnings/deprecations/incomplete. Sau đó mới bổ sung bằng chứng vào plan này; PHP vẫn giữ snapshot đã lint/regression/full-suite.

Postflight read-only exit0: identity/UUID vẫn khớp; SHA256 nội dung **toàn30bảng** vẫn `77d8b8e8078cb5f886aac382588e180172c359d4ea6683c869c7edc2517c6cc1`, bằng baseline trước regression. Payment transactions/notifications/reviews/refunds/tickets/access tokens/outbox đều0; holdtest showtimes/movies0; `IS_USED_LOCK('cinema_booking_test:fixture-dml')=NULL`. Booking1877/1878 vẫn cancelled, payment_id/status/reconciliation NULL; full-row digest cũng không đổi. Worker/session cleanup theo connection IDs được race harness kiểm trong các suite đã đạt; không quét processlist toàn cục, không KILL/cleanup residue bổ sung.

**Trạng thái bàn giao:** F1/F2 đã sửa và automated verification mới đạt; **chờ independent re-review, chưa commit/C1/C2/official close**, chưa M2d2/M2d3. Branch `feature/m2d-payment-jobs-routes-ui`, HEAD `abb17d012668e9308cba034f6a99c75f984a48a7`, index rỗng. Sáu path khác snapshot review: PaymentTransaction, PaymentNotification, PaymentService, PaymentReconciler, PaymentReconcilerTest, plan; tám path còn lại giữ nguyên. Manifest14SHA256 cuối và đối chiếu host/container được bàn giao trong reply, không ghi self-hash vòng tròn vào plan.

**Cơ chế lượt sửa:** receiving-code-review, tdd, run-tests, verification-before-completion; harness PHPUnit trên verify + fixture/barrier/data_locks và FaultInjectingPdo hiện có. Không sub-agent, plugin/hook Ponytail hoặc dependency mới trong lượt sửa. Không update graphify AST vì quyền ghi hiện tại giới hạn14path và graph output ngoài manifest; không dùng graph cũ thay source. TASKS/HANDOFF không được ghi trong lượt này.

## Sửa P2 regression quarantine sau Codex re-review — 17/11/2026

**Phạm vi và vai trò:** người dùng giao sửa duy nhất test PHP `tests/Integration/Payment/PaymentReconcilerTest.php`, đồng thời cho ghi bằng chứng/bảng hash vào phần bàn giao của plan này (cả hai thuộc manifest14path). Phiên reviewer đã chuyển thành writer; không tự independent re-review. Không sửa production, không clock injection, không Git mutation/lifecycle/migration/seed riêng; TASKS/HANDOFF ngoài quyền ghi. Branch `feature/m2d-payment-jobs-routes-ui`, HEAD `027046715f34863f04d533fd8df06cc8b6334151`; docs Q17 ngoài phạm vi.

**Diff test:** sleep sau UPDATE giảm từ1.400.000 xuống1.000.000µs. Comment nêu cửa sổ elapsed `(0,9s; 1,9s)`: candidate sau còn dưới1,1s reserve, candidate đầu còn khoảng900ms dự phòng trước mốc1,9s. Thêm `assertSame(1, $fault->executeCount('/FROM showtimes.*FOR UPDATE/s'))` trước kiểm elapsed; regex khớp SQL nhiều dòng thật của `Showtime::lockById` (FROM showtimes … FOR UPDATE). Giữ assert `<2000ms` làm kiểm budget phụ cùng toàn bộ assert manual_review, row candidate bị chặn bất biến, deferred1, query calls0, transaction đóng và session timeout phục hồi. Đảo ngược đúng ba thay đổi này trong bộ nhớ khôi phục hash test gốc `C1C50A4F71FC7A4ABEC8377F8C9C0801BFA2A218D57E2648F58DA3ADD6955A04`.

**Preflight mới:** `docker compose -f compose.verify.yaml -p cbcancelapiverify20261030a ps` exit0: app Up, db healthy; cùng prefix `exec -T app printenv CINEMA_VERIFY_STACK CINEMA_APP_ENV CINEMA_DB_NAME` exit0: `1/test/cinema_booking_test`. Query chỉ đọc qua Database xác nhận UUID `ac980b57-d44b-11f1-bed6-eea7761b6d84` từ HANDOFF, MySQL8.4.11, fixture lock NULL và seat_types ID2 active=1. Sandbox ban đầu từ chối Docker Engine; chạy lại bằng quyền truy cập Docker được auto-review chấp thuận, không đổi stack.

### Mutation RED trong bộ nhớ, production không bị ghi

Chỉ bỏ guard ngoài không tái hiện được lỗi vì claim còn guard riêng và từ chối timeout<1. Mutation mô phỏng policy cũ: reserve claim bằng0 và ép wait tối thiểu1s. Lệnh thực tế: PowerShell truyền PHP qua stdin vào `docker compose -f compose.verify.yaml -p cbcancelapiverify20261030a exec -T -e CINEMA_VERIFY_SERVER_UUID=ac980b57-d44b-11f1-bed6-eea7761b6d84 app php`, rồi `exit $LASTEXITCODE`; PHP được chạy:

```php
<?php
require 'vendor/autoload.php';
$path='app/Services/Payment/PaymentReconciler.php';
$before=hash_file('sha256',$path);
$source=file_get_contents($path);
$source=str_replace('private const CLAIM_RESERVE_NS = 1_100_000_000;', 'private const CLAIM_RESERVE_NS = 0;', $source, $reserve);
$old='$waitSeconds = min($previousWait, 5, (int) (($deadline - hrtime(true) - self::APPLY_RESERVE_NS) / 1_000_000_000));';
$new='$waitSeconds = max(1, min($previousWait, 5, (int) (($deadline - hrtime(true) - self::APPLY_RESERVE_NS) / 1_000_000_000)));';
$source=str_replace($old,$new,$source,$clamp);
if($reserve!==1||$clamp!==1){throw new RuntimeException('Mutation shape mismatch');}
eval(substr($source,5));
$exit=(new PHPUnit\TextUI\Application())->run(['phpunit','--display-skipped','--display-warnings','--display-deprecations','--display-incomplete','--filter','testQuarantineDoesNotStartAnotherMutexWaitWithLessThanOneSecondLeft','tests/Integration/Payment/PaymentReconcilerTest.php']);
if(hash_file('sha256',$path)!==$before){throw new RuntimeException('Production bytes changed');}
echo 'MUTATION_MEMORY_ONLY production_sha256=', $before, ' unchanged=true',PHP_EOL;
exit($exit);
```

Output thật, exit1; không lỗi setup/cleanup:

```text
Time: 00:06.111, Memory: 12.00 MB
Candidate sau không được bắt đầu chờ mutex.
Failed asserting that 2 is identical to 1.
/var/www/html/tests/Integration/Payment/PaymentReconcilerTest.php:607
FAILURES!
Tests: 1, Assertions: 12, Failures: 1.
MUTATION_MEMORY_ONLY production_sha256=cb179bf3852cb0b92a8c668f7e83ca51a8cedf6e166240cc4b4d6ad00f2d46d2 unchanged=true
```

Class mutant chỉ sống trong PHP process đó; process kết thúc là bỏ bản sao, không cần khôi phục file production vì chưa từng ghi bytes. Các lệnh GREEN tiếp theo nạp production nguyên vẹn.

### GREEN và regression mới

Prefix lệnh thật cho bốn run dưới: `docker compose -f compose.verify.yaml -p cbcancelapiverify20261030a exec -T -e CINEMA_VERIFY_SERVER_UUID=ac980b57-d44b-11f1-bed6-eea7761b6d84 app vendor/bin/phpunit --display-skipped --display-warnings --display-deprecations --display-incomplete`, PowerShell nối `exit $LASTEXITCODE` để giữ exit code. PHPUnit10.5.66/PHP8.4.13; không đổi test giữa các run.

| Argument nối sau prefix | Exit | Output summary thật | Time / Memory |
|---|---:|---|---|
| `--filter testQuarantineDoesNotStartAnotherMutexWaitWithLessThanOneSecondLeft tests/Integration/Payment/PaymentReconcilerTest.php` | 0 | `OK (1 test, 19 assertions)` | `00:04.322`, `12.00 MB` |
| `tests/Integration/Payment/PaymentReconcilerTest.php` | 0 | `OK (56 tests, 905 assertions)` | `01:13.198`, `16.00 MB` |
| `tests/Integration/Payment` | 0 | `OK (154 tests, 3081 assertions)` | `02:43.881`, `18.00 MB` |
| Không argument: default full suite, đúng1lần | 0 | `OK (2062 tests, 30481 assertions)` | `07:47.373`, `68.00 MB` |

Không có summary skipped/warnings/deprecations/incomplete. Số56/905 của run file là output mới thực tế, không chép số55/883 cũ; Payment/full tăng1assertion đúng assertion mới. Không quan sát dao động quarantine trong bốn run GREEN chứa ca này. Đây là kiểm độ nhạy mutation sau chỉnh test, không tuyên bố TDD trước production logic.

**Lint:** `docker compose -f compose.verify.yaml -p cbcancelapiverify20261030a exec -T app php -l tests/Integration/Payment/PaymentReconcilerTest.php`, exit0: `No syntax errors detected in tests/Integration/Payment/PaymentReconcilerTest.php`. `git diff --check -- tests/Integration/Payment/PaymentReconcilerTest.php` exit0; file test untracked nên kiểm tra ngược bytes ở trên là bằng chứng diff bổ sung, không coi Git đã kiểm nội dung untracked.

**Postflight mới:** query chỉ đọc qua `exec -T app php` stdin, exit0 `POSTFLIGHT_OK`: DATABASE/UUID khớp, fixture lock NULL; payment_transactions/payment_notifications/payment_reviews/refunds/tickets đều0; showtimes10, bookings2. Booking1877/1878 vẫn cancelled, confirmed_payment_id/payment_status NULL. Không chạy lại digest toàn30bảng ở lượt P2, không dùng digest cũ làm bằng chứng mới.

**Thay đổi ngoài phiên:** snapshot hash397file đầu lượt và sau full suite phát hiện `docs/integration-plan.md` đổi hash trong thời gian verification, ngoài hai file writer này ghi. Kiểm tra cuối xác nhận HEAD chuyển từ `0270467` sang `a4ed90893fcb51cfeb1d82873ad68f33a2795653`; `git log 0270467..HEAD --oneline --name-only` cho đúng1commit `a4ed908 docs: replace MoMo step with payOS in integration plan (Q17)`, chỉ `docs/integration-plan.md`. Branch giữ nguyên. Không ghi/khôi phục/dọn file đó và không thực hiện Git mutation; đã báo người dùng. Các production PHP giữ nguyên. Không gọi đây là working tree/HEAD bất biến toàn bộ.

### Bảng SHA256 PHP mới để bàn giao

| Path | SHA256 host |
|---|---|
| app/Contracts/Payment/PaymentQuery.php | A754EFDBE1325E0A611C6E33096E5796FB1DB7FC15CCD6357484E3454E9057F9 |
| app/Contracts/Payment/QueryResult.php | A7889F30CBCB9800B11C6DB939F85988B41D54B11FE4F37178005235B4103202 |
| app/Models/PaymentTransaction.php | 1066E7D6B5D7135AE231044C8B90C6D20138A5B52D30EEAF18DD33AF6948A3E6 |
| app/Models/PaymentNotification.php | 4E1041BA7CCCE4C562A12A956B42FFC1E67F135D5C3E0E64E03B863A18C4D141 |
| app/Services/Payment/PaymentService.php | CD3F779ADF613818F4057B4CE2D44085607E6908D82083F7B31D378623604934 |
| app/Services/Payment/PaymentReconciler.php | CB179BF3852CB0B92A8C668F7E83CA51A8CEDF6E166240CC4B4D6AD00F2D46D2 |
| bin/reconcile-payments.php | C97B7A9DA4EC04CBF0F1A25236E5DB396C4283A31ED41AF396DE96FFEAAE2D9D |
| config/scheduler.php | B3FA43EBCAF051E659FFA34DFD3C4000E4B5AFA2F44F71691E47CAA3DF6B7715 |
| tests/Integration/Payment/PaymentServiceApplyVerifiedTest.php | 09C34D6E220467A9EC849C1B59BE7791D3049907BF21F2D28B2257713B336297 |
| tests/Integration/Payment/PaymentReconcilerTest.php | 346C6EE873426714309313CB92EA4854D7FC6C82F7CF8DA2C2957798BA3F806D |
| tests/Unit/Payment/QueryResultTest.php | 47F63F8E831149459A0C6F0C69018F4E6253675FAE396AD7B358D903C37FBE7A |
| tests/Integration/Hold/SchedulerCliTest.php | 1EBAE1F265544487CAC47C1DC409D77634998E60BDAB71E22AE0B3F15B9A31E9 |
| tests/Support/payment_apply_worker.php | 223C281BD70F49FD93794CEF04AF917A3A811376BD7902A13E5394AB0C7C9190 |

Đối chiếu mới: host `Get-FileHash -Algorithm SHA256` và container `exec -T app php` stdin (`hash_file('sha256', $path)` từng path), cả hai exit0, so theo path/hash sau chuẩn hóa LF/CRLF output: **14/14 khớp**. Sau ghi dòng bằng chứng này sẽ tính lại hash plan cuối và đối chiếu lần cuối. Plan là path14; self-hash cuối ghi trong reply, không tự ghi hash vòng tròn vào chính plan. `git diff --check -- tests/Integration/Payment/PaymentReconcilerTest.php docs/plans/2026-11-16-m2d-payment-jobs-routes-ui.md` exit0.

**Trạng thái:** đã sửa P2 test và verification nêu trên đạt; chờ reviewer độc lập, chưa commit/C1/C2/official close. Không tiếp M2d2/M2d3. Cơ chế thực dùng: receiving-code-review, tdd (mutation sensitivity), run-tests, verification-before-completion; harness PHPUnit/FaultInjectingPdo và bản sao class trong bộ nhớ. Không sub-agent, plugin/hook Ponytail hoặc clock injection ở lượt sửa này. Không graphify update vì output ngoài phạm vi cho phép.

## Bàn giao M2d2 — 17/11/2026, writer Codex

### Quyền, snapshot và kế hoạch thực thi đã duyệt

Writer duy nhất: Codex; reviewer phải là phiên khác. Branch `feature/m2d-payment-jobs-routes-ui`, HEAD đầu lượt `850eec2b0fa274469770569f4c1dfa978936a46f`. Không Git mutation/lifecycle/migrate/seed; không ghi TASKS/HANDOFF. Manifest thực tế **19 path** theo prompt writer, gồm 18 path PHP/code/test/view/config và plan này; không phát sinh path code ngoài manifest. Snapshot SHA256 các file source ngoài output sinh tự động được giữ trong bộ nhớ tool đầu lượt để đối chiếu postflight; không ghi scratch file vào repo.

Thực thi native, không sub-agent: (1) config/registry/boot → (2) read/replay → (3) GET status/return/fake → (4) pay/idempotency → (5) IPN/ACK → (6) log leak, sau đó regression, hai full suite liên tiếp trên code cuối, lint/hash/diff/postflight và graph AST. Các seam/test/value/interface là Task 3/4 và prompt writer đã duyệt; không mở rộng sang M2d3. Khung LogicException/HTTP503 chỉ phục vụ harness RED; đã bỏ catch LogicException tạm trong test sau GREEN.

- Q-A: ba getter AppContext lấy từ đúng appConfig constructor inject, không nguồn env mới cho payment/keys.
- Q-B: availableProviders = enabled ∩ adapter triển khai, chỉ fake; ký notification bằng fakeConfig tin cậy, không qua testOverrides; guard production/disabled như verifyFakePaymentLink.
- Q-C: provider chưa có adapter bị loại khỏi danh sách và pay trả 422 trước claim. Hook pay chỉ load; controller validate/session/CSRF/provider/crypto trước refresh rồi claim, nên invalid provider không ghi cả user_sessions (snapshot test).
- Q-D: registry dựng khi đăng ký route; exception boot trả 503 HTML tĩnh, chỉ log class, giữ nguyên TokenVault boot guard.
- Q-E: chỉ ps/exec app ở stack verify đã duyệt. Sandbox lần đầu từ chối Docker Engine; cùng lệnh ps được auto-review cho phép chạy ngoài sandbox, không thay đổi stack.
- Wiring bổ sung trong manifest: Request::getHeader chỉ đọc HTTP_* và không có getter CONTENT_TYPE. public/index.php gắn attribute __contentType từ CONTENT_TYPE; controller đọc attribute này (fallback HTTP header abstraction cho caller), không đọc global. Test Apache thật IPN form trả400 do invalid signature chứng minh qua content-type gate, không415; không sửa Request.
- Q17: adapter thật tương lai là VNPay (M3) và payOS (M4a); MoMo hoãn. Không sửa các mục lịch sử cũ ở plan; không thêm adapter/nhãn/nhánh production cho cổng chưa triển khai.

### Preflight thực tế

`docker compose -f compose.verify.yaml -p cbcancelapiverify20261030a ps -a`: exit0, app Up3h, db Up3h healthy (mysql8.4.11). `... exec -T app printenv CINEMA_VERIFY_STACK CINEMA_APP_ENV CINEMA_DB_NAME`: exit0, `1/test/cinema_booking_test`. `... exec -T app php` nhận PHP qua PowerShell here-string stdin, require vendor/autoload.php + Database, SELECT DATABASE()/@@server_uuid/VERSION()/IS_USED_LOCK: exit0, DB cinema_booking_test, UUID `ac980b57-d44b-11f1-bed6-eea7761b6d84`, MySQL8.4.11, lock NULL; SELECT seat_types id2 active trả1. Lượt đầu kiểm lock dùng tên cinema_booking_hold_fixture; postflight bên dưới kiểm đúng tên harness cinema_booking_test:fixture-dml. Đọc compose.verify.yaml xác nhận bind mount repo và DB test cố định, không đọc/in secret .env. Không dùng UUID hiện tại làm expected.

Graphify CLI/Python trong sandbox không truy cập được; đã đọc graph.json bằng Node, tìm node/edge EXTRACTED cho AppContext, PaymentService, IdempotencyService và BookingController để định hướng, rồi đọc source thật. AST update cuối lượt được ghi riêng bên dưới; query không phải bằng chứng invariant.

### Lệnh harness và bằng chứng RED/GREEN

Mọi test dưới dùng nguyên prefix PowerShell:

```powershell
docker compose -f compose.verify.yaml -p cbcancelapiverify20261030a exec -T -e CINEMA_VERIFY_SERVER_UUID=ac980b57-d44b-11f1-bed6-eea7761b6d84 app vendor/bin/phpunit --colors=never --display-skipped --display-warnings --display-deprecations --display-incomplete <arguments>
```

Lệnh đơn nối `exit $LASTEXITCODE`; nhóm tuần tự foreach in `TARGET_EXIT=$LASTEXITCODE` cho từng process, không lấy exit của foreach làm kết quả PHPUnit. PHPUnit10.5.66/PHP8.4.13. Các summary/exit sau là runtime mới trong lượt này.

| Slice / arguments sau prefix | Exit | Output thật / assertion RED |
|---|---:|---|
| RED1 `--filter testAvailableProvidersExcludesUnimplementedAndDisabledAdapters\|testFakeNotificationFieldsUseTrustedConfigAndGuard\|testPaymentConfigDefaultsDistinguishUnsetAndEmpty tests/Unit/Payment/PaymentGatewayRegistryTest.php` (filter là một argument, không escape pipe trong giá trị truyền) | 1 | `Tests: 3, Assertions: 3, Failures: 3.` null khác provider array; null không phải array; production unset actual ['fake'] expected [] |
| RED1 `--filter testNotificationFieldsRoundTripAndRejectInvalidResult tests/Unit/Payment/FakeGatewayTest.php` | 1 | `Tests: 1, Assertions: 1, Failures: 1.` null không phải array |
| RED1 `--filter testBootFailsWhenProductionConfigListsFake tests/Integration/Security/FrontControllerBootTest.php` | 1 | `Tests: 1, Assertions: 4, Failures: 1.` actual200 expected503 |
| GREEN1 `tests/Unit/Payment/PaymentGatewayRegistryTest.php` | 0 | `OK (18 tests, 45 assertions)` |
| GREEN1 `tests/Unit/Payment/FakeGatewayTest.php` | 0 | `OK (17 tests, 44 assertions)` |
| GREEN1 `tests/Integration/Security/FrontControllerBootTest.php` | 0 | `OK (10 tests, 83 assertions)` |
| RED2 `tests/Integration/Payment/PaymentReadServiceTest.php` | 1 | `Tests: 4, Assertions: 48, Failures: 3.` status/replay null không phải array; fakePayment null khác expected bound array. Test availableProviders đã GREEN từ slice1, không gọi là RED nghiệp vụ mới |
| GREEN2 lần1 cùng file | 2 | `Tests: 4, Assertions: 64, Errors: 1.` fixture vi phạm ck_payment_transactions_succeeded_requires_captured khi seed succeeded |
| GREEN2 lần2 cùng file | 2 | `Tests: 4, Assertions: 65, Errors: 1.` fixture vi phạm ck_payment_transactions_failed_or_expired_no_captured khi đổi từ succeeded sang expired. Sửa captured_amount_vnd tương ứng state, không bỏ CHECK/assert |
| GREEN2 lần3 cùng file | 0 | `OK (4 tests, 69 assertions)` |
| RED3 `tests/Integration/Payment/PaymentRoutesTest.php` (7 test lúc đó) | 2 | `Tests: 7, Assertions: 78, Errors: 1, Failures: 6.` sáu assertion HTTP503 khác200/401; production404 harness gọi getStatus trên string (Router notFound render string + http_response_code), sửa harness kiểm code404 và inventory. Không tính error này là RED nghiệp vụ |
| GREEN3 cùng file | 0 | `OK (7 tests, 106 assertions)`; production fake route inventory contract đã GREEN ngay khi đăng ký route có guard, không gắn RED giả |
| RED4 `--filter testPay tests/Integration/Payment/PaymentRoutesTest.php` | 2 | `Tests: 11, Assertions: 132, Errors: 1, Failures: 8.` 503 khác404/400/201/409/422; missing-key harness decode body rỗng gây JsonException, không tính lỗi parse là RED |
| RED4 bổ sung `--filter testPayMissingEncryptionKeyDoesNotClaimOrMutate tests/Integration/Payment/PaymentRoutesTest.php` sau thêm assert content-type trước decode | 1 | `Tests: 1, Assertions: 12, Failures: 1.` actual Content-Type '' không starts application/json |
| GREEN4 `tests/Integration/Payment/PaymentRoutesTest.php` | 0 | `OK (16 tests, 275 assertions)` |
| RED5 `--filter Ipn\|IpnAcknowledges\|VnpayRef tests/Integration/Payment/PaymentRoutesTest.php` (filter một argument như trên) | 1 | `Tests: 16, Assertions: 181, Failures: 16.` guards503 khác400/413/404; eight outcomes503 khác200; fault503 thiếu Content-Type JSON |
| RED5 bổ sung `--filter testLostCommitAckRetryReplaysExactlyOnce tests/Integration/Payment/PaymentRoutesTest.php` (tên không được filter trước chọn) | 1 | `Tests: 1, Assertions: 12, Failures: 1.` Content-Type '' không starts application/json |
| GREEN5 `tests/Integration/Payment/PaymentRoutesTest.php` | 0 | `OK (34 tests, 588 assertions)` |
| GREEN6 `tests/Integration/Security/LogLeakTest.php` | 0 | `OK (11 tests, 184 assertions)`; ba ca payment trên Apache thật là contract test trên logging/redaction đã GREEN, không sửa logging để dựng RED giả |
| Regression sau chuyển pay refresh vào sau validation: `tests/Integration/Payment/PaymentRoutesTest.php` | 0 | `OK (34 tests, 588 assertions)` |
| Bổ sung contract state/manual_review/expiry: `tests/Integration/Payment/PaymentReadServiceTest.php` | 0 | `OK (4 tests, 73 assertions)` |
| Bổ sung replay creating thật (phase2 rollback sau tx1 đã complete key), IPN missing-key: `tests/Integration/Payment/PaymentRoutesTest.php` | 0 | `OK (35 tests, 601 assertions)` |

Hai test testPayExact120SecondBoundary và testPayRejectsUntrustedFakeRedirect là HTTP contract trên core M2d1a đã GREEN, không RED nghiệp vụ core mới. Ban đầu test lost-create chỉ mô phỏng gateway throw→unknown; bản cuối dùng FaultInjectingPdo commit phase2 rollback_then_throw, xác nhận503 rồi replay200 creating/null URL, đúng1 create/attempt/key. Không sửa helper, không production querystring seam. Tám outcome apply dùng state/notification thật, không stub ApplyOutcome; observer acknowledge assert accepted + đúng reason + không còn transaction. Lỗi 1213/1205 exhaust hai lần trả503/Retry-After1; commit uncertain/rollback error không ACK hoặc đọc lại connection đó. Test unmatched ref tự sở hữu event ngẫu nhiên và xóa đúng orphan audit theo provider/event/ref/transaction_id NULL trong finally, không dọn residue ngoài fixture.

Slice1/2 lint qua stdin PHP chạy passthru php -l tuần tự cho các file đã thay (15 path tại thời điểm đó): exit0, mỗi file `No syntax errors detected`. Bằng chứng lint cuối đủ18 path, regression, full suite, hash/postflight và trạng thái cuối được append tiếp bên dưới.

### Verification cuối — code đã cố định

Targeted/regression cuối (cùng prefix PHPUnit ở trên, mỗi target một process, foreach tuần tự dừng nếu exit khác0):

| Arguments | Exit | Output summary thật |
|---|---:|---|
| tests/Unit/Payment/PaymentGatewayRegistryTest.php | 0 | OK (18 tests, 45 assertions) |
| tests/Unit/Payment/FakeGatewayTest.php | 0 | OK (17 tests, 44 assertions) |
| tests/Integration/Security/FrontControllerBootTest.php | 0 | OK (10 tests, 83 assertions) |
| tests/Integration/Payment/PaymentReadServiceTest.php | 0 | OK (4 tests, 73 assertions) |
| tests/Integration/Payment/PaymentRoutesTest.php | 0 | OK (35 tests, 601 assertions) |
| tests/Integration/Security/LogLeakTest.php | 0 | OK (11 tests, 184 assertions) |
| tests/Integration/Payment/ | 0 | OK (193 tests, 3755 assertions) |
| tests/Unit/Payment/ | 0 | OK (38 tests, 92 assertions) |
| tests/Integration/Booking/BookingApiTest.php | 0 | OK (27 tests, 1611 assertions) |
| tests/Integration/Booking/CheckoutPageTest.php | 0 | OK (10 tests, 35 assertions) |
| tests/Integration/Auth/PermissionMatrixTest.php | 0 | OK (19 tests, 539 assertions) |
| tests/Integration/Hold/ | 0 | OK (119 tests, 2817 assertions) |

Không có summary skipped/warnings/deprecations/incomplete. Các dòng unavailable/commit outcome unknown là error_log an toàn từ ca fault; kết luận dựa trên exit/summary thật. Payment runtime03:11.794; Hold01:06.501. Read/Routes sau chỉnh style lần cuối được chạy lại trong bảng này, không dùng kết quả cũ thay thế.

Lint cuối: PowerShell truyền PHP qua stdin vào `docker compose -f compose.verify.yaml -p cbcancelapiverify20261030a exec -T app php`, `$paths` là18 path code trong manifest theo đúng thứ tự bảng hash cuối; chạy `foreach ($paths as $path) { passthru('php -l '.escapeshellarg($path), $exit); if ($exit !== 0) { exit($exit); } }`. Exit0; đủ18 dòng `No syntax errors detected`, marker `LINT_OK 18/18`. Supplement untracked: Node đọc sáu file mới, kiểm regex merge markers/trailing spaces: exit0 `NEW_FILE_WHITESPACE_OK 6/6`. Giữ EOF không newline của AppContext và public/index như HEAD; không format phần cũ ngoài diff.

`graphify update .` AST-only thực tế chạy bằng interpreter đã lưu: `$py=Get-Content graphify-out/.graphify_python; & $py -m graphify update .; exit $LASTEXITCODE`, quyền exec ngoài sandbox được auto-review chấp nhận. Exit0: re-extract18/288 code files; rebuilt4839nodes/15836edges/179communities. Cảnh báo view/index không có symbols và labels cũ chỉ là giới hạn extractor/nhãn, không chạy semantic extraction/LLM/label. Output/backup chỉ ở graphify-out đã gitignore.

Đối chiếu read-only snapshot397file đầu lượt và403file sau code cuối (rg --files --hidden, loại .git/vendor/storage/graphify-out/.env/research/node_modules; không hash secret .env): đúng19path thay đổi/thêm mới trong manifest, 0file mất, không source nào ngoài manifest đổi. `Resolve-Path .env` và cwd đều xác nhận project C:\Users\KhangNguyen\Downloads\cinema_booking; không in nội dung/secret .env. `git diff --check -- <19 path manifest>` exit0; warning CRLF→LF ở public/index là Git advisory, không có whitespace finding. HEAD vẫn850eec2b0fa274469770569f4c1dfa978936a46f.

Full suite được chạy sau tất cả regression, **đúng hai lần liên tiếp**, chưa sửa code giữa hai lần. Lệnh PowerShell thực tế truyền script PHP dưới qua here-string stdin vào:

```powershell
docker compose -f compose.verify.yaml -p cbcancelapiverify20261030a exec -T -e CINEMA_VERIFY_SERVER_UUID=ac980b57-d44b-11f1-bed6-eea7761b6d84 app php
exit $LASTEXITCODE
```

Script PHP có `$paths` =18path code/test/view/config theo bảng hash cuối (không gồm plan để được append bằng chứng trong khi code cố định), rồi:

```php
$hashes=static function()use($paths):array{$out=[];foreach($paths as $p){$h=hash_file('sha256',$p);if($h===false){throw new RuntimeException('HASH_FAILED');}$out[$p]=$h;}return $out;};
$frozen=$hashes();
echo 'CODE_SNAPSHOT_SHA256=',hash('sha256',json_encode($frozen,JSON_THROW_ON_ERROR)),PHP_EOL;
foreach([1,2] as $run){
    if($hashes()!==$frozen){throw new RuntimeException('CODE_CHANGED_BEFORE_FULL_SUITE');}
    echo 'FULL_RUN_',$run,'_SNAPSHOT_OK',PHP_EOL;
    passthru('vendor/bin/phpunit --colors=never --display-skipped --display-warnings --display-deprecations --display-incomplete',$exit);
    echo 'FULL_RUN_',$run,'_EXIT=',$exit,PHP_EOL;
    if($exit!==0){exit($exit);}
    if($hashes()!==$frozen){throw new RuntimeException('CODE_CHANGED_DURING_FULL_SUITE');}
}
echo 'FULL_PAIR_OK CODE_UNCHANGED 18/18',PHP_EOL;
```

Marker snapshot bắt đầu: `CODE_SNAPSHOT_SHA256=2ad84b2783820d9ea3d791131a8c74b9de301ecf7be581121780528355c57242`. Output/exit của cả cặp, hash host-container và postflight sẽ ghi ở phần tiếp theo sau khi process thật kết thúc; không dùng kết quả full suite M2d1b làm bằng chứng M2d2.

### Bổ sung contract Q17 sau cặp full suite đầu

Cặp trước sửa bổ sung đã kết thúc đầy đủ: run1 exit0 `OK (2109 tests, 31267 assertions)`,08:25.115/72MB; run2 exit0 cùng summary,08:17.558/72MB; parent exit0 `FULL_PAIR_OK CODE_UNCHANGED 18/18`. Không sửa code giữa cặp đó. Các dòng [seed] là output test seed/guard sẵn có trong default suite, không chạy seed/migrate standalone.

Khi đối chiếu literal Q17 phát hiện return với provider chưa triển khai nhưng chưa có session đi qua owner guard trước, trả401 thay vì404. Bổ sung assertion vào testReturnCannotConfirmFromBrowserSuccessFlag cho cả ba cổng chưa triển khai, không thêm test file/path. Lệnh cùng prefix PHPUnit ở trên + `--filter testReturnCannotConfirmFromBrowserSuccessFlag tests/Integration/Payment/PaymentRoutesTest.php`: RED exit1 `Tests: 1, Assertions: 11, Failures: 1.` body `{"ok":false,"error":"no_session"}`, actual401 expected404. Sau đó chỉ di chuyển owner() xuống sau guard provider trong PaymentController::returned. GREEN cùng lệnh exit0 `OK (1 test, 22 assertions)`; toàn PaymentRoutesTest exit0 `OK (35 tests, 608 assertions)`,00:24.899/16MB. Bất biến browser success không confirm và snapshot readonly giữ nguyên; thêm7assertion.

Theo quyền người dùng: code đổi sau cặp đầu ⇒ chạy lại **cả cặp** đúng hai full suite liên tiếp trên snapshot mới, giữ cả kết quả cặp cũ ở trên. Cặp cuối dùng đúng script/hash guard đã ghi; không sửa code giữa hai lần. Lint lại đủ18PHP: exit0 `LINT_OK 18/18`. Graphify AST update lại2/288file đã đổi; không semantic/docs extraction. Kết quả cặp cuối và postflight ở dưới.


### SHA256 snapshot code cuối M2d2

Hash host dưới đây được đọc trên snapshot cặp full suite cuối; không gồm chính plan. Đối chiếu container và postflight được xác nhận sau khi cặp kết thúc ở mục tiếp theo.

| Path | SHA256 host |
|---|---|
| app/Controllers/PaymentController.php | 5AED8AF89875398661EAF73DBE6AE0557A8E2D7C6B958B7E4E0DAA7A1148A7F9 |
| app/Services/Payment/PaymentReadService.php | 610B786CE403EBDD7CF6E442721773B4D54D01E43ED168AD74623CC4A8FE31CC |
| app/Services/Payment/PaymentService.php | D72C39352598442714EDB0FEE64397B26E243FF80B2FA802DFD465D451A48A05 |
| app/Services/Payment/PaymentGatewayRegistry.php | 969BDD29CD5C9AF7F48285D9EC7B3ACA7782C999D352149B96D6EDBE1CBC32E5 |
| app/Models/PaymentTransaction.php | 8B0456DAD6D79372E67D10B4F1B9EF64ADF5A6E4A2D85AE476873BE7357B36C7 |
| app/Core/AppContext.php | B9C81681BDBBC13852A0F74787005BE67517D69FEE9621373BE109AD4F6D1BF4 |
| public/index.php | 45517F876830453FEAE22F3AF82DC91BF47CC2C8D2DEC74F641321C4DD4EEFB3 |
| routes/web.php | 3EFE2D8DEA0C16C1C806D19C40342FA7FE809B680D994A2452E760107594EAAC |
| config/payment.php | 8AD4CB3EB768503D0D7DEFBF421D720D657BFB037F0DC9972D8BFDC0B1C8C1AC |
| app/Services/Payment/FakeGateway.php | 8E3987F15D43B2419FFC3F42D7ED800AAC5FCE5D920F178F9B70CE819C324638 |
| app/Views/payment/fake.php | AF5077916DC6AEEF56F664680A1EDA1676E6BA38D427145D7B675259131D8852 |
| app/Views/payment/return.php | 35907778C2F3ECE0016886BF84E3542CD0FC8B20927BD0432743FD590B695019 |
| tests/Integration/Payment/PaymentRoutesTest.php | 6B3BC167E19B3469B82B070D0C03399757EABFC4139339BC8351FBA9F4BA23E0 |
| tests/Integration/Payment/PaymentReadServiceTest.php | 3504DE3E524BFAF199B8A57171C4DC47FD4C4B65FD81E23ED1828C34622FD452 |
| tests/Unit/Payment/FakeGatewayTest.php | C1DE3F0D2067D6CEEFE7BCD749D46F692B6660EA8737FBCDF5E422ABF2DFB813 |
| tests/Unit/Payment/PaymentGatewayRegistryTest.php | 627DB05D374715BBFDB8BE637613372EFDC2CD9613705918434B8BD2CDF6C6EB |
| tests/Integration/Security/FrontControllerBootTest.php | ABF007CB276C94D1ADC2B81B483B836207E2928BBDE2144D26D4CB761C6DDFA9 |
| tests/Integration/Security/LogLeakTest.php | 9D2516C565B2D1C4506B438048A5C8C4BC665949193FB85D25AD49E378B4AFC9 |


### Kết quả cặp cuối và postflight M2d2

Snapshot cặp cuối: `CODE_SNAPSHOT_SHA256=26c1ccbb4ae93da0e39438652c44e5fd7bb800eee482074f54c0fa57111820b5` (script, lệnh và18path như trên).

| Full suite cuối | Exit | Output summary thật | Time / Memory |
|---|---:|---|---|
| Run1 | 0 | OK (2109 tests, 31274 assertions) | 08:10.778 / 72.00MB |
| Run2, ngay sau run1 | 0 | OK (2109 tests, 31274 assertions) | 08:05.788 / 72.00MB |

Parent exit0: `FULL_RUN_1_EXIT=0`, `FULL_RUN_2_SNAPSHOT_OK`, `FULL_RUN_2_EXIT=0`, `FULL_PAIR_OK CODE_UNCHANGED 18/18`. Không code edit giữa hai run và sau cặp cuối; chỉ append bằng chứng/status plan. Không skipped/warnings/deprecations/incomplete summary. Tổng lượt này có hai cặp: cặp đầu trước bổ sung Q17 và cặp cuối sau sửa; giữ đầy đủ cả bốn kết quả, không chọn bỏ lần cũ.

**Hash:** đọc host bằng Get-FileHash SHA256 cho từng path, container bằng PHP `hash_file('sha256',$path)` qua stdin `docker compose -f compose.verify.yaml -p cbcancelapiverify20261030a exec -T app php`; hai command exit0. Chuẩn hóa separator path và hoa/thường hex rồi so tự động: **18/18 code host=container**, mismatch=[], changedSinceFreeze=[]. Bảng18hash ở trên chính là hash snapshot cuối. Plan được đối chiếu thêm sau lần ghi cuối; self-hash plan nằm trong reply, không ghi vòng tròn vào chính file.

**Postflight chỉ đọc**, lệnh `... exec -T app php` stdin + `exit $LASTEXITCODE`, exit0. Guard env lại1/test/cinema_booking_test; require vendor/autoload.php, Database, rồi SELECT:

- `SELECT DATABASE() AS db,@@server_uuid AS uuid,IS_USED_LOCK('cinema_booking_test:fixture-dml') AS fixture_lock`; expected UUID vẫn từ hồ sơ duyệt, không tự lấy expected từ server.
- `SELECT COUNT(*) FROM <table>` lần lượt showtimes/bookings/payment_transactions/payment_notifications/payment_reviews/refunds/tickets/booking_access_tokens/outbox_messages/idempotency_keys; assert showtimes10/bookings2 và tám bảng còn lại0.
- `SELECT b.id,b.status,b.confirmed_payment_id AS payment_id,p.status AS payment_status FROM bookings b LEFT JOIN payment_transactions p ON p.id=b.confirmed_payment_id WHERE b.id IN(1877,1878) ORDER BY b.id`; assert hai row cancelled/null/null.

Output thật:

```text
POSTFLIGHT_OK {"identity":{"db":"cinema_booking_test","uuid":"ac980b57-d44b-11f1-bed6-eea7761b6d84","fixture_lock":null},"counts":{"showtimes":10,"bookings":2,"payment_transactions":0,"payment_notifications":0,"payment_reviews":0,"refunds":0,"tickets":0,"booking_access_tokens":0,"outbox_messages":0,"idempotency_keys":0},"bookings":[{"id":1877,"status":"cancelled","payment_id":null,"payment_status":null},{"id":1878,"status":"cancelled","payment_id":null,"payment_status":null}]}
```

Không chạy digest30bảng trong lượt này, không dùng hash DB M2d1b cũ làm bằng chứng mới. Fixture integration tự snapshot/cleanup theo guard hiện có; không xóa residue hoặc kill session ngoài fixture. Đối chiếu source lần cuối:397→403file, đúng19path manifest thay đổi/thêm, 0file mất, không path ngoài manifest thay đổi. AGENTS.md/docs/ai-tooling.md và untracked legacy giữ nguyên. TASKS/HANDOFF không ghi, index không stage, HEAD850eec2 giữ nguyên. Git diff --check cuối và working tree snapshot đọc lại sau ghi plan, ghi trong reply.

**Chưa kiểm / rủi ro còn lại:** chưa browser/jsdom và chưa UI tương tác/polling/demo (M2d3); chưa adapter thật (VNPay M3/payOS M4a, MoMo hoãn Q17); fake query cố ý không external ledger; timing integration vẫn dùng thời gian thật và có thể đỏ khi OS/DB stall dài. LogLeak Apache kiểm ba route với payload/query/Referer sentinel trên đường bị từ chối; fault-controller tạo lỗi chứa message nhạy cảm và output thực chỉ ghi class/code qua ExceptionSummary; chưa có assertion riêng đọc log file cho ca lỗi này. Chưa phải browser happy-flow/demo. Return/fake HTML là khung batch2.

**Cơ chế thực dùng trong batch M2d2:** đọc writing-plans (áp dụng plan đã duyệt, native execution), tdd + tests.md/mocking.md, run-tests, verification-before-completion và graphify. Harness thực chạy: PHPUnit trong stack verify, Router thật/Apache thật, FaultInjectingPdo/Statement có sẵn, Node traversal graph/whitespace self-check. Không jsdom/browser, không sub-agent, không hook/plugin Ponytail và không skill/package mới. Nguyên tắc Ponytail chỉ áp qua AGENTS: đọc trước, sửa nhỏ theo consumer, giữ safety/ownership và kiểm chứng thật.

**Trạng thái: READY_FOR_REVIEW M2d2.** Implementation và automated verification đã thực hiện như trên; review độc lập CHƯA chạy trong lượt writer, C1/C2/commit/official close CHƯA thực hiện. Reviewer phải là phiên khác (phiên này đã ghi M2d). M2d3 chưa bắt đầu; không đóng TASKS9.4/M2.

## Bàn giao M2d3 — 17/11/2026, writer Codex

### Phạm vi và snapshot

Writer duy nhất trong lượt này: Codex, không sub-agent. HEAD đầu lượt `1c2449167b94974b82469f61b60e2ed7c53450a8`, branch `feature/m2d-payment-jobs-routes-ui`; C1 M2d2 `3100585`. Đã đọc HANDOFF Phiên66, AGENTS hiện tại, plan/spec Q7/Q17, source/caller/test liên quan, tdd/tests.md/mocking.md, run-tests và verification-before-completion. Prompt writer đã duyệt các seam Router thật, DOM từ view thật, fetch/time/navigation boundaries và FaultInjectingPdo hiện có; không cần mở thêm seam production.

Manifest thực tế đúng15path: app/Controllers/CheckoutController.php; routes/web.php; app/Controllers/PaymentController.php; app/Views/booking/checkout.php; public/assets/js/checkout.js; app/Views/payment/return.php; app/Views/payment/fake.php; public/assets/js/payment-status.js; public/assets/js/fake-payment.js; tests/JavaScript/CheckoutPageTest.mjs; tests/JavaScript/PaymentStatusPageTest.mjs; tests/JavaScript/FakePaymentPageTest.mjs; tests/Integration/Booking/CheckoutPageTest.php; tests/Integration/Payment/PaymentRoutesTest.php; chính plan này. Không path phát sinh. Ba mutant JS nằm trong storage/logs/jsdom đã gitignore, theo quyền riêng; không thuộc C1. Không sửa TASKS/HANDOFF, AGENTS/docs/ai-tooling/legacy; không stage/commit/Git mutation, lifecycle/migrate/seed/demo standalone hoặc mở browser.

Preflight: sandbox chặn Docker Engine; cùng lệnh đã duyệt được auto-review cho phép chạy ngoài sandbox. `docker compose -f compose.verify.yaml -p cbcancelapiverify20261030a ps -a` exit0: app Up6h, db Up6h healthy. `... exec -T app printenv CINEMA_VERIFY_STACK CINEMA_APP_ENV CINEMA_DB_NAME` exit0: 1/test/cinema_booking_test. `... exec -T app php` stdin script require autoload+Database, SELECT DATABASE()/@@server_uuid/IS_USED_LOCK('cinema_booking_test:fixture-dml') xác nhận DB và UUID expected `ac980b57-d44b-11f1-bed6-eea7761b6d84`, lock NULL. Counts baseline showtimes10/bookings2; payment_transactions/payment_notifications/payment_reviews/refunds/tickets/booking_access_tokens/outbox_messages/idempotency_keys đều0. Compose bind mount/cwd/.env path đã đọc, không in/hash secret .env. Snapshot source đầu lượt403file lưu trong bộ nhớ tool, loại output/dependencies/secrets.

### M3-A đến M3-E và lựa chọn HTML

- M3-A: CheckoutController nhận chính registry được routes dựng; view nhận một attribute JSON code/label. JS chỉ dựng radio/label bằng DOM/textContent từ JSON, không hardcode cổng hoặc nhãn tương lai. Provider rỗng báo ngay và không có lựa chọn/nút pay, kể cả trước khi tạo đơn.
- M3-B: return/fake và phần checkout mới không if/foreach PHP. Fake có hai form cố định, field merchant_ref/amount_vnd/result/sig; test thay đúng các escape expression trong file view thật và fail setup nếu còn PHP/biến lạ. Return khung trạng thái ban đầu “Đang tải…”, review hidden do JSON điều khiển.
- M3-C: chỉ returned/fakePay bọc response lỗi của read() để render HTML; pay/status/fakeIpn và read() giữ JSON nguyên logic. Chọn gộp400/422 của trang về404 HTML, cùng errors/404 cho not-owner/notfound/provider/sai link. 503 dùng health/unavailable. 401 dùng khung return với booking code rỗng + thông báo hết phiên/link đăng nhập/trang chủ, setLayout(''); JS không fetch khi code rỗng, không cấp guest. Mọi response controller giữ no-store; fake giữ no-referrer. Assertion M2d2 đổi tương ứng từ JSON400/404 sang HTML404 và từ text pending_payment ban đầu sang booking-code/script contract. Không đổi logic pay/status/IPN/ACK hay guard batch2.
- M3-D: dừng trước G4; checklist bên dưới NOT_RUN, review phải là phiên khác. Chưa đóng9.4/M2, chưa C1/C2.
- M3-E: exec chỉ app của stack verify, PHPUnit fixture/targeted/regression và cặp full suite theo quyền; Node/jsdom host có sẵn, không cài npm/dependency.

### Lệnh harness và RED/GREEN mới

Prefix PHPUnit: `docker compose -f compose.verify.yaml -p cbcancelapiverify20261030a exec -T -e CINEMA_VERIFY_SERVER_UUID=ac980b57-d44b-11f1-bed6-eea7761b6d84 app vendor/bin/phpunit --colors=never --display-skipped --display-warnings --display-deprecations --display-incomplete`. Lệnh đơn theo sau `exit $LASTEXITCODE`; nhóm ghi TARGET_EXIT riêng và dừng khi khác0. PHP8.4.13/PHPUnit10.5.66. Không dùng kết quả cũ làm bằng chứng mới.

| Slice / arguments hoặc command | Exit | Output thật |
|---|---:|---|
| RED `--filter testCheckoutProvidesOnlyImplementedEnabledProviders tests/Integration/Booking/CheckoutPageTest.php` | 1 | Tests: 1, Assertions: 2, Failures: 1. Attribute regex actual0 expected1 |
| RED `--filter testPaymentPagesHaveScriptAndHtmlErrorContracts tests/Integration/Payment/PaymentRoutesTest.php` | 1 | Tests: 1, Assertions: 12, Failures: 1. Thiếu /assets/js/payment-status.js trong HTML |
| GREEN `tests/Integration/Booking/CheckoutPageTest.php` | 0 | OK (11 tests, 45 assertions) |
| GREEN routes sau HTML slice | 0 | OK (36 tests, 637 assertions) |
| RED `node tests/JavaScript/CheckoutPageTest.mjs` | 1 | 71/84 checks passed; provider/payment button/pay body/CSRF/key/deadline/navigation assertions fail, M1c giữ xanh |
| GREEN checkout JS lần đầu / sau thêm storage+custom-header checks | 0 / 0 | 84/84 checks passed / 86/86 checks passed |
| RED `node tests/JavaScript/PaymentStatusPageTest.mjs` | 1 | 5/23 checks passed; initial read/poll interval/terminal/retry/session/pagehide assertions fail |
| GREEN cùng status test | 0 | 23/23 checks passed |
| RED `node tests/JavaScript/FakePaymentPageTest.mjs` | 1 | 7/24 checks passed; signed POST/double submit/accepted navigation/error rendering fail |
| GREEN cùng fake test | 0 | 24/24 checks passed |
| `--filter testGuestPaymentDemoThroughRouterAndSignedPage tests/Integration/Payment/PaymentRoutesTest.php` | 0 | OK (2 tests, 76 assertions); contract demo trên core đã GREEN, không dựng RED giả |
| routes cuối sau demo+HTML error/no-leak/fault503 | 0 | OK (39 tests, 744 assertions), 00:26.383/16MB |

JS dùng `$env:NODE_PATH=(Join-Path (Get-Location) 'storage/logs/jsdom/node_modules')` và chạy node trực tiếp trên host. Hai script mới chưa tồn tại ở RED: harness dùng nguồn rỗng để các assertion hành vi fail; không tính missing-file/class/jsdom/setup là RED. DOM luôn từ view thật. Navigation jsdom không hỗ trợ được thay đúng lời gọi `window.location.assign(` thành hàm quan sát trong bộ nhớ test, không seam production. Fetch/time là boundaries có fake điều khiển; polling test không sleep3s thật. Các lỗi chưa tải/mất mạng không tự coi paid.

Demo Router thật tạo hold/booking qua API với CSRF, pay fake có idempotency key, GET fake page readonly, đọc các signed field từ HTML đó rồi IPN; forged browser success không đổi DB. Success xác nhận đúng2tickets=2booking_items, sold đúng tập2ghế, đúng1outbox/1guest access token. Replay IPN không thêm vé/outbox/token. Fail IPN giữ booking pending_payment, attempt failed,0tickets/outbox/token. Không in token/signature ra output.

### Bằng chứng độ nhạy bằng bản JS đột biến

PowerShell đọc source rồi Replace có guard target tồn tại, ghi UTF8 không BOM vào storage/logs/jsdom. Không sửa source production khi mutation.

| Env override → mutant | Đột biến | Exit / kết quả thật |
|---|---|---|
| CHECKOUT_JS=storage/logs/jsdom/m2d3-checkout-key-mutant.js → CheckoutPageTest.mjs | Header Idempotency-Key luôn random mới mỗi lần | 1;83/86; fail retry key/reload key/storage-blocked in-memory key |
| PAYMENT_STATUS_JS=storage/logs/jsdom/m2d3-status-delay-mutant.js → PaymentStatusPageTest.mjs | setTimeout poll3000→1ms | 1;15/23; fail chu kỳ3000 và chuỗi poll/terminal/retry phụ thuộc |
| FAKE_PAYMENT_JS=storage/logs/jsdom/m2d3-fake-ack-mutant.js → FakePaymentPageTest.mjs | Bỏ payload.ok===true guard | 1;20/24; ok:false và ok:'true' điều hướng sai bị bắt |

Regression JS cuối chạy đúng source production (không env override), từng command ghi EXIT: CheckoutPageTest86/86; PaymentStatusPageTest23/23; FakePaymentPageTest24/24; SeatMapCheckoutLinkTest5/5; AdminMoviesPageTest180/180; AdminRoomsPageTest93/93; AdminShowtimeDatetimeRoundTripTest16/16. Cả7command exit0, tổng427checks. Không có setup errors.

Lint8PHP trong manifest bằng stdin PHP vòng lặp passthru php-l trong app: exit0, đủ8 dòng No syntax errors detected và marker LINT_OK8/8. `git diff --check -- <15path>` exit0; CRLF→LF view chỉ advisory. Graph query đã chạy qua interpreter graphify lưu sẵn ngoài sandbox (query readonly exit0,8nodes cho checkout/controller). Graph AST update cuối sẽ ghi kết quả bên dưới. Regression PHPUnit/cặp full suite/hash/postflight còn chờ process thực tế, chưa tuyên bố đạt.

### Checklist G4 cho người dùng — NOT_RUN

Chỉ thực hiện sau review và quyền setup/browser/demo riêng. Không dùng quyền test fixture để tạo demo/cleanup standalone.

| Bước | Thao tác / bằng chứng cần ghi | PASS/FAIL |
|---|---|---|
| G4-0 | Xác minh compose identity/DB/UUID và setup expose verify đã được duyệt riêng; fixture demo có chủ sở hữu/cleanup rõ | |
| G4-1 | Guest giữ ghế→checkout combo/liên hệ→tạo đơn; chỉ provider server cho phép; fake success→return confirmed; tickets=items, sold đúng tập,1outbox/1guest token (user0token), không in raw secret | |
| G4-2 | Fake fail giữ booking pending, attempt failed; chỉ tạo mới khi≥120s; abandon/đóng browser không confirm; pending/unknown không đổi cổng mù | |
| G4-3 | Reload/double-click pay và replay IPN không nhân resource/vé/outbox; query success=true không xác nhận | |
| G4-4 | Qua hạn: scheduler thu hồi allocation/đóng attempt/reconcile; capture muộn→review+refund requested, không vé; ghếA đã vềB giữ nguyên; không hiện “đã hoàn tiền” | |
| G4-5 | Mất mạng/503 poll hoặc IPN không paid giả; thử lại phục hồi; hết session không tạo guest/lộ đơn; login cùng session giữ quyền | |
| G4-6 | 375px không tràn; radio/nút dùng bàn phím, focus/error/aria-live rõ; pagehide không poll nền | |

Mọi hàng G4 đang NOT_RUN; cột PASS/FAIL cố ý để trống.
### Regression PHP và graph AST cuối

Cùng prefix PHPUnit và nhóm foreach tuần tự trong một PowerShell process, ghi TARGET_EXIT sau từng process, dừng nếu khác0. Không chạy PHPUnit đồng thời trên shared verify DB.

| Target | Exit | Summary / thời gian |
|---|---:|---|
| tests/Integration/Payment/ | 0 | OK (197 tests, 3898 assertions),02:59.268/20MB |
| tests/Integration/Booking/ | 0 | OK (88 tests, 2568 assertions),00:48.763/18MB |
| tests/Integration/Hold/ | 0 | OK (119 tests, 2817 assertions),01:00.088/18MB |
| tests/Unit/Payment/ | 0 | OK (38 tests, 92 assertions),00:00.940/8MB |
| tests/Integration/Auth/PermissionMatrixTest.php | 0 | OK (19 tests, 539 assertions),00:05.549/10MB |
| tests/Integration/Security/ | 0 | OK (21 tests, 267 assertions),00:07.076/8MB |

Không summary skipped/warnings/deprecations/incomplete. Error_log unavailable/commit unknown/1213 ở các ca fault là output ca test, không bị dùng thay exit/summary.

`$gp=(Get-Content -Raw graphify-out/.graphify_python).Trim(); & $gp -m graphify update .; exit $LASTEXITCODE` chạy ngoài sandbox theo quyền đã duyệt, exit0. AST-only re-extract14/292codefiles, graph4871nodes/15934edges/182communities; backup và output trong graphify-out đã gitignore. Cảnh báo4file không có symbol và label cũ là giới hạn extractor/label; không chạy graphify label/semantic/docs extraction/LLM.

Đối chiếu source403→407file: đúng15path manifest thay đổi/thêm,0file mất,0path ngoài manifest.14path code/test/view/JS đã đọc SHA256 host và container trước cặp full suite. Snapshot cặp full `3c9e78d4a599e904598dabfafba1dec2847f9f2d996c78f927c1abc2bc917572` là SHA256 của JSON map14hash uppercase theo thứ tự manifest. Script stdin PHP giữ `$frozen`, lặp[1,2], so hash trước/sau mỗi run, passthru full command không target, dừng ngay nếu exit khác0; không chứa plan để có thể append bằng chứng. Chỉ cập nhật plan trong lúc suite chạy, không sửa code/tests/JS/views. Kết quả thật của hai run được ghi sau process kết thúc.
### Giới hạn phạm vi trước controller

M3-C thay response của hai method HTML, không đổi hook/guard M2d2 theo lệnh rõ trong prompt. Nếu PDOException xảy ra ngay trong loadSession của hook routes/web.php thì response503JSON hiện có được trả trước controller, nên pageResponse không thể đổi nó thành HTML. Đã hỏi người dùng về việc cho phép đổi riêng định dạng503 hai path HTML trong hook; tới lúc cố định code chưa có phê duyệt mở rộng, vì vậy giữ nguyên hook. Đây là giới hạn được ghi công khai, không lấy test controller503HTML làm bằng chứng cho lỗi session-storage ở hook. Cần reviewer/Opus đối chiếu cách hiểu ranh giới M3-C trước G4; nếu người dùng duyệt thay đổi phải cập nhật source/test và chạy lại verification/cả cặp suite trên snapshot mới.
### Cặp full suite liên tiếp — kết quả mới

Lệnh thực tế: PowerShell here-string PHP stdin qua `docker compose -f compose.verify.yaml -p cbcancelapiverify20261030a exec -T -e CINEMA_VERIFY_SERVER_UUID=ac980b57-d44b-11f1-bed6-eea7761b6d84 app php`, theo sau `exit $LASTEXITCODE`. PHP kiểm env+UUID, đóng reference DB preflight, hash14path; foreach[1,2] so `$hashes()!==$frozen` trước/sau, passthru `vendor/bin/phpunit --colors=never --display-skipped --display-warnings --display-deprecations --display-incomplete`, in FULL_RUN_n_EXIT và dừng ngay exit khác0. Không sửa14path giữa hai run.

Run1 exit0 `OK (2114 tests, 31420 assertions)`,07:43.174/72.00MB. Marker thật `FULL_RUN_1_EXIT=0`, `FULL_RUN_2_SNAPSHOT_OK`; run2 bắt đầu ngay sau hash guard, chưa lấy kết quả run1 làm kết luận run2. Các dòng [seed]/seed-wave là test seed/guard có sẵn trong default full suite; không chạy seed/migrate standalone. Không skipped/warnings/deprecations/incomplete summary của run1.

Run2 exit0 `OK (2114 tests, 31420 assertions)`,07:42.764/72.00MB. Parent exit0; markers thật `FULL_RUN_2_EXIT=0`, `FULL_PAIR_OK CODE_UNCHANGED 14/14`. Đúng hai full suite liên tiếp trên snapshot cuối; không sửa14path trong/sau cặp và không có cặp cũ bị bỏ qua. Không summary skipped/warnings/deprecations/incomplete. Không coi log fault/seed-test là standalone command hoặc bằng chứng thay summary.

### SHA256 code/test/view/JS cuối và postflight

Đã so tự động14hash host Get-FileHash SHA256 với FINAL_HASHES từ container sau cặp full: **14/14 khớp**, không thay đổi so freeze; path/hex chuẩn hóa. Không gồm plan để tránh self-hash vòng tròn.

| Path | SHA256 host |
|---|---|
| app/Controllers/CheckoutController.php | B96D246EB906AD89E767807DAC581DFC5FDC61B0765E6C50FEFA67F57D68B0D3 |
| routes/web.php | F7605A22F5079E9E456ED17D0E33623C7DA1287B8BC6F83FEB15FFA41E563517 |
| app/Controllers/PaymentController.php | 718E10DAF083528B5328ED23A54AC377A54C90D96E08F8CF3810FA57B54C6678 |
| app/Views/booking/checkout.php | 08A224157161907D3D2294CDFCC287AE1F6D66C80608DD86D49630AC9AE97F71 |
| public/assets/js/checkout.js | D3A91D0C5C04584AB2AE05EE45589697CD8DB9750512FFBF503A72B864F0F92E |
| app/Views/payment/return.php | 6B2E5CF317EA45037C32488CF6D9BB8C69E40AFD3D9C55C533BCE79AF1642976 |
| app/Views/payment/fake.php | FEB697DEDD2A1C6F8053EB3479CBD23DF3615C291513BEE2E5A1F53C422BB33E |
| public/assets/js/payment-status.js | 6E491895F87797AF4C9DEB446A4C622C7E32C47AC38AA597D111253BAC35B4AC |
| public/assets/js/fake-payment.js | 4BD4140A7965677129D8FFFD53BD3C28A3EDFA3A1AD93514F0A095A611619C00 |
| tests/JavaScript/CheckoutPageTest.mjs | 2CEB13E9E7984247C6C3E940925196073BE8E6F4C1C86E4EC4EB79DC90E3B792 |
| tests/JavaScript/PaymentStatusPageTest.mjs | BC99A917DBE4058A83F3EF9DF5966DFAA0123BA502152CE7D6B0BF3BFFACA052 |
| tests/JavaScript/FakePaymentPageTest.mjs | 6790084BBFB6C1BBCE9044D18A363D3D02F450358AC30CFCF691C5831186FE71 |
| tests/Integration/Booking/CheckoutPageTest.php | 646712F81BEFAC81BE6C602DEE77F827C5618A309282B2C2489BD7A8344FEC83 |
| tests/Integration/Payment/PaymentRoutesTest.php | 239670E244A32115DDC3409F3725A02E259EA0817BAFE5ECFC5E22A2691EF791 |

Postflight mới: cùng prefix `... exec -T app php` stdin + exit LASTEXITCODE, exit0 `POSTFLIGHT_OK`. Guard env1/test/cinema_booking_test; SELECT DATABASE()/@@server_uuid/fixture lock xác nhận UUID expected ac980b57-d44b-11f1-bed6-eea7761b6d84, fixture_lock NULL. Counts showtimes10/bookings2; payment_transactions/payment_notifications/payment_reviews/refunds/tickets/booking_access_tokens/outbox_messages/idempotency_keys đều0, bằng baseline đầu lượt. Booking1877/1878 vẫn cancelled, confirmed_payment_id/payment_status NULL. Không cleanup/kill session hay ghi DB ngoài fixture; không dùng digest30bảng cũ làm bằng chứng mới. Phạm vi postflight là identity/counts/hai booking và snapshot/cleanup guards do fixture tự kiểm, không phải fresh digest toàn bộ DB.

Git diff-check trong scope15path exit0; trạng thái cuối/index/HEAD được đọc lại sau lần append này trong reply. Lượt này không sửa các mục bàn giao cũ: diff plan chỉ dòng trạng thái đầu và append từ mục M2d3. AGENTS/docs/ai-tooling và legacy nằm ngoài batch và được bảo toàn; source403→407 chỉ15path manifest thay đổi/thêm,0file mất. Plan có bảng hash14path và checklist G4 để trống; self-hash plan lấy sau ghi cuối.

### Chưa kiểm và trạng thái bàn giao

- **G4/browser NOT_RUN:** chưa expose browser/runtime setup/demo standalone; chưa chứng minh CSS375px/keyboard/focus bằng browser. jsdom dùng DOM thật, không render CSS. Bảy hàng checklist phía trên không được đánh dấu PASS.
- Fake query vẫn not_found, không external ledger; tiền/vé được demo qua IPN signed page và Router test, không chứng minh adapter/thanh toán thật. Không thêm nhãn/cổng tương lai theo Q17.
- Guard loadSession trước controller vẫn có nhánh503JSON như mục giới hạn phạm vi; chưa có quyền đổi guard. Các lỗi trong returned/fakePay đã chuyển HTML và được test, không đánh đồng hai seam.
- Timing/race integration dùng đồng hồ thật như harness hiện có; hai suite đạt không chứng minh hết mọi tình huống stall dài. Không đổi fixture safety, transaction/service/Registry/Model/config hay logic ACK để làm test qua.
- Cơ chế thực dùng trong lượt writer: tdd + tests.md/mocking.md, run-tests, verification-before-completion; harness Node/jsdom host/fake time+fetch+navigation và PHPUnit Router/FaultInjectingPdo thật trong verify stack; graphify query+update AST. Không sub-agent trong lượt writer, không hook/plugin Ponytail hoặc package/skill mới. Nguyên tắc Ponytail chỉ áp qua AGENTS: đọc caller/source trước, thay đổi nhỏ theo consumer và kiểm chứng thật.

**Trạng thái: READY_FOR_REVIEW M2d3 trong manifest đã duyệt; giới hạn hook503JSON đã ghi rõ để reviewer/Opus chốt.** Implementation và automated verification đã thực hiện với bằng chứng mới ở trên. Review độc lập CHƯA chạy (writer không tự review độc lập); G4 NOT_RUN; C1/C2/Git mutation CHƯA thực hiện; TASKS9.4/M2 vẫn mở. Tiếp theo: reviewer phiên Codex khác → G4 người dùng/setup duyệt riêng → C1/C2 do Opus khi được duyệt, chỉ đóng9.4 sau tất cả acceptance.

## Bổ sung M2d3 — 18/11/2026: HTML503 tại hook payment

Người dùng duyệt phương án2 trong trả lời câu hỏi phạm vi: chỉ khi loadSession ném PDOException trong nhánh hook payment của routes/web.php, /payments/return và /payments/fake/pay trả503HTML dùng view health/unavailable với setLayout('') và Cache-Control:no-store; fake thêm Referrer-Policy:no-referrer. /api/bookings/pay và /api/bookings/payment-status tiếp tục503JSON nguyên body {"ok":false}. Không đổi log, logic session, thứ tự guard hay route nào khác. Quyết định này thay thế giới hạn hook503JSON cho hai trang đã ghi trong bàn giao17/11; giữ nguyên các đoạn lịch sử phía trên.

Phạm vi bổ sung đúng3path đã có trong manifest15: routes/web.php; tests/Integration/Payment/PaymentRoutesTest.php; plan này. Test được viết trước patch production, DataProvider sessionStorageFailureRoutes có4case: GET return HTML, GET fake page HTML, POST pay API JSON, GET status API JSON. Router thật nhận AppContext/FaultInjectingPdo có sẵn, tiêm PDOException ngay SELECT user_sessions; assert503/no-store/no Set-Cookie, đúng format/body/template, no-referrer chỉ fake, snapshot DB không đổi. Không thêm seam production hoặc sửa helper.

### Verification của lượt bổ sung

- SOURCE_INSPECTION: đọc live HEAD/status, AGENTS, hook/caller/view/Request session lookup và FaultInjectingPdo. HEAD vẫn1c2449167b94974b82469f61b60e2ed7c53450a8. Bảo toàn toàn bộ dirty/untracked hiện có; không Git mutation, không sửa TASKS/HANDOFF.
- git diff --check -- routes/web.php tests/Integration/Payment/PaymentRoutesTest.php: exit0. Kiểm diff cho thấy production chỉ thêm nhánh format trong catch đã chỉ định; log và JSON fallback giữ nguyên.
- PHP lint, PHPUnit RED/GREEN/regression, cặp full suite mới, hash container/postflight và graphify AST update: **NOT_RUN trong lượt bổ sung**. AGENTS6.2.1/6.2.3 và prompt writer quy định quyền runtime chỉ hiệu lực trong lượt được duyệt; câu trả lời18/11 duyệt thay đổi source/test/plan nhưng chưa cấp lại runtime. Đã gửi câu hỏi xin quyền verification trong lượt này, chưa nhận câu trả lời tại checkpoint này. Không dùng hai full suite17/11 làm bằng chứng cho code mới; chưa có RED runtime, không gọi test-first source là RED-GREEN đã chạy.
- Harness dự kiến: PHPUnit --filter testPaymentHookSessionStorageFailurePreservesResponseFormat tests/Integration/Payment/PaymentRoutesTest.php, rồi toàn PaymentRoutesTest/Security trên stack verify cbcancelapiverify20261030a; preflight expected UUID ac980b57-d44b-11f1-bed6-eea7761b6d84. Khi được duyệt runtime cần chứng minh RED trên snapshot chưa có nhánh HTML bằng bản sao trong bộ nhớ, không tự restore hay ghi đè working tree; sau đó GREEN code thật. Cần hai full suite liên tiếp mới vì snapshot production đã đổi, giữ cả kết quả cặp trước trong lịch sử.

| Path thay đổi code/test lượt bổ sung | SHA256 host mới |
|---|---|
| routes/web.php | 59B06A85FE0F2AA8E1080FAACA627C8BBEA8A42C38DF9E11BFFE4F2B1D85625B |
| tests/Integration/Payment/PaymentRoutesTest.php | 621BCFAA32ABE0FBCB72DEB04FB03A2ED555FA9C82F2270851A77F8390D8C821 |

**Trạng thái bổ sung: SOURCE_IMPLEMENTED, VERIFICATION_PENDING (chờ quyền runtime lượt mới).** READY_FOR_REVIEW17/11 chỉ là trạng thái snapshot trước sửa; chưa tái xác nhận cho snapshot18/11. Review độc lập/G4/commit/đóng9.4 vẫn chưa thực hiện. Cơ chế thực dùng lượt này: tdd (test source trước production, chưa runtime RED/GREEN), verification-before-completion (không tuyên bố test pass), Git/hash/diff chỉ đọc; đã đọc run-tests để xác định gate. Chưa chạy test harness, graphify, sub-agent hay hook/plugin Ponytail trong lượt bổ sung.
## Verification bổ sung M2d3 — 18/11/2026, sau duyệt runtime

Người dùng đã trả lời duyệt verification đầy đủ trong đúng M3-E: chỉ ps-a/exec-T app stack cbcancelapiverify20261030a, không lifecycle/execDMLdb/demo standalone/container browser. Có quyền preflight, RED/GREEN/regression PaymentRoutes/Security, lint/hash/postflight, graphify AST update và hai full suite liên tiếp cùng snapshot cuối. Phần VERIFICATION_PENDING phía trên là checkpoint trước khi quyền này được cấp; giữ nguyên lịch sử.

### Preflight và RED/GREEN

HEAD vẫn1c2449167b94974b82469f61b60e2ed7c53450a8. `docker compose -f compose.verify.yaml -p cbcancelapiverify20261030a ps -a` + exec-T app printenv CINEMA_VERIFY_STACK/CINEMA_APP_ENV/CINEMA_DB_NAME: exit0, app Up7h/db Up7h healthy, env1/test/cinema_booking_test. PHP stdin qua exec-T app require autoload+Database, guard env, SELECT DATABASE()/@@server_uuid/IS_USED_LOCK('cinema_booking_test:fixture-dml'): exit0 PREFLIGHT_OK, expected UUID ac980b57-d44b-11f1-bed6-eea7761b6d84 khớp, lockNULL. Baseline showtimes10/bookings2; payment_transactions/payment_notifications/payment_reviews/refunds/tickets/booking_access_tokens/outbox_messages/idempotency_keys đều0. Không đọc/in secret.env.

RED không ghi hay restore source: PHP stdin đọc routes/web.php, chuẩn hóa newline trong bộ nhớ, xác nhận đúng1nhánh HTML mới rồi bỏ nhánh đó bằng exact replacement; eval closure với __DIR__ trỏ đúng thư mục routes. Đọc PaymentRoutesTest trong bộ nhớ, đổi tên lớp PaymentHookFormatRedTest và thay đúng1biểu thức require router bằng closure đột biến; __DIR__ của test giữ đúng thư mục thật. Với từng4case DataProvider, khởi tạo TestCase, invoke setUp, gọi đúng method test, finally invoke tearDown. Chỉ bắt PHPUnit AssertionFailedError là RED; lỗi harness khác không bị coi là RED. Không dùng TextUI cho bước RED thủ công này, không báo nó là một full PHPUnit suite.

Lệnh RED: PowerShell here-string PHP stdin → `docker compose -f compose.verify.yaml -p cbcancelapiverify20261030a exec -T -e CINEMA_VERIFY_SERVER_UUID=ac980b57-d44b-11f1-bed6-eea7761b6d84 app php`, theo sau exit LASTEXITCODE. Exit1 như dự kiến. Output thật:

```text
RED_ASSERTION_FAIL return HTML: Failed asserting that two strings are identical.
RED_ASSERTION_FAIL fake page HTML: Failed asserting that two strings are identical.
RED_CONTROL_PASS pay API JSON
RED_CONTROL_PASS status API JSON
RED_SUMMARY cases=4 failures=2 controls_pass=2
```

Hai assertion fail ở Content-Type: nhánh trước sửa chỉ JSON, trong khi hai trang yêu cầu text/html; hai API là control giữ xanh. Các log session storage failure chỉ chứa class/code/SQLSTATE/driver, log production không đổi. Không missing class/setup error, không production querystring seam và không file tạm source.

Prefix PHPUnit GREEN/regression: `docker compose -f compose.verify.yaml -p cbcancelapiverify20261030a exec -T -e CINEMA_VERIFY_SERVER_UUID=ac980b57-d44b-11f1-bed6-eea7761b6d84 app vendor/bin/phpunit --colors=never --display-skipped --display-warnings --display-deprecations --display-incomplete`. PowerShell foreach chạy tuần tự từng process, ghi TARGET_EXIT và dừng nếu khác0.

| Arguments | Exit | Output thật |
|---|---:|---|
| --filter testPaymentHookSessionStorageFailurePreservesResponseFormat tests/Integration/Payment/PaymentRoutesTest.php | 0 | OK (4 tests, 72 assertions),00:01.655/14MB |
| tests/Integration/Payment/PaymentRoutesTest.php | 0 | OK (43 tests, 816 assertions),00:30.411/16MB |

Lint source mới qua PHP stdin vòng lặp passthru php-l trong app: routes/web.php + tests/Integration/Payment/PaymentRoutesTest.php, exit0, đủ2dòng No syntax errors detected và LINT_OK2/2. Graphify AST update qua interpreter đã lưu chạy thực exit0, re-extract2/292file; graph4873nodes/15945edges/183communities. Chỉ output/backup graphify-out đã gitignore; không semantic/docs extraction/label/LLM. Cảnh báo label cũ không được dùng làm bằng chứng code.

Snapshot source407file và14hash code/test/view/JS của manifest đã đóng băng trước full suite; chỉ plan được append trong lúc verification chạy. Không sửa source sau RED/GREEN; cặp suite17/11 vẫn giữ đầy đủ trong lịch sử và không đại diện cho snapshot18/11. Kết quả Security và hai full suite mới sẽ ghi sau process kết thúc thật.
Security regression cùng prefix: exit0 `OK (21 tests, 267 assertions)`,00:07.740/8MB. Parent nhóm targeted/regression exit0, cả3TARGET_EXIT=0. Không summary skipped/warnings/deprecations/incomplete. Git diff-check scope3path exit0 sau append bằng chứng.

### Cặp full suite snapshot18/11

Lệnh PowerShell here-string PHP stdin → `docker compose -f compose.verify.yaml -p cbcancelapiverify20261030a exec -T -e CINEMA_VERIFY_SERVER_UUID=ac980b57-d44b-11f1-bed6-eea7761b6d84 app php`; theo sau exit LASTEXITCODE. Script guard env+UUID bằng SELECT, đóng reference connection preflight, hash14path theo thứ tự manifest; foreach[1,2] kiểmhash trước/sau, passthru full PHPUnit command không target như prefix trên, in FULL_RUN_n_EXIT, dừng nếu khác0; chỉ in FULL_PAIR_OK khi cả hai run đã đạt và code không đổi. Plan không nằm trong frozen map để append evidence.

Marker bắt đầu thật `CODE_SNAPSHOT_SHA256=66e4a09990e2c881de02a961275b9fac830a5bbc2f9a02f0158892c7b8898b93`, `FULL_RUN_1_SNAPSHOT_OK`. Không sửa source trong cặp; chưa tuyên bố full suite18/11 đạt khi process chưa xong. Cặp17/11 vẫn giữ nguyên số2114tests/31420assertions và thời gian từngrun ở trên; không chọn bỏ kết quả lịch sử.
Run1 của snapshot18/11 exit0 `OK (2118 tests, 31492 assertions)`,08:41.278/72.00MB. Marker FULL_RUN_1_EXIT=0 và FULL_RUN_2_SNAPSHOT_OK xác nhận run2 bắt đầu ngay sau hash guard, không sửa14path giữa hai run. Không skipped/warnings/deprecations/incomplete summary. Các dòng seed/seed-wave là output ca test seed/guard trong full suite mặc định; không có lệnh seed/migrate standalone được chạy trong lượt verification. Run2 đang chạy, chưa suy kết quả từ run1.

### Kết quả cuối snapshot18/11 và SHA256

| Full suite liên tiếp | Exit | Summary thật | Time / Memory |
|---|---:|---|---|
| Run1 | 0 | OK (2118 tests, 31492 assertions) | 08:41.278 / 72.00MB |
| Run2 ngay sau run1 | 0 | OK (2118 tests, 31492 assertions) | 08:31.934 / 72.00MB |

Parent exit0; marker thật FULL_RUN_2_EXIT=0 và FULL_PAIR_OK CODE_UNCHANGED14/14. Không code edit giữa hai run hoặc sau cặp; không skipped/warnings/deprecations/incomplete summary. Chỉ có đúng một cặp full mới trong lượt verification18/11; cặp17/11 được giữ nguyên như bằng chứng snapshot trước sửa, không thay thế hoặc bỏ lịch sử.

FINAL_HASHES của container sau cả cặp đã so tự động với14hash host đóng băng: **14/14 khớp**. Hai path code/test đổi so snapshot17/11 là routes/web.php và PaymentRoutesTest.php;12path code/JS/view/test khác không đổi. Plan không nằm trong map để tránh self-hash vòng tròn; self-hash plan đọc sau lần ghi cuối.

| Path | SHA256 host |
|---|---|
| app/Controllers/CheckoutController.php | B96D246EB906AD89E767807DAC581DFC5FDC61B0765E6C50FEFA67F57D68B0D3 |
| routes/web.php | 59B06A85FE0F2AA8E1080FAACA627C8BBEA8A42C38DF9E11BFFE4F2B1D85625B |
| app/Controllers/PaymentController.php | 718E10DAF083528B5328ED23A54AC377A54C90D96E08F8CF3810FA57B54C6678 |
| app/Views/booking/checkout.php | 08A224157161907D3D2294CDFCC287AE1F6D66C80608DD86D49630AC9AE97F71 |
| public/assets/js/checkout.js | D3A91D0C5C04584AB2AE05EE45589697CD8DB9750512FFBF503A72B864F0F92E |
| app/Views/payment/return.php | 6B2E5CF317EA45037C32488CF6D9BB8C69E40AFD3D9C55C533BCE79AF1642976 |
| app/Views/payment/fake.php | FEB697DEDD2A1C6F8053EB3479CBD23DF3615C291513BEE2E5A1F53C422BB33E |
| public/assets/js/payment-status.js | 6E491895F87797AF4C9DEB446A4C622C7E32C47AC38AA597D111253BAC35B4AC |
| public/assets/js/fake-payment.js | 4BD4140A7965677129D8FFFD53BD3C28A3EDFA3A1AD93514F0A095A611619C00 |
| tests/JavaScript/CheckoutPageTest.mjs | 2CEB13E9E7984247C6C3E940925196073BE8E6F4C1C86E4EC4EB79DC90E3B792 |
| tests/JavaScript/PaymentStatusPageTest.mjs | BC99A917DBE4058A83F3EF9DF5966DFAA0123BA502152CE7D6B0BF3BFFACA052 |
| tests/JavaScript/FakePaymentPageTest.mjs | 6790084BBFB6C1BBCE9044D18A363D3D02F450358AC30CFCF691C5831186FE71 |
| tests/Integration/Booking/CheckoutPageTest.php | 646712F81BEFAC81BE6C602DEE77F827C5618A309282B2C2489BD7A8344FEC83 |
| tests/Integration/Payment/PaymentRoutesTest.php | 621BCFAA32ABE0FBCB72DEB04FB03A2ED555FA9C82F2270851A77F8390D8C821 |

Postflight thực chạy cùng prefix exec-T app php qua stdin, exit0 POSTFLIGHT_OK. Env1/test/cinema_booking_test và UUID expected ac980b57-d44b-11f1-bed6-eea7761b6d84 khớp; fixture_lock NULL. Counts bằng baseline: showtimes10/bookings2, payment_transactions/payment_notifications/payment_reviews/refunds/tickets/booking_access_tokens/outbox_messages/idempotency_keys đều0. Booking1877/1878 giữ cancelled, payment_id/payment_status NULL. Không cleanup/kill session; chỉ SELECT, không digest toànDB. Safety/cleanup của test dùng fixture hiện có, không nới guard để suite xanh.

Git diff-check scope routes/test/plan đọc lại sau append cuối; host hashes/source snapshot được kiểm lại cùng lúc để phát hiện drift ngoài phạm vi. Không Git mutation, không ghi TASKS/HANDOFF, không thay đổi AGENTS/docs-ai-tooling hoặc untracked legacy. HEAD1c2449167b94974b82469f61b60e2ed7c53450a8; index được kiểm bằng Git read-only.

**Giới hạn hook503JSON cho hai trang đã được giải quyết theo duyệt18/11:** loadSession PDOException tại return/fake page trả503HTML đúng template/no-store; fake no-referrer. Hai API vẫn503JSON nguyên body. Không còn quyết định phạm vi M3-C này chờ chốt; các đoạn nói chưa có quyền/VERIFICATION_PENDING ở trên chỉ là lịch sử trước phê duyệt và trước runtime.

**Trạng thái cuối: READY_FOR_REVIEW M2d3 trên snapshot18/11.** Implementation bổ sung và automated verification đã thực hiện; reviewer phải là phiên Codex khác. G4/browser NOT_RUN, không tạo demo standalone, không lifecycle, không stage/commit/C1/C2 và chưa đóng9.4/M2. Checklist G4 cũ giữ trống. JS/view không đổi trong fix này; không chạy lại JS trong lượt verification18/11, giữ bằng chứng JS17/11 theo đúng snapshot asset không đổi, không ghi thành runtime JS mới.

Cơ chế thực dùng: tdd (RED qua bản route/test trong bộ nhớ, GREEN qua PHPUnit thật), run-tests và verification-before-completion; harness FaultInjectingPdo/Router/fixture có sẵn; graphify AST update. Không sub-agent, không hook/plugin Ponytail hoặc dependency/skill mới. Postflight/source/diff/hash cuối và SHA256 của plan được ghi trong reply, không tự nhận review độc lập hoặc nghiệm thu G4.

## Sửa finding review M2d3 — 18/11/2026

Quyền writer được duyệt riêng trong lượt này: chỉ 7 path của prompt sửa review; không ghi TASKS/HANDOFF, không Git mutation/lifecycle/demo/browser. F-1 chỉ đổi pageResponse: 401/404 dùng layout chính, 401 có page_title; 503 dùng health/unavailable không layout. Hook routes không đổi. F-2 xóa key trong bộ nhớ và sessionStorage chỉ khi replay failed/expired; không redirect/tự gửi lại, lần bấm chủ động tiếp theo sinh key mới. F-3 unknown hiện đang đối soát và tiếp tục poll; F-3b failed/expired khi booking pending dừng poll/countdown, nhắc quay lại đặt vé. Thứ tự hiển thị: booking terminal, requires_review, payment unknown/failed, pending; payment null giữ pending.

Preflight mới: ps-a đúng app/db Up, db healthy; app env 1/test/cinema_booking_test. SELECT DATABASE()/@@server_uuid/IS_USED_LOCK xác nhận UUID ac980b57-d44b-11f1-bed6-eea7761b6d84, fixture lock NULL. Baseline showtimes=10, bookings=2; payment_transactions/payment_notifications/payment_reviews/refunds/tickets/booking_access_tokens/outbox_messages/idempotency_keys đều 0. Sandbox chặn Docker Engine và interpreter Graphify; cùng lệnh được auto-review duyệt chạy ngoài sandbox. Không cài dependency.

Harness/seam được prompt duyệt: PHPUnit PaymentRoutes qua HTTP response thật; JS jsdom dựng DOM từ view thật, fetch/timer điều khiển. Prefix PHPUnit: `docker compose -f compose.verify.yaml -p cbcancelapiverify20261030a exec -T -e CINEMA_VERIFY_SERVER_UUID=ac980b57-d44b-11f1-bed6-eea7761b6d84 app vendor/bin/phpunit --display-skipped --display-warnings --display-deprecations --display-incomplete`. JS: `$env:NODE_PATH=(Join-Path (Get-Location) 'storage/logs/jsdom/node_modules'); node tests/JavaScript/<file>.mjs`.

| Kiểm tra mới | Exit / output thật |
|---|---|
| F-1 RED filter testPaymentPagesHaveScriptAndHtmlErrorContracts và testPaymentPageErrorsHideOwnerAndLinkDetailsAndRenderUnavailable | 1; Tests: 2, Assertions: 28, Failures: 2; cả 401 và 404 fail assertion chứa `<!DOCTYPE html>` |
| F-1 GREEN cùng filter | 0; OK (2 tests, 65 assertions) |
| F-2 RED CheckoutPageTest.mjs | 1; 90/94 checks passed; 4 fail ở failed/expired replay và key lần bấm tiếp theo |
| F-3/F-3b RED PaymentStatusPageTest.mjs | 1; 27/30 checks passed; unknown không review và failed/expired fail đúng assertion hành vi |
| GREEN/regression CheckoutPageTest.mjs | 0; 94/94 checks passed |
| GREEN/regression PaymentStatusPageTest.mjs | 0; 30/30 checks passed |
| Regression FakePaymentPageTest.mjs | 0; 24/24 checks passed |
| PaymentRoutesTest.php | 0; OK (43 tests, 826 assertions) |
| tests/Integration/Security | 0; OK (21 tests, 267 assertions) |
| Booking/CheckoutPageTest.php | 0; OK (11 tests, 45 assertions) |
| PHP lint controller/test đã đổi | 0; No syntax errors detected 2 dòng, LINT_OK2/2 |
| git diff --check trên 7 path | 0; chỉ advisory CRLF của PaymentRoutesTest |
| graphify update . qua interpreter lưu sẵn | 0; re-extract 6 file code, 4873 nodes/15945 edges/176 communities; không semantic extraction |

Đột biến JS không ghi file: Node `--input-type=module -` bọc fs.readFileSync, gọi syncBuiltinESMExports rồi import test thật. Khi đọc checkout.js, thay điều kiện nhánh failed/expired bằng `if (false)`; exit1, 90/94, đúng 4 assertion mới fail. Khi đọc payment-status.js, thay hai biến unknown/failed thành false; exit1, 27/30, đúng 3 assertion mới fail. Cả hai in MUTATION_APPLIED=true; production không bị đổi. GREEN phía trên chạy source thật. Một lỗi encoding Python lúc chuẩn bị test không ghi file; lần targeted đầu chạy trước khi test được thêm là control xanh 2/55, không tính RED. RED 404 trung gian 2/38 có 1 failure; RED đầy đủ cuối là 2/28 có 2 failure như bảng.

Snapshot code/test/view/JS 14 path được hash host, truyền map vào PHP stdin và đối chiếu container trước full suite. Cặp full đang chạy tuần tự trong một process, guard 14 hash trước/sau từng lần, dừng ngay khi test exit khác0 hoặc hash lệch; plan được append riêng, không nằm trong frozen map. Chưa kết luận full pair khi chưa có output cuối.

G4/browser NOT_RUN. Chưa review độc lập lại, commit hoặc đóng 9.4. Cơ chế thực dùng: receiving-code-review, tdd, run-tests, verification-before-completion; harness thật nêu trên và Graphify AST update. Không sub-agent hoặc hook/plugin Ponytail trong lượt sửa.

### Kết quả cuối lượt sửa review

Cặp full dùng PHP stdin qua exec-T app với prefix stack/UUID ở trên, passthru full PHPUnit không target. Map SHA256 của 14 path code/test/view/JS lấy từ host, truyền base64 JSON vào script, kiểm trước/sau từng run; identity guard SELECT và env chạy trước khi test. Chỉ có một cặp trong lượt sửa, không đổi code giữa hai lần hoặc sau cặp.

- Run 1 exit0: `OK (2118 tests, 31502 assertions)`, Time 07:39.498, Memory 72.00 MB; FULL_RUN_1_EXIT=0.
- Run 2 exit0: `OK (2118 tests, 31502 assertions)`, Time 07:29.168, Memory 72.00 MB; FULL_RUN_2_EXIT=0.
- Parent exit0; HOST_CONTAINER_HASH_OK14/14, FULL_RUN_1_SNAPSHOT_OK, FULL_RUN_2_SNAPSHOT_OK, FULL_PAIR_OK CODE_UNCHANGED14/14. Không skipped/warnings/deprecations/incomplete summary. Các dòng seed/seed-wave là ca test trong full suite được duyệt, không có seed/migrate standalone.
- Postflight SELECT exit0: DB/UUID khớp, fixture lock NULL; showtimes10/bookings2 và tám bảng payment/ticket/token/outbox/idempotency như baseline đều0; POSTFLIGHT_BASELINE_OK.

Bảng hash 14 path sau cặp dưới đây thuộc manifest M2d3 15 path. Path thứ 15 là chính plan `docs/plans/2026-11-16-m2d-payment-jobs-routes-ui.md`: self-hash được tính sau lần ghi cuối và báo trong reply để tránh tự tham chiếu. Trạng thái: READY_FOR_REVIEW; G4 NOT_RUN, chưa review độc lập lại/commit/đóng9.4. Phiên này đã là writer, không được tự nhận review độc lập cho bản sửa.

| Path | SHA256 host |
|---|---|
| app/Controllers/CheckoutController.php | B96D246EB906AD89E767807DAC581DFC5FDC61B0765E6C50FEFA67F57D68B0D3 |
| routes/web.php | 59B06A85FE0F2AA8E1080FAACA627C8BBEA8A42C38DF9E11BFFE4F2B1D85625B |
| app/Controllers/PaymentController.php | 3E88E33F34AB5F6D5F5D88B5C2E838206F96BDDE18982C119DE12DA030E331E2 |
| app/Views/booking/checkout.php | 08A224157161907D3D2294CDFCC287AE1F6D66C80608DD86D49630AC9AE97F71 |
| public/assets/js/checkout.js | 594FCA7D92B322C7F332E5E435FE875207C9DCA32A94328EBC4F025417C80BB8 |
| app/Views/payment/return.php | 6B2E5CF317EA45037C32488CF6D9BB8C69E40AFD3D9C55C533BCE79AF1642976 |
| app/Views/payment/fake.php | FEB697DEDD2A1C6F8053EB3479CBD23DF3615C291513BEE2E5A1F53C422BB33E |
| public/assets/js/payment-status.js | 30AABDA47B658EBBE83632D3FFCDC399A35A869191E9D73781C364EC83FB9AE0 |
| public/assets/js/fake-payment.js | 4BD4140A7965677129D8FFFD53BD3C28A3EDFA3A1AD93514F0A095A611619C00 |
| tests/JavaScript/CheckoutPageTest.mjs | A2F22373B5A8DB5288672C0281939D5379ACD775D39FFADE0C56C6077001C34C |
| tests/JavaScript/PaymentStatusPageTest.mjs | C46974E0D3EB82B4F2482B7BA6CB5A4EF2A47D734291B1243E91E896B6A0E593 |
| tests/JavaScript/FakePaymentPageTest.mjs | 6790084BBFB6C1BBCE9044D18A363D3D02F450358AC30CFCF691C5831186FE71 |
| tests/Integration/Booking/CheckoutPageTest.php | 646712F81BEFAC81BE6C602DEE77F827C5618A309282B2C2489BD7A8344FEC83 |
| tests/Integration/Payment/PaymentRoutesTest.php | 0BD9A9DB6052804620F562A6BB11575501844F72390AC8BBD3A45F752BA7D7BB |


## Sửa review lại M2d3 — vòng 2

Lượt writer ngày 18/11/2026. Preflight SHA256 khớp 15/15 với bàn giao vòng 1. Phạm vi ghi gồm checkout.js, CheckoutPageTest.mjs, PaymentStatusPageTest.mjs và phần bổ sung này.

| Finding | Thay đổi |
|---|---|
| F-2 P2 | Khi POST pay trả 200/201, ok:true và attempt failed/expired, tạo key mới trong bộ nhớ. Cập nhật sessionStorage và thử xóa bản lưu cũ nếu ghi thất bại. Lần bấm tiếp theo dùng key mới. Ca hai thao tác storage cùng lỗi giữ key mới trong trang hiện tại. Reload có thể đọc lại key cũ và giới hạn này được ghi ngay tại nhánh xử lý. |
| P3 số POST | Assert đúng một POST trước lần bấm lại và đúng hai POST sau đó trong cả ca terminal thông thường và ca storage lỗi. |
| P3 countdown | Test nhận pending với hạn tương lai, kiểm đếm ngược hiện lên, rồi nhận failed/expired ở lượt poll tiếp theo và kiểm text được xóa, timer dừng, tổng fetch vẫn là hai. |
| P3 PaymentController.php:142 | Đã biết, hoãn theo quyết định người dùng. |

### RED, GREEN và đột biến

Harness host dùng Node/jsdom với DOM dựng từ view và Storage, fetch, timer được điều khiển. Prefix PowerShell là `$env:NODE_PATH='storage/logs/jsdom/node_modules'`. Các đột biến dùng `node --input-type=module -` với script trên stdin bọc `fs.readFileSync`, gọi `syncBuiltinESMExports()` rồi import test thật. Mỗi phép thay thế xác nhận đúng một điểm khớp và in `MUTATION_APPLIED=true`. File production trên đĩa giữ nguyên trong cả ba lần đột biến.

| Kiểm tra | Exit | Kết quả |
|---|---:|---|
| F-2 RED trên checkout.js vòng 1, chạy `node tests/JavaScript/CheckoutPageTest.mjs` sau khi thêm test | 1 | `105/107 checks passed`. Hai assertion `failedReplayWithBrokenRemoveItemStillUsesNewKey` fail khi removeItem ném lỗi và khi cả setItem/removeItem ném lỗi. |
| F-2 GREEN ngay sau sửa, cùng lệnh | 0 | `107/107 checks passed` |
| Đột biến F-2 bỏ dòng gán key mới vào payKeys | 1 | `103/107 checks passed`. Hai ca storage lỗi và hai ca failed/expired tại lần bấm tiếp theo fail ở assertion key mới. |
| RED đột biến P3 số POST, tự gọi submitPayment một lần sau response terminal | 1 | `99/107 checks passed`. Tám assertion đếm POST trước/sau lần bấm lại fail. |
| RED đột biến P3 countdown, bỏ xóa text riêng nhánh failed/expired | 1 | `32/34 checks passed`. Hai assertion `failedAttemptStopsPollingAndAsksToRetry` fail sau khi đã hiện đếm ngược. |

Regression GREEN trên snapshot cuối, dùng cùng prefix NODE_PATH.

| Lệnh | Exit | Tổng |
|---|---:|---|
| `node tests/JavaScript/CheckoutPageTest.mjs` | 0 | `107/107 checks passed` |
| `node tests/JavaScript/PaymentStatusPageTest.mjs` | 0 | `34/34 checks passed` |
| `node tests/JavaScript/FakePaymentPageTest.mjs` | 0 | `24/24 checks passed` |

### Kiểm tra phạm vi và bàn giao

- PHP khớp 8/8 SHA256 host vòng 1, gồm hai controller, routes, ba view và hai test PHP. Hai lượt PHPUnit vòng 1 `OK (2118 tests, 31502 assertions)` là bằng chứng lịch sử cho phần PHP cùng hash. Lượt 2 chỉ chạy JS trên host.
- Graphify AST update exit 0 qua interpreter đã lưu ở `graphify-out/.graphify_python` sau khi launcher trong sandbox thoát mã 1. Output `Rebuilt: 4873 nodes, 15945 edges, 176 communities`. Output sinh tự động nằm trong `graphify-out/`.
- Kiểm whitespace bằng `git diff --check HEAD -- <4 path>` và `git diff --no-index --check -- /dev/null tests/JavaScript/PaymentStatusPageTest.mjs` cho file untracked. Lệnh tracked exit 0. Lệnh no-index exit 1 vì có diff và không in lỗi whitespace.
- G4/browser **NOT_RUN**. Chờ reviewer độc lập ở phiên khác. M2d3 chưa stage/commit, TASKS 9.4 còn mở.

| Path | SHA256 host |
|---|---|
| app/Controllers/CheckoutController.php | B96D246EB906AD89E767807DAC581DFC5FDC61B0765E6C50FEFA67F57D68B0D3 |
| routes/web.php | 59B06A85FE0F2AA8E1080FAACA627C8BBEA8A42C38DF9E11BFFE4F2B1D85625B |
| app/Controllers/PaymentController.php | 3E88E33F34AB5F6D5F5D88B5C2E838206F96BDDE18982C119DE12DA030E331E2 |
| app/Views/booking/checkout.php | 08A224157161907D3D2294CDFCC287AE1F6D66C80608DD86D49630AC9AE97F71 |
| public/assets/js/checkout.js | 5915A29FF3538491CF733E5E7198C74E82284EF15AD4F9BB918BCEEBC9A8FE27 |
| app/Views/payment/return.php | 6B2E5CF317EA45037C32488CF6D9BB8C69E40AFD3D9C55C533BCE79AF1642976 |
| app/Views/payment/fake.php | FEB697DEDD2A1C6F8053EB3479CBD23DF3615C291513BEE2E5A1F53C422BB33E |
| public/assets/js/payment-status.js | 30AABDA47B658EBBE83632D3FFCDC399A35A869191E9D73781C364EC83FB9AE0 |
| public/assets/js/fake-payment.js | 4BD4140A7965677129D8FFFD53BD3C28A3EDFA3A1AD93514F0A095A611619C00 |
| tests/JavaScript/CheckoutPageTest.mjs | 0C28CD8FF61BC76462758A247BA9D650002D3AC54EB1B7EBF80578D3C8285720 |
| tests/JavaScript/PaymentStatusPageTest.mjs | A1D86CA10DEA76728236DBB0725A83A3F6F7EAA5CA356A70355FA22C83BFA65D |
| tests/JavaScript/FakePaymentPageTest.mjs | 6790084BBFB6C1BBCE9044D18A363D3D02F450358AC30CFCF691C5831186FE71 |
| tests/Integration/Booking/CheckoutPageTest.php | 646712F81BEFAC81BE6C602DEE77F827C5618A309282B2C2489BD7A8344FEC83 |
| tests/Integration/Payment/PaymentRoutesTest.php | 0BD9A9DB6052804620F562A6BB11575501844F72390AC8BBD3A45F752BA7D7BB |
| docs/plans/2026-11-16-m2d-payment-jobs-routes-ui.md | Tính sau khi append, báo trong reply. |


## Sửa review M2d3 — vòng 3

Lượt writer ngày 18/11/2026, branch `feature/m2d-payment-jobs-routes-ui`, HEAD `1c24491`. Preflight SHA256 khớp 15/15 với snapshot reviewer vòng 3.

| Finding | Thay đổi |
|---|---|
| A (P3 UX theo Opus) | Sau khi chọn key từ bộ nhớ, storage hoặc UUID mới, luôn thử lưu key đang dùng trước khi POST. Nếu storage phục hồi sau response terminal, lần bấm lại lưu K2 trước khi gửi. Reload sau khi mất phản hồi tiếp tục dùng K2. |
| B (P3) | B1 chỉ chặn ghi, cho phép xóa và kiểm K1 đã biến mất ngay sau response failed. Kiểm đúng 1 POST trước và 2 POST sau lần bấm lại, POST thứ hai dùng K2. B2 kiểm K2 đã lưu ngay tại fetch, mô phỏng mất phản hồi rồi dựng trang mới từ chính các mục storage đã lưu để kiểm replay K2. |

Comment mới trong nhánh terminal:

> shortcut: chỉ khi storage liên tục không ghi được key mới từ lúc nhận failed/expired qua các lần bấm lại đến khi reload thì có thể mất key mới; nâng cấp khi có nguồn trạng thái attempt từ server trước khi bấm.

### RED, GREEN và đột biến

Harness host Node/jsdom dùng `$env:NODE_PATH='storage/logs/jsdom/node_modules'` trong PowerShell. Đột biến chạy qua `node --input-type=module -`. Script stdin bọc `fs.readFileSync`, gọi `syncBuiltinESMExports()` và import `tests/JavaScript/CheckoutPageTest.mjs`. Mỗi lần xác nhận đúng một điểm khớp, in `MUTATION_APPLIED=true` và giữ nguyên source production trên đĩa.

| Kiểm tra | Exit | Kết quả |
|---|---:|---|
| RED B2 trên checkout.js vòng 3, `node tests/JavaScript/CheckoutPageTest.mjs` | 1 | `113/115 checks passed`. Fail tại assertion lưu K2 trước fetch và replay K2 sau reload. B1 xanh vì source đã có fallback. |
| RED B1 trước khi sửa production, đột biến bỏ `removeItem(keyName)` | 1 | `111/115 checks passed`. Fail tại B1 và ba assertion liên quan trong ca phục hồi storage. |
| GREEN và regression cuối, `node tests/JavaScript/CheckoutPageTest.mjs` | 0 | `115/115 checks passed`. |
| Đột biến trên bản sửa, bỏ `removeItem(keyName)` | 1 | `113/115 checks passed`. Fail tại `failedReplayWithOnlySetItemBrokenRemovesOldKey` và assertion storage trống trước khi phục hồi. |
| Đột biến trên bản sửa, dời `setItem` về trong `if (!key)` | 1 | `113/115 checks passed`. Fail tại `storageRecoveryPersistsCurrentKeyBeforeRetryPost` và assertion replay K2 sau reload. |
| Regression cuối, `node tests/JavaScript/PaymentStatusPageTest.mjs` | 0 | `34/34 checks passed`. |
| Regression cuối, `node tests/JavaScript/FakePaymentPageTest.mjs` | 0 | `24/24 checks passed`. |

### Phạm vi và bàn giao

- PHP khớp 8/8 SHA256 host trực tiếp với bảng vòng 1. Cặp PHPUnit vòng 1 `OK (2118 tests, 31502 assertions)` là bằng chứng lịch sử. Lượt này chạy JS trên host, G4/browser **NOT_RUN**.
- 12/12 path ngoài manifest ghi khớp hash preflight, gồm `payment-status.js` và `PaymentStatusPageTest.mjs` theo bảng cuối lượt sửa vòng 2.
- Graphify AST update exit 0 bằng interpreter Windows đã lưu. Graphify đọc lại hai file thay đổi và báo `No code-graph topology changes detected; outputs left untouched.` Lần thử với Python MSYS exit 1 vì thiếu binding tree-sitter tương thích.
- `git diff --check -- public/assets/js/checkout.js tests/JavaScript/CheckoutPageTest.mjs docs/plans/2026-11-16-m2d-payment-jobs-routes-ui.md`. TASKS 9.4 còn mở, chờ lượt review độc lập. Chưa stage/commit.

| Path | SHA256 host |
|---|---|
| app/Controllers/CheckoutController.php | B96D246EB906AD89E767807DAC581DFC5FDC61B0765E6C50FEFA67F57D68B0D3 |
| routes/web.php | 59B06A85FE0F2AA8E1080FAACA627C8BBEA8A42C38DF9E11BFFE4F2B1D85625B |
| app/Controllers/PaymentController.php | 3E88E33F34AB5F6D5F5D88B5C2E838206F96BDDE18982C119DE12DA030E331E2 |
| app/Views/booking/checkout.php | 08A224157161907D3D2294CDFCC287AE1F6D66C80608DD86D49630AC9AE97F71 |
| public/assets/js/checkout.js | 9118D7974E37A1E2308009F2B216280BB5EA84047DDC339B967F272622D0CDEB |
| app/Views/payment/return.php | 6B2E5CF317EA45037C32488CF6D9BB8C69E40AFD3D9C55C533BCE79AF1642976 |
| app/Views/payment/fake.php | FEB697DEDD2A1C6F8053EB3479CBD23DF3615C291513BEE2E5A1F53C422BB33E |
| public/assets/js/payment-status.js | 30AABDA47B658EBBE83632D3FFCDC399A35A869191E9D73781C364EC83FB9AE0 |
| public/assets/js/fake-payment.js | 4BD4140A7965677129D8FFFD53BD3C28A3EDFA3A1AD93514F0A095A611619C00 |
| tests/JavaScript/CheckoutPageTest.mjs | 83415BED983FA8763E33A311B797E7AC001AF430ECAC8F74ABB22A04226CBB95 |
| tests/JavaScript/PaymentStatusPageTest.mjs | A1D86CA10DEA76728236DBB0725A83A3F6F7EAA5CA356A70355FA22C83BFA65D |
| tests/JavaScript/FakePaymentPageTest.mjs | 6790084BBFB6C1BBCE9044D18A363D3D02F450358AC30CFCF691C5831186FE71 |
| tests/Integration/Booking/CheckoutPageTest.php | 646712F81BEFAC81BE6C602DEE77F827C5618A309282B2C2489BD7A8344FEC83 |
| tests/Integration/Payment/PaymentRoutesTest.php | 0BD9A9DB6052804620F562A6BB11575501844F72390AC8BBD3A45F752BA7D7BB |
| docs/plans/2026-11-16-m2d-payment-jobs-routes-ui.md | Self-hash tính sau khi append và báo trong reply. |

## G4 — kết quả (18/11/2026, Opus điều phối, người dùng thử trên trình duyệt)

Review độc lập vòng 4 (phiên Codex mới, read-only) **PASS**, 0 finding mới, SHA256 15/15 khớp đầu và cuối. Snapshot code của bảng hash vòng 3 phía trên là snapshot được thử G4 và commit (chỉ mục này và dòng trạng thái đầu file được thêm sau).

### Setup (người dùng duyệt S0–S6)

- S0 preflight chỉ đọc: image `cinema_booking_app:dev` có sẵn (không build lại); stack verify `cbcancelapiverify20261030a` app/db Up, db healthy; cổng `127.0.0.1:8090` trống; DB `cinema_booking_test`, UUID `ac980b57-d44b-11f1-bed6-eea7761b6d84`, fixture lock NULL; baseline count + `MAX(id)` của 30 bảng.
- S1–S2: container độc lập `cb-browsercheck-m2d3` (`docker run`, network `cbcancelapiverify20261030a_verify_net`, `127.0.0.1:8090:80`, bind mount working tree), env `development`, DB verify, `CINEMA_PAYMENT_PROVIDERS=fake`. `CINEMA_APP_KEYS` sinh ngẫu nhiên 32 byte lúc chạy, chỉ trong biến shell, không ghi file/in ra.
- S3: suất demo #39305 (phim 1, phòng 2, +2 ngày, 45 ghế trống/1 blocked) qua `ShowtimeCreator::createDraft` + `ShowtimePublisher::publish`, combo `g4m2d3-bap` 45.000đ. Smoke `/`, `/showtimes/seats`, `/checkout`, `/api/concessions` = 200; `data-payment-providers` chỉ có `fake`; log không lỗi PHP.

### Checklist — người dùng báo PASS 6/6

| Bước | Kết quả | Bằng chứng DB (Opus kiểm, không in token/ciphertext) |
|---|---|---|
| G4-0 | PASS | Mục setup ở trên. |
| G4-1 | PASS | Booking #12483 khách `confirmed` 195.000đ; 1 attempt fake `succeeded`/`settled`, captured = amount; 2 ticket `issued` = 2 booking_items (ghế 91, 92), đúng 2 ghế `sold`; 1 outbox `booking_confirmed`; 1 token `view_booking` (hash). |
| G4-2 | PASS | Booking #12484: attempt `failed` rồi attempt mới `succeeded`, booking `confirmed`, 2 vé. Booking bỏ dở không tự confirm. |
| G4-3 | PASS | Người dùng báo PASS trên UI; mỗi idempotency key `completed` ứng với đúng 1 `payment_transaction` (8 key / 8 attempt toàn phiên), không vé/outbox trùng. |
| G4-4 | PASS | Booking #12489 hết hạn 06:07:41 UTC, capture fake 06:08:42 ⇒ booking `expired`, không vé, 1 `payment_reviews` `late_capture` `open` + 1 `refunds` `requested` 150.000đ; ghế được nhả và dùng lại cho booking sau (ghế 87/88 qua #12485→#12487→#12489). |
| G4-5 | PASS | Người dùng báo PASS trên UI (offline/retry, hết phiên). |
| G4-6 | PASS | Người dùng báo PASS trên UI (375px, bàn phím, không poll nền). |

**Giới hạn đã biết:** trong G4 các booking hết hạn được đóng bởi expiry theo suất khi giữ ghế mới (`HoldService::expireDue`), **không** phải bởi `bin/scheduler.php` — scheduler không được chạy tay trong G4. Đường scheduler chỉ có bằng chứng tự động `testSchedulerReconcilesOwnedAttemptThroughRealCli` (M2d1b). Không có tiến trình nào khác chạy trên DB verify trong lúc thử (đã kiểm `docker top`).

### Dọn dữ liệu (S4) và gỡ container (S5)

- Lần 1 rollback, 0 dòng xóa: check constraint `ck_bookings_confirmed_payment_required` (booking `confirmed` bắt buộc có `confirmed_payment_id`; `bookings` ↔ `payment_transactions` tham chiếu vòng).
- Lần 2: một transaction, giữ `GET_LOCK('cinema_booking_test:fixture-dml')`, `foreign_key_checks = 0` chỉ trong session đó; xóa đúng 143 dòng ở 17 bảng (mỗi bước so số dòng kỳ vọng, lệch ⇒ rollback), gồm `auth_rate_limits` 12 dòng theo duyệt riêng của người dùng; 9 kiểm tra orphan = 0 trước COMMIT; trả lại `foreign_key_checks = 1` và release lock.
- Postflight qua `exec -T app`: 30/30 bảng khớp baseline cả count lẫn `MAX(id)`; DB/UUID khớp, fixture lock NULL.
- S5: `docker rm -f cb-browsercheck-m2d3`; stack verify app/db Up, db healthy.

### Còn mở sau M2d3

- P3 định dạng đa dòng `new Response(...)` ở `PaymentController.php` (kiểu có từ HEAD) — người dùng duyệt hoãn.
- Comment `shortcut:` ở `checkout.js`: storage lỗi liên tục từ lúc nhận `failed`/`expired` tới reload có thể mất key mới (server vẫn chặn attempt thứ hai bằng `ATTEMPT_IN_PROGRESS`).
- Scheduler chưa được thử bằng trình duyệt (xem giới hạn ở trên).
