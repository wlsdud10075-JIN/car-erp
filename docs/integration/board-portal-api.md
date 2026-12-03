# board 영업 포털 ↔ car-erp 연동 — 권위 스펙 (읽기 API + 선적요청 + 서류)

> **권위 스펙(car-erp).** board는 이 파일을 **경로로 읽고** 자기 client(`CarErpReadService`)를 맞춰 구현한다. board repo의 SKILLS/CLAUDE엔 **포인터 1줄만**(복사 금지 — drift). 연동 B(`purchase-sync-receiver.md`)와 동일 상호링크 규칙.
> **방향**: 영업은 board만 씀(car-erp 계정 없음). board → car-erp **HMAC GET = 읽기**(purchase-sync POST의 역방향) + 유일 쓰기 = 선적요청. car-erp 권위·계산, board 표시만(재무로직 재현 금지 = drift 방지).
> 상태: **base(§4 재무읽기·§5 단발 선적요청·§6 서류) = ✅배포완료**(deploy #11, 2026-06-19 / v3 `ad1c8b3`). **§5 v2 묶음 모델(영속 묶음·선언형 sync·B/L요청·오리지널/써랜더 이중가드·묶음 미수 집계) = 신규 미구현**(2026-06-30 jin 설계 확정). 회의록 = `docs/meetings/2026-06-18-board-portal-api.md`(6부서+Codex/Gemini, 조건부 GO·보안 선행조건). 인계 출처 = `board/meetings/handoff-car-erp-board-portal.md`.
> ⚠️ **구현 순서**: ① 이 스펙 커밋 → ② car-erp 미들웨어/API/테이블 구현 → ③ board가 이 스펙대로 client 구현. **보안 선행조건(아래 §1~§3) 충족 전 라우트 활성화 금지.**

## 0. 빌드 순서
**④ 재무 읽기 API → ③ 선적요청 → ①② 서류 다운로드.** (읽기 무결성 우선)

---

## 1. 인증 — HMAC GET (신규 미들웨어 `VerifyBoardReadHmac`)
> 기존 `VerifyPurchaseSyncHmac`은 `$request->getContent()`(raw body) 서명이라 **GET 빈바디면 무력** → 재사용 불가, 신규 미들웨어 필수.

- **시크릿**: 별도 `CAR_ERP_READ_HMAC_SECRET`(쓰기 `CAR_ERP_HMAC_SECRET`와 분리). 미설정 시 401(silent no-op 금지).
- **서명 대상(canonical string)**:
  ```
  METHOD + "\n" + PATH + "?" + SORTED_QUERY + "\n" + X-Timestamp + "\n" + BODY
  ```
  (GET은 BODY="" / POST는 raw body. SORTED_QUERY = 쿼리 키 ksort 후 PHP `http_build_query()`로 직렬화 — **값·키 URL 인코딩됨**(공백→`+`, RFC1738 기본). 단순 `k=v&...` raw 결합 아님 — 양쪽이 바이트 단위 일치해야 함. 구현 출처 = `app/Http/Middleware/VerifyBoardReadHmac.php:49-51`. **`salesman_email`은 쿼리에 포함 = 서명 대상** → 위조 차단.)
- **헤더**: `X-Board-Signature: sha256=<hex>` · `X-Timestamp: <unix epoch sec>` · `X-Nonce: <uuid>`
- **replay 방지**: `|now - X-Timestamp| ≤ 300초` + `X-Nonce` 캐시(5분 TTL, 재사용 거부).
- 비교 = `hash_equals`(timing-safe). 로그엔 IP만(서명·시크릿 평문 금지).

## 2. IDOR 본인격리 (최중요) — `InternalSalesmanScope` 단일출처
> board 유저는 car-erp auth 세션 없음 → `User::canScopeVehicle`(auth 기반) 직접 불가. 전용 스코프 헬퍼로 강제.

- `salesman_email`(쿼리, 서명 포함) → `Salesman::where('email', $email)` 매칭.
- **재직/active 검증**: 매칭된 Salesman이 비활성/퇴사면 **403**(데이터 0). (email은 가변 — 향후 불변 식별자 v2 검토.)
- 모든 쿼리에 `where('salesman_id', $salesman->id)` 강제. board가 임의 email 주입해도 그 영업 것만(서명+매핑 이중).
- 매칭 실패 = 403(404로 salesman 존재 여부 노출 금지).

## 3. PII·응답 화이트리스트 (절대 노출 금지)
- ⛔ `nice_reg_owner_rrn`(RRN)·`nice_reg_owner_name/addr`·`purchase_seller_account`(계좌)·`purchase_seller_holder` — **어떤 응답에도 미포함**.
- ⛔ **마진 raw**(`sales_margin`·`vat_margin`·`total_margin`) — **기본 미포함**. (기능설정 `board_show_margin` 토글 = v2, default off.)
- 📄 **서류 생성용 예외(2026-10-28 jin «ERP 개방», ✅ 2026-10-29 구현 — `InternalPortalController::buyer`, 접근 기록 = 감사 `board_buyer_contact_read`)** — 바이어 `address`·`contact_phone` 은 **`GET /buyers/{id}` 한 건 조회에서만** 나간다(목록 ❌). 근거 = 07-31 `sales_contract`·`invoice` 개방과 같다(문서 안에 이미 실리는 값). 조건 = board 는 **저장하지 않고** 생성 시점에만 읽어 xlsx 에 쓴다(DB·로그 보관 0) · ERP 는 접근 기록 1행. `contact_name`·`contact_email`·`memo` 는 계속 ❌.
- ✅ 허용: `vehicle_number`·금액류(원화/외화)·`currency`·`exchange_rate`·바이어명·진행상태·일자·정산 status·`actual_payout`(실지급액)
  ·**`vin`(`nice_reg_vin`)·`brand`·`model_type`** (2026-08-10 판단 — §4-2).
- 에러 응답 = 표준 JSON `{ "error": "...", "message": "..." }`. 스택·DB구조·Laravel 내부 노출 금지.

---

## 4. ④ 재무 읽기 API (읽기전용, accessor/cache 그대로 — raw SQL 재계산 금지=drift)
prefix `/api/internal/board`, 미들웨어 `[VerifyBoardReadHmac, throttle:board-read]`.
> 🔧 **2026-08-31 정정 — 여기 「300,1」이라고 적혀 있었으나 틀렸다.** 실제는 **named limiter** 이고
> `AppServiceProvider.php:36` 에서 **분당 120**(`Limit::perMinute(120)->by(salesman_email ?: ip)`)이다.
> board 가 폴링 주기를 이 숫자로 잡으므로 낡은 값을 인용하지 말 것 — **코드가 권위**다.
> 이 prefix 의 **모든** 엔드포인트가 같은 버킷을 나눠 쓴다(한 화면이 여러 개를 부르면 합산된다).

| 메서드·경로 | 반환 | 비고 |
|---|---|---|
| `GET /finance` | 영업 본인 요약(미수금 합·매입미지급 합·정산 대기 건수) | 통화별+KRW |
| `GET /receivables` | 차량별 미수금 — `sale_total`·`unpaid_krw`(`sale_unpaid_amount_krw_cache`)·`unpaid_ratio`·`currency`·`exchange_rate`·바이어 | **`unpaid_krw` NULL=환율 미입력**(완납 아님). **`unpaid_ratio`**(0~1|`0.0`완납|`null`판매가 미입력) = `Vehicle::unpaid_ratio` accessor 그대로, 통화 비의존(환율 무관). board 미납률 게이지용 |
| `GET /purchases` | 매입 차 — `purchase_price`·비용9 합·매입일·매입 미지급(`PurchaseBalancePayment`) | |
| `GET /sales` | 판매 차 — `sale_price`·`currency`·바이어 | |
| `GET /inventory?category=` | 재고 5분류(`awaiting_payment`\|`general`\|`pre_ship`\|`shipped_out`\|`completed`) — `erp/inventory` 화면 미러. 🏁 **2026-10-20 B안(jin)**: `completed` = 거래완료 · 지금 운항중 아님(`scopeSailing('in_transit')` 과 같은 경계) · 매입취소 아님 — **출고일 무관**(`Vehicle::scopeInventoryCompleted`). `shipped_out` = **출고일 있음 또는 선적일 ≤ 오늘**(🔀 2026-10-29 jin (가) — `Vehicle::scopeLeftStock`, 재고 `inStock` 도 같은 경계로 좁아짐: 선적일 지난 차는 출고일 없이도 재고에서 빠진다) · `completed` 아님(운항중 거래완료는 여기 남는다, `scopeInventoryShippedOut`, NULL 안전). 둘 다 누적 집합이라 `limit`/`offset`·`total`, 정렬 `warehouse_out_date DESC`(NULL 뒤)·`id DESC`. 가드 = `BoardInventoryApiTest::test_completed_tab_and_shipped_out_split_per_plan_b` · `test_cancelled_deals_stay_out_of_the_completed_tab`. 곁다리 = 거래완료 출고일 자동 채움(선적일 → B/L 발행일 → 거래완료된 날, 매입취소 제외, `WarehouseOutAutofillTest`) | **scope 재사용**(조건 옮겨적기 금지 = §8 #44). `search=` 는 화면과 **같은 목록**을 훑는다: 차량번호·브랜드·차종·차대번호·수출신고번호·선박명·컨테이너번호 + **바이어명**(2026-08-12 추가). ⚠️바이어는 **행에 찍히는 `buyer_id`** 만 — 통관 바이어로 훑으면 A 로 표시된 행이 B 로 검색된다. 일반재고는 바이어가 없어 0건이 정상. 가드 = `BoardInventoryApiTest::test_search_columns_match_the_screen`(정적) |
| `GET /payout-batches` | **13.** 월정산 미러 — 배치별 본인 정산·조정·**⏸ 보류·➕ 추가(13-7, 2026-11-09)** | 본인 스코프 · approved 만 |
| `GET /settlements` | 정산 — `status`·`actual_payout`·**`margin_rate`(마진율, 2026-10-14 jin 승인 — null 은 판정 불가)**·`confirmed_at`·**`paid_at`(실제 지급일)** | **마진 raw 제외**(마진율 하나만 예외). `$s->settlement_amount` accessor 경유(환차·이월 분기). board 는 **`paid_at` 月 기준으로 정산 묶음**(예: 4월 일한 분 = 5/10 지급 → 5월). 일괄적재 과거분은 CK 배치로 paid_at 백데이트(`settlements:backdate-from-ck`), 이후 신규는 paid 전환 시점 자동 기록 |
| `GET /by-buyer` | **바이어별 묶음** — `vehicle_count`·`sales_by_currency`(통화별 판매금액)·`payout_total_krw`(정산 실지급액 합="나에게 준 이득")·`payout_paid_krw`(paid 확정만)·**`savings_balances[]`({currency, balance, balance_krw} — 적립금 통화별 잔액, 2026-11 ③ ✅ 2026-10-29 구현. 행 없는 바이어 = `[]`. `balance_krw` = 적립 시점 환율 FIFO 합, 환율 없는 적립분이 섞이면 **null**)** | 바이어=**판매측**(`buyer_id`). **매입은 구입처 기준이라 바이어 무관 → 미포함**. payout=`actual_payout` accessor 합(환차·이월). 마진 raw 제외 |
| `GET /buyers` | **드로어 드롭다운** — `{id, name, country, salesman_id, salesman_name, purchase_locked, purchase_lock{…}}` | **영업 본인 바이어만**(`buyers.salesman_id`=해소 영업) + `is_active`. 연락처·주소·메모 등 PII 금지. 매입 락 = **§4-0**. 🔓 **`scope=all`(2026-10-28 jin, e2e 시험용)** — `salesman_email` 이 **이 회사 ERP super 계정의 로그인 이메일**이면 전 활성 바이어(판정은 ERP `users.permission='super'`, board 의 role 주장만으로는 안 열림 → 그 외 전부 403). board 는 로그인 사용자가 super 일 때만 붙인다. `salesman_id`·`salesman_name` 은 본인 스코프에서도 늘 나간다(PII 아님) |
| `GET /consignees?buyer_id=` | **드로어 드롭다운** — `{id, name}` | 해당 buyer 하위 `is_active` 컨사이니. **IDOR — buyer_id 가 본인 소유일 때만**(아니면 빈 목록). `scope=all`(super, 위와 같은 판정) 이면 소유 검사만 건너뛴다 |
| `GET /buyers/{id}` | **바이어 한 건(서류 생성용, 2026-10-28 jin · ✅ 2026-10-29 구현, 가드 `BoardPortalApiTest::test_buyer_show_*`)** — `{id, name, country, address, phone}`. 🔁 **2026-11-11 jin — 바이어는 있는데 내 담당이 아니면 404 가 아니라 403 `{message: 'ERP 관리자에게 바이어 승계가 필요합니다 — …', reason: 'handover_needed', buyer_id, current_owner(담당 영업 이름 또는 null)}`**(담당이 다른 영업이거나 비어 있음 = 그만둔 영업의 바이어를 승계 안 한 경우, ssancarerp 바이어 96명). board 는 그 `message` 를 그대로 보여 준다. 연락처 ❌·접근 기록 ❌. 없는 id·지운 바이어는 종전대로 404 |
| `GET /buyers/{id}/credit` | 🧮 **바이어 신용도만(2026-11-11 jin «그 바이어의 신용도만 가져와. 무슨 영업이랑 매칭을 하고 연락처를 가져온다고» — board 클레임 보고서 BUYER PRIORITY, ✅ 구현 `InternalPortalController::buyerCredit`, 가드 `test_buyer_credit_*`)** — `{buyer_id, credit_score, credit_grade, credit_available}` = `BuyerCreditScore::for()` 그대로(`credit_score` int·이력 없으면 0 / `credit_grade` 'A'~'E'·없으면 '-' / `credit_available` bool). **스코프 = 바이어 id 만, 영업 매칭 ❌**(클레임은 「차를 판 영업」 명의 — 담당 스코프면 ssancarerp 최근 1년 판매 14%·바이어 96명이 404 였다). 연락처 ❌(그건 종전대로 `/buyers/{id}` 담당만). 지워진 바이어·없는 id 404. ERP 안에선 **관리 이상만** 보는 값 → board 조건 = 클레임 담당자 드로어·대표 승인 화면만, 영업 화면 ❌, 서버 1회 읽어 클레임 행에 **스냅샷 저장**(허용). 감사 `board_buyer_credit_read`(new_value = 등급/점수) 1행 | board 전용 COMMERCIAL INVOICE(E7 Address·E8 Phone)용. 스코프 = `buyers.salesman_id` 본인(super `scope=all` 동일), 비활성도 읽음, 남의 바이어 404. `address` = `buyers.address`(text 자유서식), `phone` = `buyers.contact_phone`(자유서식·정규화 없음, 하이픈/국가코드 제각각). 비면 **null** — board 는 그대로 찍고 없으면 칸 비움(「-」 ❌). **§3 예외** — board 저장 ❌, ERP 접근 기록 1행 |
| `GET /buyers/{id}/savings?limit=N` | **적립금 이력**(2026-11 ③ ✅ 2026-10-29 구현 — `InternalPortalController::buyerSavings`, 가드 `BoardPortalApiTest::test_buyer_savings_*`·`test_by_buyer_carries_savings_balances_per_currency`) — `{buyer_id, balances:[{currency, balance, balance_krw}], history:[{id, type, amount, currency, date, vehicle_number}]}` | 적립금만(현금 디파짓 ❌). **`note` 없음**(자유 입력 내부 메모가 섞인다). `type` 라벨 = EARNED/USED/REFUND 그대로, **ADJUSTMENT·CANCELLED 는 라벨만**(사유 ❌). 잔액 = 통화별 최신 `balance` 스냅샷(`SavingsLedger` 로 단일 출처화 — 화면 `loadSavings()` 도 그걸 부르게). **IDOR — `buyers.salesman_id` 본인 아니면 404**. `limit` 기본 20·최대 100, 최신순. jin 10-28 결정 = board 새 탭 「적립금」 |

- **연동 B v3 드롭다운**(2026-06-23): board 경매/구매 드로어가 바이어·컨사이니를 car-erp 목록에서 선택(→ purchase-sync v3 `buyer_id`/`consignee_id` 송신). ⚠️ **Jin 결정 = 영업 본인 스코프**(인계문서의 "전체 활성 허용" 권장과 다름). `buyers` 가 비스코프였다면 IDOR 불변식 깨는 첫 사례라 거부 — 본인 바이어만. board 는 신차에 본인 바이어만 지정 가능(타 영업 바이어 필요 시 car-erp 에서 수동). 미구현 시 board graceful degrade(수동 입력).
- **환율0 외화**: `sale_unpaid_amount_krw_cache`가 `NULL`이면 그대로 `null` 반환 + `currency`·`exchange_rate` 동봉. board는 `null`을 "환율 미입력"으로 표시(절대 `0`/완납 coerce 금지).
- N+1 방지: `with(['finalPayments','purchaseBalancePayments','receivableHistories'])`.

### 4-0. 매입 등록 락 (`GET /buyers` 동봉, 2026-08-10)

> **왜 여기인가** — car-erp 의 매입 락 4겹은 전부 차량관리 화면 `save()` 안에 있다. board 가 밀어넣는
> 연동 B(`POST /internal/purchase-sync`)는 `Vehicle::create` 직접 호출이라 **어느 락도 안 거친다**.
> 그렇다고 수신 시점에 거부하면 안 된다 — board 는 이미 `status='won'`(낙찰 = 돈이 나간 뒤)에 보내므로,
> 거부하면 회사가 소유한 차가 ERP 에 없는 상태가 될 뿐이다. **막을 수 있는 유일한 지점은 상류**,
> 즉 영업이 바이어를 고르는 순간이다. 그래서 판정을 드롭다운에 실어 보낸다.

`GET /buyers` 의 각 행에 아래가 추가된다(기존 필드는 그대로 — 전방호환).

```json
{
  "id": 12, "name": "OSAKA MOTORS", "country": "Japan",
  "purchase_locked": true,
  "purchase_lock": {
    "locked": true,
    "mode": "unsecured",              // unsecured(금액 판정) | ratio(미수율 판정) | off(락 토글 OFF)
    "basis": {                        // ⭐ 락을 **실제로 결정하는** 값 — board 는 이것만 표시한다
      "kind": "unsecured_krw",        // unsecured_krw | ratio | null(근거 없음·토글 OFF)
      "current": 0,                   // 남은 무담보(원)  /  ratio 면 현재 미수율(%)
      "limit": 5000000                // 무담보 한도(원)  /  ratio 면 임계(%)
    },
    "reference": {                    // 참고 숫자 — 🚫 락 판정과 무관
      "unpaid_krw": 92000000,
      "vehicle_count": 3,             // 선적 전 진행중 대수
      "unpaid_ratio_pct": 92.0,
      "available_krw": 0,             // 보증금 여력 = 입금액×비율 + 무담보 − 매입 지급
      "unsecured_limit_krw": 5000000,
      "unsecured_available_krw": 0
    }
  }
}
```

- **판정 = ERP `App\Services\PurchaseRegistrationGate` 단일 출처.** 화면 저장 게이트와 **같은 함수**를 탄다.
  🚫 board 가 조건을 옮겨 적지 말 것 — 갈리는 순간 영업은 board 에서 "가능"을 보고 돈을 쓴 뒤 ERP 에서
  막힌다. board 는 `purchase_locked` 를 **그대로 신뢰**해서 표시·차단만 한다.
- 🚨 **`basis` 와 `reference` 를 나란히 렌더하지 말 것.** ratio 모드에서 `available_krw`(보증금 여력)는
  락 판정과 **분모·분자가 아예 다르다**. 그래서 *"여력 0원인데 등록 가능"* · *"락인데 여력 1천만"* 이
  **둘 다 정상**으로 나온다. 나란히 보여주면 영업이 반드시 오판한다 — 근거는 `basis` 하나뿐이다.
  (억지로 일치시키려 하면 매입 락이 망가진다. 그 어긋남은 `BoardPurchaseLockApiTest` 가 박아뒀다.)
- **`basis.current/limit` 은 숫자로만 다룰 것** — JSON 이 `20.0` 을 `20` 으로 직렬화하므로 정수/실수가 섞인다.
- **`mode`**: 바이어에 무담보 한도가 설정돼 있으면 `unsecured`(무담보 잔액 0 = 락), 아니면 `ratio`(미수율 > 임계 = 락).
  시스템관리자가 매입 락 토글을 끈 회사는 전부 `off` + `locked=false` + `basis.kind=null`.
- **판정 근거가 없는 바이어**(차량 0대 · 무담보 미설정)는 `locked=false` + `basis.kind=null`. 신규 바이어가 막히면 안 된다.
- **락은 절대 규칙이 아니다** — ERP 화면에서는 [관리]·최고관리자가 사유를 적고 **1회 통과**시킬 수 있다
  (다음 차는 또 발동, 지속 토큰 없음, `AuditLog(purchase_gate_override)`). board 에서 막혔다고 끝이 아니라
  **"ERP 관리자 승인이 필요하다"** 로 안내하는 게 맞다.
- **스코프**: 미수 금액이 실리므로 본인 바이어 스코프가 더 중요해졌다. 기존 `salesman_id` 스코프 그대로.
- 성능: 바이어당 쿼리를 돌리지 않는다(`Buyer::computeReceivableGaugesFor` — 차량·한도 각 1쿼리).
  ⚠️ 단 그 1쿼리는 **상태 필터가 없다** — 거래완료·출고분까지 끌어와 PHP 에서 버린다(게이지가
  `completed_*`·`shipped_*` 를 집계하기 때문). 즉 **단조증가**한다. 실측 2026-08-10 heymanerp =
  가장 바쁜 영업이 바이어 16명 · 차량 **239행**(나머지는 3행 이하)이라 지금은 문제없다.
  드로어가 느리다는 제보가 오면 **여기부터 볼 것**(같은 병으로 `purchases()` → `inventory()` 를
  2026-08-09 에 갈아엎었다). 좁힐 땐 API 경로만 — 화면(`buyers/index`)은 `completed_krw` 를 쓴다.
- 가드 = `tests/Feature/BoardPurchaseLockApiTest`(API 판정 ≡ 저장 게이트, 모드 분기, 토글 OFF, 판정식 복제 정적 검사).

### 4-2. 차량 메타 — 차대번호·브랜드/차종 (board 인계 2026-08-10)

> 요청(jin) = **"차량번호가 보이는 곳이면 차대번호와 브랜드/차종도 같이"**. board 는 표시만 한다 —
> 응답에 없으면 아무것도 못 그린다. 인계 = board `meetings/handoff-carerp-portal-vehicle-meta.md`.

차량 행을 내보내는 **모든** 응답에 아래 3키가 함께 나간다(기존 필드 불변 — 전방호환).

```json
"vin": "KMHXX00000000001",   // ERP nice_reg_vin
"brand": "현대",
"model_type": "그랜저 IG"
```

**적용 지점 (컨트롤러 2개 — ⚠️ 하나만 고치면 절반만 된다)**

| 컨트롤러 | 응답 | board 탭 |
|---|---|---|
| `InternalPortalController` | `receivables` | 미수금 |
| `InternalPortalController` | `sales` | 판매내역 |
| `InternalPortalController` | `inventory` (4분류 전부) | 재고 |
| `ShippingRequestController` | `shippable` | 선적요청(미배정 차) |
| `ShippingRequestController` | `bundles` → **`vehicles[]`** | 선적요청(묶음 pill·변경요청 행) |

- 🚫 **`settlements` 는 제외** — board 화면에 차량 행이 없고(바이어별 집계만 렌더) 인계문서도
  "넣어도 board 는 안 쓴다"고 명시했다. 안 쓰는 필드를 노출면에 올리지 않는다.
- **단일 출처 = `Vehicle::portalMeta(?Vehicle)`.** 각 지점이 배열을 손으로 짜지 않는다 —
  키가 갈리면 board 는 **에러도 없이 그냥 안 그린다**(없는 필드 = degrade). null-safe 라
  `bundles` 처럼 `$r->vehicle` 이 null 일 수 있는 자리에서도 그대로 쓴다.
- 값이 없으면 **`null`**(빈 문자열 아님). 각 필드 독립 degrade라 **car-erp 배포 전에 board 를 올려도
  화면이 안 틀어진다** — 그래도 올릴 이유는 없다(보일 게 없다). 순서 = **car-erp → board**.
- 🔒 **VIN 노출 판단(2026-08-10)** — 허용. VIN 은 **차량 식별자이지 소유자 식별정보가 아니고**
  (⛔ 목록 = RRN·소유자명/주소·계좌·마진) 암호화 대상도 아니다. 이 엔드포인트들은 전부 **영업 본인
  차량 스코프**라, 그 영업이 ERP 기본정보 탭·선적서류(이미 다운로드 가능)에서 보는 값과 같다 —
  노출면이 늘지 않는다. 🚫 `portalMeta` 에 소유자·계좌 필드를 얹지 말 것(그 순간 이 근거가 무너진다).
- 가드 = `tests/Feature/BoardPortalVehicleMetaTest`(5개 응답 전수 · null degrade · 키 손코딩 정적 검사 · PII 누출).

### 4-3. 차량 존재 확인 — `GET /vehicles/exists?ids=1,2,3` (2026-09-28, 야간 배치 실행기 1단계)

board 의 **전송 감사 명령 `board:purchase-sync-audit`**(board dev `cb99743`) 전용. 「board 는 완료(`synced`+`car_erp_vehicle_id`)인데 ERP 엔 없는 차」를
집합 차이로 확정할 때 쓴다(기획 정본 = car-erp `docs/design/agent-virtual-office-analysis.md` §11·§12).

- 인증 = 기존 board-read HMAC(§1) 그대로. **스코프 없음**(salesman_email 불필요) — 응답이 id 의 존재 여부뿐이라 새는 정보가 없다.
  🚫 차량번호·금액·바이어를 싣지 말 것 — 싣는 순간 §2 본인격리 대상이 된다.
- 요청 = `ids` 콤마 구분 정수, **한 번에 500개까지**(초과·유효 id 0개 = 422). 중복·비정수는 무시.
- 응답 = `{ "exists": [1,2], "missing": [3], "deleted": [4] }` (오름차순). 🔀 **2026-10-06 (jin) — 소프트 삭제된 차는 `deleted`** 로 따로 온다.
  09-28 엔 「산 행인가」가 질문이라 `missing` 으로 쳤는데, ERP 에서 board 차량을 지울 때마다 그 차가 **영원히** 아침점검 빨간 줄에 남았다
  (10-06 heymanerp 5대 = 전부 ERP 에 생긴 뒤 ERP 에서 지운 차). `missing` = **전송 누락(ERP 에 아예 없음)** 만.
  ⇒ board 감사 명령은 `deleted` 를 `missing_in_erp` 에 **넣지 않고** `counts.deleted_in_erp` 로 따로 센다(목록은 `deleted_in_erp:[…]` 선택).
  ERP 아침점검은 `deleted_in_erp` 를 실패가 아니라 「(ERP 에서 지운 차 N건 — 참고)」로 붙인다. ERP 쪽이 먼저 배포돼도 board 는 모르는 키를
  무시하고 `missing` 에서 빠지므로 **하위호환**(배포 순서 무관).
- 🔀 **2026-11-16 (jin «에러로 보기에는 문제가 있다») — `erp_id_without_synced`(ERP id 있는데 board 상태 미완료)도 같은 갈래.**
  낙찰로 넘겼다가 board 에서 되돌리고 ERP 에서도 지운 매물은 정정 흔적이다(실례 ssancarboard #72 351러7638 / ERP 7612, 11-06 2분 사이).
  board 가 그 후보의 erp id 를 이 엔드포인트로 대조해 `deleted` 인 것은 빼서 **`counts.erp_id_deleted_in_erp`** + 목록 `erp_id_deleted_in_erp:[{listing_id, vehicle_number, car_erp_vehicle_id}]`
  (board master `b57b845`). ERP 호출 실패면 새 키 `null` · `erp_id_without_synced` 는 안 뺀 값. ERP 아침점검은 「(board 에서 되돌리고 ERP 에서 지운 매물 N건 — 참고)」(ERP `0a524789`).
  다시 낙찰하면 ERP 는 지운 차를 멱등 대상으로 안 봐서(`PurchaseSyncController.php:145`, withTrashed 아님) 새 차가 생긴다 — 데이터 피해 없음.
- 감사 명령이 매일 07:40 에 부르고, 결과 JSON 을 ERP 08:00 아침 점검(`BOARD_AUDIT_JSON`)이 읽어 「board→ERP 전송·정합성」 2행을 붙인다.
  ⚠️ board 는 **두 박스**에 있다(heymanboard `/var/www/board` · ssancarboard `/var/www/board-ssancar`, board 세션 09-28 정정) — 각 ERP 는 **같은 박스의** board 파일을 읽는다.
  ⚠️ 정체 시계는 `updated_at` 이라 won 행을 다른 이유로 저장하면 60분이 다시 시작한다(엄밀히 하려면 `board_audit_logs` 의 won 전이 시각 — 후속, jin 결정).
- 가드 = `BoardVehicleExistsApiTest` · `BoardSyncHealthRowsTest`.

### 4-1. 환율 read (`GET /rates`) — board 가 car-erp 값 받아쓰기 (2026-07-03)

> 인계 = board `meetings/handoff-car-erp-exchange-rate.md`. 결정 B: board 가 독자 스크래핑(Frankfurter/ECB) 대신 **car-erp 값을 그대로 받음** — 같은 소스를 각자 긁으면 시점차로 어긋나므로 단일 소스(car-erp)로 통일해야 100% 일치.

| 메서드·경로 | 반환 | 비고 |
|---|---|---|
| `GET /rates` | `{rates:{USD,JPY,EUR,GBP,CNY}, fetched_at, source}` | ⚠️ **스코프 없음**(환율은 전역값, `salesman_email` 불필요). HMAC 인증만. |

- `rates.{CUR}` = **car-erp 가 실제 계산·저장에 쓰는 네이버 전신환 매입률(송금받을때) 원본 그대로** (`ExchangeRateService::getRates`). ⚠️ **반올림 금지** — 정수화하면 board 값과 어긋나 통일 목적이 무너짐(소수 그대로). JPY 는 **100엔 기준**(car-erp 관례). 조회 실패 통화는 키 생략 → board 는 없는 통화는 자체 폴백(마지막 캐시→config) 유지.
- `fetched_at` = car-erp 가 마지막으로 네이버에서 긁은 시각(`Y-m-d H:i`, 신선도 표시용, null 가능). `source` = `naver_전신환매입률`.
- car-erp 는 이미 이 환율을 1h 캐시로 저장/조회 중 → **그 값을 노출만** 함(새 스크래핑 없음, 부하 무시). board 는 lazy `refreshIfStale`(1h)로 호출 → car-erp 부하 1시간 1회.
- **배포 순서**: car-erp `/rates` 먼저 배포 → board 소스 전환. (엔드포인트 없으면 board 는 폴백으로 도니 안전.)

**마감환율 블록 `closing` (2026-11-27, jin 지시 — board 매입예정·전달 대기·구매 화면이 ERP 대시보드처럼 실시간 + 마감환율을 보여 준다)**

```jsonc
// GET /rates            → 최신 마감(업무 대시보드 「전날 마감」과 같은 값)
// GET /rates?closing_date=2026-11-22 → 그 날짜 기준
"closing": {
  "date": "2026-11-26",                      // 실제 값이 있는 날짜(Y-m-d). 통화마다 다르면 가장 오래된 날
  "stale": false,                            // 받아야 할 날(직전 평일)보다 늦으면 true. 날짜 지정 조회는 늘 false
  "receive": {"USD": 1516.4, "JPY": null, "EUR": 1650.6, "GBP": null, "CNY": null},   // 송금받을때
  "base":    {"USD": 1531.5, "JPY": null, "EUR": 1667.2, "GBP": null, "CNY": null}    // 매매기준율
}
```
- 단일 출처 = `DailyExchangeRate::closingSummary()` — 대시보드와 이 응답이 같은 함수를 쓴다. 🚫 board 는 날짜·stale 을 다시 계산하지 않는다.
- 통화 5종 키는 늘 있고 값이 없으면 `null`(매매기준율이 없는 옛 날짜 포함). **값이 하나도 없으면 `closing: null`.**
- `closing_date` = 그날, 주말·공휴일이면 직전 영업일(`rate_date <= closing_date` 최신). 모양이 `Y-m-d` 가 아니면 `422 {"error":"invalid_closing_date"}`.
- 기존 키(`rates`·`fetched_at`·`source`)는 인자와 무관하게 그대로. `closing` 을 모르는 board 는 무시하므로 배포 순서 무관.
- 표시용이다 — 계산·ERP 전송에 쓰는 환율은 종전 `rates` 그대로. 판매잔금 자동 기록 환율 종류(receive/base 중 무엇)는 이 응답에 없다(jin 미결정).
- 가드 = `BoardPortalApiTest::test_rates_carries_the_closing_block_and_accepts_a_closing_date`.

## 5. ③ 선적·B/L 묶음 (bundle) — 영속 그룹 + 선언형 sync + 재무 집계
> **v2 묶음 모델 (2026-06-30, jin 4턴 설계).** 구 단발 선적요청(1 POST=1 batch, 판매완료서 자연소멸, car-erp만 취소)을 **영속 묶음**으로 확장. 핵심 통찰 = **1 묶음 = 1 선적 = 1 B/L = 1 오리지널/써랜더.** 묶음은 선적단계→B/L단계까지 살아있고 board에서 안 사라짐(같은 묶음을 B/L요청으로 재사용). 회의록 = `docs/meetings/2026-06-18-board-portal-api.md` + `docs/meetings/2026-06-30-bl-shipment-bundle-v2.md`(풀회의 조건부 GO) + 본 절.
>
> **🔑 jin 결정 반영 (2026-06-30 회의 후)**:
> 1. **알람 target_role 분리** — 선적요청=`수출통관`(현행 유지) / **B/L요청·변경요청=`관리`**. ⚠️ 현재 [관리]가 실무를 다 겸하므로 **`관리`가 두 종류 알람을 모두 볼 수 있어야 함**(`TaskAlarm::visibleToScope`·`User::canSeeAlarm`에서 관리가 수출통관 타겟 알람도 보이는지 확인 — 관리∈clearance이므로 통상 가시).
> 2. **v1 → v2 한 번에 교체(하위호환 불필요)** — board 포털 base가 deploy #11로 **배포는 됐으나 board가 실제로 미가동**(실트래픽·실데이터 0, jin 확인). 따라서 구 `POST /shipping-request`(단발)은 병존 없이 **`/sync`로 교체/제거**, `/shippable` 의미축소도 자유 적용(board 의존 없음). Codex의 "병존" 권고는 board 라이브 전제였으므로 기각.
> 3. (파생) `InternalPortalController::finance() L199 ?? 0` 버그는 board 미가동이라 **현재 실사용자 오표시는 없음** → "긴급"에서 "**board 가동 전 수정 필수**"로 격하(여전히 묶음 집계 전 수정).

### 5-0. 묶음 = 얇은 그룹 레이어 (⚠️ 새 테이블 없음)
- 저장 = **기존 `shipping_requests` 행(멤버십, vehicle 단위) + `batch_id`(영속 식별자)**. `shipping_requests`는 **하드삭제 안 함**(cancel=`status='cancelled'`, 끝=`done`) → 묶음은 항상 살아있음.
- **B/L 실데이터(`bl_document`·`bl_number`·`vessel`…)는 `vehicles`에 저장** — 진행상태 cascade(`bl_document → 거래완료`)가 **per-vehicle**이라 다른 집은 불가(drift). 묶음은 `batch_id` + `bl_type`(영업 요청값) + `bl_status` 플래그만 갖는 **그룹/의도 레이어**.
- **컬럼 추가 (마이그 2개 — 2026-06-30 회의 확정)**: ① `shipping_requests`에 `bl_type`(`original`/`surrender`, nullable)·`bl_status`(`none`/`requested`/`issued`, default none)·`change_requested_at`(nullable)·`change_request_meta`(json) ② **`vehicles.bl_type`**(nullable — 이중가드가 `bundle.bl_type` vs `vehicle.bl_type` 비교할 컬럼. 없으면 silent null 비교). 둘 다 nullable/default → MySQL 8 INSTANT DDL 무중단(ssancarerp 0초). `ShippingRequest` 상수(`BL_TYPES`/`BL_STATUS`)·`$fillable`·`$casts`(json) 추가 필수(누락 시 4엔드포인트 500). 기존 `status`(requested/in_progress/done/cancelled)=선적단계.
- **⚠️ `vehicles` 컬럼(특히 `export_buyer_id`)에 적재 금지** — C4/C5 게이트(`guardStageOrderForExport`)·`ManagementWorkflowChecklistTest:375` 회귀.

### 5-1. 읽기 — `GET /shippable` (새로 묶을 차 후보) + `GET /bundles` (영속 묶음)
- **`GET /shippable?salesman_email=`** — **새로 묶을 차 후보만.** `sale_price > 0` **AND** `sales_channel='export'` **AND** `bl_loading_location` 없음 **AND** `bl_document` 없음 **AND** **아직 출항 전**(`shipping_date` 가 비었거나 미래) **AND** 아직 어느 open 묶음에도 없음. + 바이어·컨사이니(기존 선택만, 신규입력 v2).
  - 🔀 **2026-08-11 후보 확대 (board 인계 §4, jin).** 구 조건은 `progress_status_cache='판매완료'` 였는데 그건 **판매대금 완납**을 뜻해서 미수 있는 차가 아예 안 떴다. 영업은 **돈 들어오기 전에 미리 묶어 서류를 준비**하려 한다 → 판매중까지 넓혔다. (게이트를 새로 만드는 게 아니다 — 진행 판단은 지금처럼 관리 몫이고, 미수 표시로 구분한다.)
  - 🚢 **2026-12-03 — 이미 출항한 차는 뺀다 (board 요청 · jin 승인).** `shipping_date ≤ 오늘`(23:59:59 경계, ERP 의 「떠났다」 판정과 같은 식 — ETA 유무는 안 본다)인 차는 후보에서 빠진다. 선적일이 비었거나 미래(예정)면 남고, 선적대기 항로도 선적일이 지나기 전까지 남는다. board 변경 없음(행 모양 그대로, 건수만 준다). 실측 12-03: ssancarerp 후보 4,704 → 406 · heymanerp 140 → 45 · karabaerp 148 그대로. ⚠️ 알고 가는 것 = 예정일로 적은 선적일이 지났는데 실제로 안 떠난 차는 ERP 에서 날짜를 고칠 때까지 후보에 없다 · 떠난 뒤에는 묶을 수 없다. 가드 = `BoardShippableScopeTest::test_vehicles_that_already_sailed_are_not_candidates`.
  - ⚠️ **"이미 떠난 차"는 진행상태 라벨이 아니라 구조로 뺀다** — 반입지(항구 스테이징 시작) / B/L(발급 완료). 라벨을 쓰면 v3 grandfather(`수출통관중` 등)에서 조용히 빠진다. v4 cascade 상 `판매완료` 는 이 둘이 모두 비어야 도달하므로 **구 후보를 하나도 안 떨어뜨리는 순수 확대**다(가드 = `BoardShippableScopeTest::test_widening_never_drops_a_previously_visible_vehicle`).
  - 🚫 **`warehouse_out_date`(출고일)로 거르지 않는다.** board 인계는 "출고 후 차가 후보로 돌아오면 안 된다"고 썼지만, 운영엔 **반입지 없이 출고일만 찍힌 차**가 많아 그걸로 거르면 **지금 보이던 후보가 대량으로 사라진다**(heymanerp 실측: 현행 후보 29대 중 대다수). 요구의 본뜻(= 새로 돌아오면 안 된다)은 위 두 조건으로 이미 충족된다.
  - 📊 **미수 필드 동봉 (인계 §5)**: `currency`·`unpaid_krw`·`unpaid_ratio`·`fully_paid`. 이름은 `/sales`·`/receivables` 와 **동일**(board 가 분류를 발명하지 않는다). ⚠️ `unpaid_krw` 의 **null 은 그대로 흘린다** — 환율 미입력이라 완납 판정 불가라는 뜻이고, 0 으로 바꾸면 가짜 완납이다(§5-4).
- **`GET /forwarding-companies`** (2026-08-11, 스코프 없음 — 회사 공용 명부) — 활성 포워딩사 `{id, name}` 만. board 는 **고르기만 한다(신규 생성 없음)**: 오타·중복 등록이 지급 명부를 오염시키는 경로를 안 만든다. 명부에 없으면 ERP 에서 등록. ⚠️ 담당자·연락처·주소는 안 내보낸다(§3).
- **`GET /bundles?salesman_email=`** — **영업 본인 묶음 전체(전 상태, 안 사라짐).** 묶음별:
  - `batch_id`·`shipping_method`·`bl_type`·**`ship_status`**(선적단계 — ⚠️ 키 이름은 `ship_status`, 스펙 초기 텍스트의 `status` 아님. 권위=구현)·`bl_status`·`vehicles[]`(번호·차별 status).
  - **⚠️ `buyer`/`consignee` = `{id, name}` 객체** (이름 문자열 아님 — board 가 sync 재전송 시 `buyer_id` 필요. 문자열만이면 묶음 누락→자동취소 footgun. 2026-06-30 board e2e 차단이슈) + **`consignees`=`[{id,name}]`**(그 바이어 컨사이니 옵션, 편집용). buyer 없으면 `null`·`[]`.
  - **재무 집계**(아래 5-4): `sales_by_currency`·**`unpaid_by_currency`**(2026-10-29, 판매 통화별 미수 — board 묶음 카드는 이걸 표시, 원화 `unpaid_total_krw` 는 게이지·완납용)·`unpaid_total_krw`·`fx_missing_count`·`fully_paid`·`unpaid_ratio`·`surrender_unpaid_warning`. 차량 행(`/shippable`·`bundles.vehicles[]`)에는 `unpaid`(판매 통화 금액, `currency` 옆) 추가.
  - **묶음 속성 되돌려주기 (2026-08-11)**: `forwarding_company`(=`{id,name}`|null)·`transport_fee_usd_total`(int|null). 없으면 board 가 묶음을 다시 열었을 때 칸이 비고, 그대로 재전송하면 값이 날아간다.
  - `change_requested`(in_progress 변경요청 대기 여부).
  - 📊 **`vehicles[]` 행마다 미수 4필드 (2026-10-14, board 요청·jin 승인)**: `currency`·`unpaid_krw`·`unpaid_ratio`·`fully_paid` — `/shippable` 과 **같은 이름·같은 의미**(원본 = `shippable()` map). 묶인 차는 `/shippable` 에서 빠지므로 이 행이 유일한 출처다. `unpaid_krw` null = 환율 미입력(0 아님), `fully_paid` 는 cache 가 있고 ≤ 0 일 때만 true. 차량이 지워진 행은 전부 null/false. 가드 = `BoardPortalApiTest::test_bundles_vehicle_rows_carry_the_same_unpaid_fields_as_shippable`.
  - → board "내 선적묶음" 영속 뷰 + 미수 게이지. *(이게 "묶음이 화면에서 안 사라짐"의 구현)*

### 5-2. 쓰기 — 선언형 sync + B/L요청 + 변경요청 (모두 HMAC, 본인 차만)
- **`POST /shipping-requests/sync`** — 영업의 **"지금 원하는 묶음 전체(desired state)"** 전송 → car-erp가 현재 open 행과 diff.
  ```json
  { "salesman_email":"...",
    "bundles":[
      { "buyer_id":N, "consignee_id":N, "shipping_method":"RORO|CONTAINER", "bl_type":"original|surrender|null",
        "forwarding_company_id":N, "transport_fee_usd_total":1000, "vehicle_ids":[A,B] }
    ] }
  ```
  - 🚚 **`forwarding_company_id`** (2026-08-11, 인계 §6) — **활성 명부에 있는 id 만**(아니면 `422`, 부분 적용 없음). 드롭다운에서 골랐다는 건 검증이 아니다(§8 #28). 값은 묶음에 저장되고 **차량 원장 `vehicles.forwarding_company_id` 에도 반영**된다 — board 가 `vehicles` 컬럼에 쓰는 첫 사례다.
    - ✅ **§5-0 「vehicles 적재 금지」에 안 걸린다**: 그 금지는 `export_buyer_id` 처럼 C4/C5 게이트 트리거인 컬럼 얘기다. 이 컬럼은 `guardStageOrderForExport` 의 `$hasExportInput` 에도, `LEDGER_LOCK_FIELDS` 에도 없다(2026-08-12 실검증). C4/C5 자체가 UI `save()` 에서만 호출돼 API 저장은 안 탄다.
    - ⚠️ 채우는 순간 그 차가 관리 할 일 큐 **`forwarding_missing` 에서 빠진다**(jin: 그래도 된다 — 영업이 아는 걸 미리 채워주는 것). 대응 = 값 변경을 `AUDITED_COLUMNS` 로 감사에 남기고, ERP 선적 화면 묶음 카드에 「포워딩사 ○○ (영업 지정)」으로 표시.
    - 🧭 **덮어쓰지 않는다 — 묶음의 값이 실제로 바뀌었을 때만 차량에 민다.** sync 는 선언형이라 저장할 때마다 전체가 온다. 매번 덮으면 **관리가 ERP 에서 고친 값이 조용히 되돌아간다**(가드 = `test_resync_does_not_revert_a_manual_correction`).
  - 💵 **`transport_fee_usd_total`** (2026-08-11, 인계 §7) — 묶음 총액(USD 정수). **`CONTAINER` 묶음에서만** 받는다(RORO 면 서버가 버린다 — board 를 믿지 않는다). 멤버 차량에 **1/N** 로 `vehicles.transport_fee_usd`(회계 미포함 기록칸)에 기입.
    - 🧮 **분할 규칙**(단일 출처 = `ShippingRequest::splitFreightUsd`): 몫 = `intdiv(총액, 묶음 전체 대수)`, **나머지는 최소 `vehicle_id` 한 대**가 받는다(재전송해도 같은 차가 받아 값이 안 흔들린다).
    - **비어 있을 때만 채운다**(jin 확정. NULL·0 둘 다 빈 것으로 봄). 그래서 **기입 합계가 총액과 안 맞을 수 있다** — 분모는 언제나 전체 대수이고 수기값은 보호되기 때문. 의도된 결과다.
    - 💱 **판매통화 환산 → `vehicles.transport_fee` (2026-11 주말 기획, jin 10-28 결정 · ✅ 2026-10-29 구현, dev — `ShippingRequestController::applyBundleToVehicle`, 가드 `BoardShippableScopeTest::test_container_freight_conversion_*` 4건 — board 변경 0)**
      같은 1/N 적용 지점(`applyBundleToVehicle`)에서 **USD 몫 × (`usd_exchange_rate` ÷ `exchange_rate`)** 를 **판매통화 운임비 `transport_fee`** 에 넣는다. 정본 기획 = board `meetings/plan-2026-11-weekend-freight-passport.md` ① 「✅ 결정값」.
      - **빈 칸만**(USD 칸과 같은 규칙 — `transport_fee` NULL·0 일 때만). 덮어쓰기 ❌ — 관리가 친 값 보호 + 2차 마감 차는 `transport_fee` 가 원장 락이라 sync 가 예외로 죽는 경로를 안 만든다.
      - **`usd_exchange_rate` 또는 `exchange_rate` 가 없으면(NULL·0) 기록하지 않는다**(jin «환율 없는 차는 기록하지 마»). 당일 환율 자동 대입 ❌. 응답은 **별도 키 `freight_skipped`** = `{"<vehicle_id>": "no_rate" | "ledger_closed"}`(없으면 `{}`) — 기존 `skipped[]` 는 IDOR 뜻이라 섞지 않는다. `ledger_closed` = 2차 마감 차(원장 락이라 건너뜀, 예외 없음).
      - **판매가 고정** — 총판매가(`sale_total_amount`)·면장 기준액(`declaration_base_amount`, 운임 포함)·통관 SET `구매리스트!D15` 는 전부 `transport_fee` 에서 **파생**이라 따로 안 건드린다. 면장이 수기(CIF/FOB)인 차는 저장 훅 ③ 보존 규칙대로 안 움직인다.
      - sync 마다 재계산 ❌ · 묶음 이탈 차는 남긴다 · 기존 차 소급 ❌.
      - 실효과 = CFR 컨테이너 차의 정산 블로커 `freight_unconfirmed`(`Vehicle::isFreightConfirmedForSettlement`) 가 풀리고 `saved` 훅(`wasChanged('transport_fee')`)이 정산 자동 생성을 다시 건다 — **기존 동작 그대로**(결정 기록 없음, 운영 첫 사례에서 확인). 감사는 `AUDITED_COLUMNS` 의 `transport_fee` 로 자동.
      - 가드(착수 때) = 환산값 1건 · 빈 칸만 · 환율 없으면 skip · 재sync 무변경 · 면장 자동 추종 · 2차 마감 차 무예외.
  - diff(트랜잭션): desired에 있고 open 없음→**생성** / `requested`이고 attrs 변경→**갱신**(bundle 이동 시 batch 재배치) / **`requested`이고 attrs 전부 동일→no-op**(갱신·`requested_at`·관리 알람·`updated[]` 전부 없음, 응답 어느 배열에도 안 셈 — 2026-10-14 board 요청, 가드 `BoardPortalApiTest::test_sync_leaves_unchanged_requested_rows_alone`) / desired에 없고 `requested`→**자동취소**(+알람 resolve) / `in_progress`→**잠금**(desired 유무로 자동변경·자동취소 안 함).
  - 응답 `{created:[], updated:[], cancelled:[], skipped:[], locked:[], freight_skipped:{}}`(2026-10-29 `freight_skipped` 추가 — 위 💱).
  - **⚠️ board 측 강제**: payload는 **반드시 영업 전체 desired 묶음**. 일부만 보내면 빠진 `requested` 차가 **의도치 않게 자동취소**됨 → board는 `/bundles`로 전체를 그려놓고 영업이 빼/옮긴 것만 반영해 통째 전송.
- **`POST /bundles/{batch}/bl-request`** — 기존 묶음의 **B/L요청 재사용**. `{ salesman_email, bl_type:"original|surrender" }` → `bl_type` 확정 + `bl_status='requested'` + 관리 알람. (선적요청을 베낀 별도 시스템 아님 = 같은 묶음의 상태 전이.)
- **`POST /bundles/{batch}/bl-cancel`** — **B/L요청 무름**(영업 오발송 정정, 2026-06-30 board 요청). `{ salesman_email }` → `bl_status='requested'→'none'`(`bl_type`은 유지=재요청 prefill) + 관리 `bl_requested` 알람 resolve. **이미 발급(`issued`)됐으면 `409 already_issued`**(관리가 발급함 → 무름 불가, 관리에게 문의). IDOR — batch 의 모든 행이 본인 차.
- **`POST /shipping-requests/change-request`** — `in_progress`(관리 착수) 차의 **명시적** 변경/취소 요청. `{ vehicle_id, salesman_email, note }` → `change_requested_at`·`change_request_meta` 기록 + 관리 알람. **자동적용 안 함** — 관리가 화면에서 수락(취소/재오픈)/거절. (omission으로 cancel-request 추론 절대 금지.)

### 5-3. car-erp 후단 — 「선적·B/L 묶음」 화면 (구 「선적요청」 확장)
- 라우트 `erp.shipping-requests.index` 확장. 선적단계(requested→in_progress→done) + **B/L단계**(bl_status) 같이 표시. done/취소/B/L요청·변경요청 수락거절·자동취소 반영.
- 묶음별 **미수 게이지(`unpaid_ratio`)** + 완납뱃지 + **환율 미입력 N대 경고** → 관리가 "이 묶음 B/L 발급 가능?" 한눈에.
- **「B/L 발급」 bulk-apply**: bl_status='requested' 묶음에서 관리가 1회 클릭 → 공유 B/L 필드(`bl_number`·`bl_type`·`container_number`·`vessel_name`·`bl_loading_location`)를 **멤버 차량 전체에 트랜잭션 일괄 기입** → bl_status='issued'. (B/L 문서 업로드는 차량별, 이중가드 적용.)
- **이중가드 (B/L 문서 업로드 전)**: `bundle.bl_type`(영업 요청) vs `vehicle.bl_type`(관리가 업로드 전 선택) **비교** — 불일치 시 경고. 가드는 **신규 B/L 문서 set 시에만** 강제(blDocFile 있거나 bl_document 빈→채움), **기존 B/L 보유 차(grandfather) 제외**(G1 박스 `if(! $g1HasExistingBl)` 패턴).
- **써랜더 × 미완납 = 경고만**(저장 허용). 최종 차단은 기존 **G1 100% B/L 게이트**(`unpaid_export_overrides` stage='bl').
- 알람 (jin 결정 분리): **선적요청 = `TaskAlarm` type `shipping_requested`·`target_role='수출통관'`**(현행 `fireShippingAlarm()` 유지) / **B/L요청·변경요청 = `target_role='관리'`**(신규 type). 즉시발동, done·취소 시 resolve. 관리가 실무 겸업이라 두 알람 모두 가시여야 함.

### 5-4. 묶음 재무 집계 (⚠️ 단일출처 SKILLS §13 — accessor만, raw SQL 재계산 금지)
> 구현 = **기존 `InternalPortalController`(`/finance`·`/by-buyer`) 집계 패턴 재사용**. 새 저장·새 accessor 없음.
```
unpaid_total_krw  = Σ sale_unpaid_amount_krw_cache (멤버, NULL 제외)
unpaid_by_currency = 통화별 Σ max(0, sale_unpaid_amount)   // 💱 2026-10-29 jin — 판매 통화 그대로. 환율 없는 차도 포함(통화 금액은 있다). 화면 표시는 이걸로
sales_by_currency = 통화별 Σ sale_price
fx_missing_count  = count(sale_unpaid_amount_krw_cache === null)        // 환율 미입력 차
unpaid_ratio      = Σ unpaid_krw / Σ(sale_total_amount × exchange_rate)  // fx-missing 양쪽 제외 → 게이지 fill
fully_paid        = (unpaid_total_krw <= 0) AND (fx_missing_count === 0)
```
- **⚠️ NULL(환율 미입력)을 0으로 합치지 말 것** — 가짜 "완납" → 가짜 B/L 발급 가능(cash_audit 교훈). 환율 미입력 1대라도 있으면 `fully_paid=false` + "환율 미입력 N대" 경고. **집계는 `whereNotNull('sale_unpaid_amount_krw_cache')` 또는 `filter(fn=>$v!==null)` 명시.**
- **⚠️ 기존 버그 동반 수정 (2026-06-30 회의 발견)**: `InternalPortalController::finance()` (≈L199)가 `$v->sale_unpaid_amount_krw_cache ?? 0`로 **NULL을 0(완납) coerce** — board 재무 미러가 **지금도 미수금을 낮게 오표시 중**(deployed). 묶음 집계 재사용 전 이 `?? 0` 제거(긴급). 묶음 집계 코드는 절대 이 패턴 답습 금지.
- **UI**: 묶음 미수 = **기존 미납 게이지 패턴(`unpaid_ratio`)** 재사용 + 보기 좋은 카드. **board·car-erp 양쪽 표시**. ⚠️ `fully_paid`·`써랜더×미완납 warning`은 **car-erp가 계산해서 내려보냄**(Codex+Spec-F 수렴 — board가 raw값으로 재계산하면 drift=운영장애). board는 **표시/경고만**, 절대 완납판정 재현 금지.
- 화이트리스트(§3): 미수금·통화·환율 **허용** / 마진 raw(`sales/vat/total_margin`) **금지**.

## 6. ①② 서류 다운로드 (프록시 스트림 — 선적 4종 + 판매계약서·인보이스)
- **`GET /documents/{type}?ids=1,2,3&salesman_email=`** — car-erp가 `DocumentFiller`로 동적 생성 → xlsx 바이트 스트림 반환(프록시). board가 그대로 전달.
- **type 화이트리스트 `BOARD_ALLOWED_TYPES`(필수)**: `roro_invoice_packing`·`roro_contract`·`container_invoice_packing`·`container_contract` + **2026-07-31 개방분** `sales_contract`·`invoice`. 그 외(`deregistration`·`deregistration_contract`·`poa`·`clearance`) **403** — ⛔ 말소서류엔 RRN·성명·주소 포함(§29 국외이전 차단).
- 차량 스코프 = `InternalSalesmanScope` 재적용(영업 본인 차만). throttle 별도(서류 생성 = PhpSpreadsheet CPU).
- 감사 = `DocumentAccessLog` 기록 + **신규 컬럼 `source='board_api'`·`actor_email=salesman_email`**(`user_id`는 null).

### 6-B. 🚨 빈 서류 차단 (2026-08-18 — board 인계 ② 질의 회신)

**질의**: 선적 계획(묶음 sync 전) 상태의 `vehicle_ids` 로 `sales_contract`·`invoice`·서명 세션을 발급해도 되나?

**답**: **된다.** 서류·서명 모두 **차량 id + 바이어 기준**이고 `shipping_requests` 행을 보지 않는다.
묶음이 없어도 정상 발급된다(가드 = `BoardDocumentBlankGuardTest::test_document_issues_without_any_shipping_request_row`).

**다만 가드를 추가했다** — jin: *"403 이 나면 바로 알지만, 내용이 빈 서류가 나오면 아무도 못 잡습니다."*

| 조건 | 응답 |
|---|---|
| 차량 중 하나라도 **바이어 미지정** | `422 No buyer: {차량번호}` |
| 차량 중 하나라도 **판매가 ≤ 0** | `422 No sale price: {차량번호}` |

- **전 type 공통**(선적 4종 포함). 한 대만 비어도 묶음 전체를 막는다 — 섞이면 그 줄만 빈 채로 인쇄된다.
- **전자서명도 같은 가드** — `SigningSessionService::validate()` 에 `no_sale_price` 추가(바이어는 종전부터 막고 있었다).
  서명본은 하드삭제 가드 대상이라 **한 번 만들어지면 되돌릴 수 없다.**
- ⚠️ **왜 필요했나 (재발 방지 근거 2개)**:
  1. 「1바이어」 검사(`unique()->count() > 1`)는 **buyer_id 가 전부 null 이면 통과한다**(unique 가 1).
  2. DB 도 못 막는다 — 운영 `chk_sale_required` 는 `sale_date`·`exchange_rate` 만 보장하고
     **`buyer_id` 는 보장하지 않는다**(SKILLS §25 2026-08-18 정정, `information_schema` 실측).
- 📌 **board 는 버튼 비활성화 조건을 추측하지 말고 422 메시지로 분기**할 것(`Mixed buyers`·`Mixed currencies` 와 같은 방식).

테스트 = `BoardDocumentBlankGuardTest` 9케이스.

---

## 7. 열린 항목 확정값
| # | 항목 | 확정 |
|---|---|---|
| 1 | 선적요청 컨사이니 | **기존 선택만**(신규 입력 v2) |
| 2 | 선적 가능 차 상태경계 | **`판매완료` + export + open묶음 없음**(`/shippable`=새로 묶을 차만 / 기존 묶음=`/bundles` 영속) |
| 3 | 알람 매핑 (jin 2026-06-30) | 선적요청=`shipping_requested`·`target_role='수출통관'`(현행) / B/L요청·변경요청=`target_role='관리'`. 관리 겸업이라 둘 다 가시 |
| 7 | 재구성·취소 (v2) | **선언형 sync** — `requested`=board sync로 자동취소·재구성 / `in_progress`=잠금, board "변경요청"→관리 수락거절 / car-erp 관리 취소도 유지 (양방향). 구 "board 취소 엔드포인트 없음" 폐기 |
| 8 | 묶음 영속·B/L 재사용 (v2) | 새 테이블 X. `batch_id` 영속 그룹 + `bl_status` 플래그. B/L실데이터는 vehicles(cascade per-vehicle). board는 `/bundles`로 전상태 조회 |
| 9 | 묶음 미수 총액 (v2) | `unpaid_total_krw`=Σ`sale_unpaid_amount_krw_cache`(NULL제외)+`fx_missing_count`. 미납 게이지 패턴, board·car-erp 양쪽 표시. 마진 raw 금지 |
| 4 | 운임비 매핑 | 판매배송(바이어向)=`transport_fee` / 매입배송(지급게이트웨이)=`cost_towing` **분리**. board 선적요청은 transport_fee 미접촉(관리가 입금 전 확정) |
| 5 | 서류 인증 | **프록시 스트림** |
| 6 | HMAC 시크릿 | **별도 `CAR_ERP_READ_HMAC_SECRET`** |

## 8. board 측 작업 (board repo — 참고)
- `config/services.car_erp`: `base_url`(=`https://heysellcar.com`) + `CAR_ERP_READ_HMAC_SECRET`. `CarErpReadService`(HMAC GET, **미설정 시 no-op 안전밸브**).
- HMAC 서명 = §1 canonical string과 **바이트 단위 일치**(METHOD·PATH·sorted query·timestamp·body·X-Nonce).
- 영업 화면: 재무 미러(④) → 선적요청(③) → 서류(①②). 전부 `car_erp_salesman_email ?: email` 스코프.
- **degrade**: car-erp 401/5xx·미설정 → "**조회 불가**" 표시(절대 `0원`/`완납` coerce 금지).
- 서류는 **선적 4종만** 요청(그 외 car-erp 403).
- 마진 raw 안 받음(미수금·정산상태·실지급액만).
- car-erp 응답 board측 캐싱(30~60초) 여부 = board 결정(throttle 완화).

### 8-1. v2 선적·B/L 묶음 board 작업 (handoff — board 세션에서 구현·커밋)
> car-erp가 §5 권위로 먼저 구현·배포 → board는 본 절 읽고 client 구현. **board 변경은 board repo/세션 커밋**(복사 금지=drift). 구 단발 선적요청 UI는 **병존 없이 교체**(board 미가동이라 안전).
1. **「내 선적묶음」 영속 뷰** — `GET /bundles` 폴링. 카드: 차목록·`status`(선적단계)/`bl_status`·`bl_type` + **미수 게이지(`unpaid_ratio`)**·`fully_paid` 완납뱃지·`fx_missing_count` "환율 미입력 N대" 경고. **car-erp 값 그대로**(재계산·0/완납 coerce 금지).
2. **선적 계획(재구성) 뷰** — `/shippable`(새로 묶을 차) + `/bundles`(기존) → 체크/이동/빼기 → **「동기화」 = `POST /shipping-requests/sync`로 전체 desired 전송**(⚠️ 부분=자동취소). 응답 `cancelled[]`/`locked[]` → "취소 N·처리중 N" 토스트. `in_progress`는 취소/이동 비활성 + "변경요청" 버튼만.
3. **오리지널/써랜더 선택기** — sync bundle별 `bl_type`(선택값, 미정 생략).
4. **B/L요청** — `POST /bundles/{batch}/bl-request`(`bl_type` 확정) + **무름** `POST /bundles/{batch}/bl-cancel`(`bl_status='requested'`일 때만, `409 already_issued`면 "관리 발급완료" 표시). **변경요청** — `POST /shipping-requests/change-request`(`vehicle_id`+note).
5. **HMAC** — 4신규도 §1 canonical 바이트 일치. `CarErpReadService` 재사용. 401/5xx/미설정 → "조회 불가" degrade.

## 9. 흡수 금지
- board가 `vehicles`/정산/회계 컬럼 **쓰기**(읽기 + 선적요청 지시만).
- 마진 raw·RRN·계좌 노출.
- 선적요청을 vehicles 상태 컬럼에 적재(게이트 회귀).

---

## 10. 판매계약서 전자서명 세션 발급 (2026-07-10 풀회의 — ERP 직접호스팅)
> 회의록 = `docs/meetings/2026-07-10-sales-contract-e-signature.md`(6부서+Codex/Gemini 조건부 GO). 인계 패킷 = `docs/integration/handoff-board-esignature.md`.
> **핵심 아키텍처**: 서명 페이지·서명본·증거 전부 **ERP가 직접 호스팅·완결**. board = **서명 URL을 바이어 1:1 채널(카톡/SNS)로 전달하는 창구만**.
> ⇒ **board는 계약서 바이트를 받지 않는다**(§6 프록시와 다름). 여권ID·주소 등 바이어 PII는 ERP-호스팅 서명 페이지에만 노출 → **§3/§29 화이트리스트 확장 불필요**(board 노출면 0). 서명본 회신 HMAC·board 프록시 PII·queue worker 문제 전부 회피.

### 10-1. `POST /internal/board/signing-requests` — 서명 세션 발급 후 서명 URL 반환
prefix `/api/internal/board`, 미들웨어 `[VerifyBoardReadHmac, throttle:board-read]` (§1 HMAC 동일 — POST라 canonical BODY = raw JSON).

**요청 (JSON body)**:
```json
{ "salesman_email": "sales@heyman.com",
  "vehicle_ids": [1215, 1216],
  "recipient_email": "buyer@example.com" }
```
- `salesman_email` (필수) — §2 IDOR 스코프(`SalesmanResolver::resolveActiveOrFail`). 매칭 실패/퇴사 = 403.
- `vehicle_ids` (필수, 1~30) — **all-or-nothing 계약 묶음**. 검증: 전부 `sales_channel='export'` + 전부 그 영업 소유(`salesman_id`) + **동일 바이어** + **동일 통화**(sales_contract 동질성 가드, §VehicleDocumentController::showMulti 재사용). 위반 시 422.
- `recipient_email` (선택) — 미전송 시 ERP가 **바이어 `contact_email`로 기본 설정**. 서명 완료 시 바이어가 페이지에서 최종 확정 입력.

**응답 (200)**:
```json
{ "signed_url": "https://heysellcar.com/sign/<token>?expires=...&signature=...",
  "contract_no": "SC2607-01215",
  "buyer": { "id": 42, "name": "ABC TRADING" },
  "currency": "USD",
  "vehicle_count": 2,
  "status": "pending",
  "expires_at": "2026-07-17T09:00:00+09:00" }
```
- `signed_url` = **Laravel `temporarySignedRoute`**(APP_KEY 서명 + 만료 7일 임베드) + DB `sign_token`(추측불가 핸들). 이 URL 자체가 인가 — board는 **그대로 바이어에게 전달만**(파싱·재서명 금지).
- **단일활성 불변식 (재발급 = 항상 성공, 409 없음)**: 재발급하면 ERP가 **선택 차량과 겹치는(공유 차량 1대 이상) 기존 `pending`/`viewed` 세션을 자동 `revoked`** 처리하고 새 세션 발급(한 차량이 두 미서명 계약에 안 묶임). 이미 `signed`된 세션은 **법적 증거물이라 보존**(revoke·삭제 안 됨)되지만 새 발급을 막지 않는다 — **가격 정정 후 재서명**(중고차 실무) 등을 위해 재발급은 항상 새 pending 세션을 만든다. ⇒ `409` 없음.

> ✅ **ERP측 구현 완료 (2026-07-10, dev f9e686d·이 커밋)** — 엔드포인트·서명 페이지(ERP 호스팅)·서명본(Certificate of Completion, 옵션 A 단일 PDF)·증거메일 전부 동작. **board측(§10-3)은 미착수** — board 세션에서 이 스펙대로 client·버튼 구현.

### 10-2. `GET /internal/board/signing-requests?salesman_email=&vehicle_ids=1,2` — 서명 상태 조회 (✅ ERP 구현됨)
board가 "발송됨/열람됨/서명완료"를 영업 화면에 표시할 때 — **그 묶음 차량 set 을 넘겨 폴링**한다.
- 쿼리: `salesman_email`(§2 IDOR) + `vehicle_ids`(그 묶음 차량, 콤마구분). 본인 차 아니면 403.
- 매칭: 그 set 의 현 세션(signed 우선, 없으면 active pending/viewed, revoked 제외). ERP 칩과 동일 규칙(`SignedContract::pickForSet`).
- 응답(200):
```json
{ "status": "signed",              // none | pending | viewed | signed
  "contract_no": "SC2607-01215",
  "vehicle_count": 2,
  "sent_at": "...", "viewed_at": "...", "signed_at": "..." }
```
  미발송이면 `{ "status": "none" }`.
- **⚠️ PII·서명본 파일·서명이미지 미포함**(상태 메타만). 서명본 열람은 ERP 내부에서만(canScopeVehicle).
- board 는 이 status 로 칩 색/문구 갱신: none=`✍요청` / pending·viewed=`⏳대기` / signed=`✓서명완료`(녹색). ERP 와 동일한 그림.
- HMAC = 읽기 GET canonical(§1, 빈 바디). 미구현/degrade 시 board 는 "전송함"만 노출(graceful).

### 10-3. board 측 작업 (board repo·board 세션 — 복사 금지)
1. `CarErpReadService`에 `requestSigningSession(vehicleIds, recipientEmail?)` 추가(POST HMAC, §1 canonical BODY 포함). 401/5xx/미설정 → "발급 불가" degrade.
2. board 판매계약서 화면에 **「전자서명 요청」** 버튼 → 위 호출 → 응답 `signed_url`을 **바이어에게 카톡/SNS/이메일로 전달**(board가 이미 가진 바이어 채널 사용). ERP는 전달을 대행하지 않음.
3. (선택) `GET`으로 상태 폴링해 "열람됨/서명완료" 뱃지 표시.
4. **board는 서명 페이지를 호스팅하지 않는다** — URL만 전달. 서명·서명본·증거메일은 전부 ERP.

### 10-4. 흡수 금지 (서명)
- board가 서명 페이지 호스팅·서명본 보관·CoC 생성(전부 ERP 완결).
- 서명 URL을 board가 재서명·변조·프록시(그대로 전달만).
- 계약서 바이트·바이어 PII를 board로 끌어오기(URL 전달만이라 애초에 불필요).

---

## 11. 요청·확인 신호 (카톡 대체) — `board_requests` (2026-08-07 jin 범위 확정)

> 상태: **ERP 구현 완료.** 2026-08-11 에 입금요청이 **계약금/매입잔금 2종 + 금액**으로 개정됐다.
> ERP 계획서 = `docs/design/board-erp-request-ack.md`. 결정 배경 = 그 문서 §1·§6.
> ⚠️ **board 변경은 board repo/세션에서 커밋**한다(복사 금지=drift). 본 절이 권위.

### 11-1. 무엇인가 — 카톡으로 하던 "해주세요 / 했습니다"

실무자가 카톡으로 주고받던 **"해주세요" / "했습니다"** 를 시스템 안으로 넣는다.

| 신호 | `type` | 단위 | 금액 | 뜻 | 닫히는 방법 |
|---|---|---|---|---|---|
| **계약금** | `purchase_deposit` | 차량 1대 | **필수** | "이 차 계약금 N원 보내주세요" | **ERP 자동** — 매입 탭 계약금 행 저장 시 소멸(2026-09-22) (+수동 확인도 가능, 아래 ⚠️) |
| **매입잔금** | `purchase_balance` | 차량 1대 | **필수** | "이 차 잔금 N원 보내주세요" | **ERP 자동** — 매입 미지급 0 이면 소멸 (+수동 확인도 가능) |
| **판매대금확인** | `sale_payment_confirm` | 바이어 1 + 차량 N대 | 없음 | "이 바이어 차 N대 대금 넣었으니 확인해주세요" | **ERP 에서 수동** — 차량별 체크(부분확인) |
| ~~입금요청~~ | `purchase_payment` | 차량 1대 | 없음 | **deprecated (2026-08-11)** | 자동 — 종전 규칙 그대로 |

> ⚠️ **`purchase_deposit` 을 "미지급 0" 으로 자동소멸시키지 말 것.** 미지급 0 = 잔금까지 다 준
> 상태다. 그때까지 계약금 신호가 살아 있으면 **"계약금 아직 안 보냈다"는 거짓 신호**가 차 인수
> 시점까지 화면에 남는다. 가드 = `BoardRequestAutoResolveTest::test_deposit_request_survives_full_payment`.
> ✅ **2026-09-22 (jin) — 계기는 「매입 탭 계약금 행」이다.** 계약금 행(`purchase_balance_payments.type='down'`, 금액>0)이
> 저장되면 일반·대표 계약금 신호가 함께 닫힌다(`TYPE_META['resolve_on_deposit']`, 진입점 `PurchaseBalancePayment::saved`).
> 계약금 행 자체가 「보냈다」는 기록이라 잔금 전에 닫혀도 거짓 신호가 아니다. 「입금 확인」은 탈출구로 남는다.
> board 쪽 변경 없음 — 닫힘은 종전 `markDone` 경로 그대로(폴링이 `done` 을 본다).
>
> ~~🔒 구 `purchase_payment` 는 계속 수신한다~~ → **2026-10-12 정정: 코드는 이미 422 `type_retired` 로 거부한다**
> (`BoardRequestController::store` :56-61, `TYPES` 화이트리스트 4종). board 신버전 배포 뒤 제거된 상태. 이 문단은 역사 기록.
>
> 🧩 **멱등키가 `(vehicle_id, type)` 이라 반드시 별개 type 이어야 한다.** 하나의 type 에 하위구분
> (`subtype`)을 얹는 설계는 작동하지 않는다 — 계약금이 열려 있으면 잔금 요청이 `already_open` 으로
> **조용히 버려져** 영업 화면엔 "이미 요청됨"만 뜨고 잔금 요청은 아무 데도 도착하지 않는다.
>
> 👤 **확인 주체 = `canConfirmFinance()`** — **super · admin · 업무관리자 · role∈{재무, 관리}**.
> "재무만"이 아니다(jin 2026-08-09 지적). 관리·업무관리자도 누를 수 있고, 그게 의도다.
> 요점은 **영업이 스스로 확인할 수 없다**는 것 — 통장을 본 사람과 요청한 사람이 갈려야 신호에 의미가 있다.

### 11-2. 💰 금액 — 싣되, 회계에는 쓰지 않는다 (2026-08-11 개정)

> 구 규칙("금액을 주고받지 않는다", jin 2026-08-07)은 **폐기**됐다. 신호에 금액이 없으니
> 받는 사람이 **얼마를 보내야 하는지 몰라** 결국 카톡으로 되물었다 — 신호가 일을 끝내지 못했다.
> jin 2026-08-11: *"얼마를 보내줘야 하는지 정해서 알려줘야 한다고 하더라고. 그게 계약금인지, 매입잔금인지 알아야 넣어 줄 수 있다고."*

- `POST /requests` body 에 **`amount_krw`**(정수, KRW). 계약금·잔금은 **필수** — 없으면 `422 amount_required`.
  `sale_payment_confirm` 에는 넣지 않는다(보내도 저장 안 함).
- 저장은 `board_requests.amount_krw` **한 컬럼**. **표시 전용**이다.
- 🚫 **회계 컬럼(`final_payments`·`purchase_balance_payments`·`vehicles.*`)에 간접적으로라도 쓰지 않는다** —
  §11-5 흡수 금지는 그대로 유효하다. 재무는 이 숫자를 **보고** 매입 탭에 직접 기입한다.
  자동 기입은 **은행 API 연동 이후**다(jin: *"자동 기입되는건 은행 API 연결된 이후가 되어도 되니까."*).
- ⚠️ **`GET /requests` 응답에도 반드시 실어 준다.** board 는 전송 성공 시 입력칸을 비우므로,
  응답에 금액이 없으면 **요청한 본인이 "얼마 요청했지?" 를 어디에서도 볼 수 없다**.
- 가드 = `BoardRequestApiTest::test_amount_never_touches_accounting` · `BoardRequestModelTest::test_table_carries_only_the_display_amount`.

### 11-3. 엔드포인트

prefix `/api/internal/board`, 미들웨어 = §1 `VerifyBoardReadHmac` + `throttle:board-read`.
인증·서명 canonical·replay 방지는 **§1 그대로**(POST 는 raw body 포함). 스코프는 **§2 그대로**(`salesman_email`).

#### `POST /requests` — 신호 보내기

```jsonc
{
  "salesman_email": "sales@example.com",   // 쿼리·서명 포함 (§2)
  "type": "purchase_deposit",
  "vehicle_ids": [12],
  "amount_krw": 3000000,  // purchase_deposit·purchase_balance 필수 / 그 외는 생략(보내도 버림)
  "buyer_id": 7,          // sale_payment_confirm 필수 / 매입 신호는 생략
  "note": "5/12 송금분",   // 선택, 200자
  "resend": true          // 선택 (2026-10-27) — 열린 요청 재전송(재촉). 매입 3종만. 판매대금확인은 무시
}
```

응답 `201`:
```jsonc
{
  "batch_id": "9f1c…",                     // sale_payment_confirm 만. 매입 신호는 **null**
  "created": ["18누0304", "19더49065"],
  "updated": ["19더49065"],                // created 의 **부분집합** — 금액만 갱신된 차량
  "resent": ["18누0304"],                  // created 의 **부분집합** — 재전송된 차량 (2026-10-27)
  "skipped": [
    { "vehicle_number": "21모1234", "reason": "already_open" },  // 내 차 → 차량번호로 돌려준다
    { "vehicle_number": "22모5678", "reason": "resend_limit" },  // 재전송 상한(5회) 초과 — 행 무변경·알림 없음
    { "vehicle_id": 9999,          "reason": "forbidden" }       // 남의 차 → **id 만**(차량번호를 알려주지 않는다)
  ]
}
```

- **멱등**: 같은 `(vehicle_id, type)` 에 `open` 이 있으면 새로 만들지 않는다. board 가 재전송해도
  중복 뱃지가 안 생긴다.
- 💡 **금액 정정 재전송 (2026-08-11)** — 열려 있는 요청에 **다른 금액**으로 다시 보내면 그 행의
  `amount_krw` 를 **제자리에서 갱신**하고 알림톡을 다시 보낸다(본문에 「금액 수정」 표기).
  300만을 350만으로 고쳤는데 옛 금액이 남으면 받는 사람이 틀린 돈을 보내기 때문이다.
  행을 새로 만들지 않으므로 멱등은 그대로다. 취소 후 재전송이라는 별도 절차가 필요 없다.
  - **같은 금액**이면 갱신하지 않는다 → 종전대로 `skipped(already_open)`. 오클릭에 카톡이 두 번 안 나간다.
  - 금액을 안 받는 type(`sale_payment_confirm`·구 `purchase_payment`)은 대상이 아니다.
  - 이미 `done` 인 요청은 대상이 아니다 — 재전송하면 **새 요청**이 열린다(종전 동작).
  - ⚠️ **갱신분은 `created` 에 담겨 돌아온다**(`updated` 는 그 **부분집합**). board 가 `created`·`skipped`
    만 읽어도 "N건 전송"이 맞게 뜨도록 한 것 — ERP 가 먼저 배포되므로 board 무변경으로도 동작한다.
    board 가 "N건 중 M건 금액 수정"을 보여주고 싶을 때만 `updated` 를 읽으면 된다.
- 🔁 **재전송 (2026-10-27, jin 승인 · board 세션 §14-2 와 짝)** — 영업이 확인 전 재촉할 길이 없어 생겼다. board 는 열린
  요청이 있는 차의 버튼을 「계약금 재전송 (N/limit)」 로 바꾸고 confirm 창(연타 방어는 이것뿐 — ERP 최소 간격 없음) 뒤
  **같은 POST 에 `resend: true`** 를 실어 보낸다. 받는 쪽 분기(단일 출처 `BoardRequest::resend()`):

  | 상태 | resend | 결과 |
  |---|---|---|
  | open 행 있음 · 금액 같음 | true | 행 그대로, `resent_count+1`·`last_resent_at`, 알림톡 「(재전송 N회)」, `created`+`resent` |
  | open 행 있음 · 금액 다름 | true | 금액 갱신 + 회차 +1, 알림톡 「(금액 수정 · 재전송 N회)」, `created`+`updated`+`resent` |
  | open 행 있음 · `resent_count ≥ 5` | true | **아무것도 안 바꾸고** `skipped(resend_limit)`, 알림톡 없음 |
  | open 행 없음(done·rejected 뒤, 또는 stale 칩) | true | 플래그 무시 → **새 요청**(종전 `created`) — 영업이 두 번 안 누르게 |
  | open 행 있음 · 금액 같음 | 없음/false | 종전대로 `skipped(already_open)` (구 board 호환) |
  | `sale_payment_confirm` | true | 플래그 무시(종전 경로). 422 아님 — 판매대금확인엔 회차 개념이 없다 |

  - 상한 = `BoardRequest::RESEND_LIMIT`(5) — **GET head 의 `resend_limit`** 로 실어 준다. board 는 라벨 분모로만 쓰고 판정은 ERP skipped 를 따른다(리터럴 금지, §8 #44).
  - 회차는 **트랜잭션 안에서** 올린다 — 알림톡은 fire-and-forget 이라 실패해도 회차는 소비된 것으로 본다(「금액 수정」과 같은 원칙).
  - ERP 쪽 부수 효과: task_alarm 의 「확인」을 다시 안 읽음으로(재촉이 벨에 보이게) · 감사로그 `board_request_resent`(new_value = 회차, 연동 경로라 행위자 없음) ·
    차량 패널 드로어 라인에 「재전송 N회 · 마지막 MM-DD HH:MM」 배지.
  - 알림톡 표기는 `#{요청내역}` 변수 안쪽이라 BizM 재승인 없음. 하이라이트 `#{구분}` 은 전부 재전송분일 때만 「계약금 재전송 N회」(19자 안).
  - 구 ERP 는 미선언 키를 버리므로(`$request->validate`) board 가 먼저 나가도 깨지지 않는다(already_open). 배포는 ERP 먼저 권장.
  - 행이 닫히고(done·rejected) 새 요청이 열리면 새 행이라 회차는 0 부터. 가드 = `BoardRequestApiTest` 재전송 7건 · `BoardRequestAlimtalkTest` · `BoardRequestAlarmTest`.
- **스코프 재인가**: `vehicle_ids` 는 §2 로 매칭된 영업 것만 통과. 남의 차량 id 는 `skipped(reason: forbidden)`.
  (전량 거부 대신 부분 성공 — 한 대 때문에 묶음 전체가 죽지 않게.)
- `sale_payment_confirm` 은 **모든 차량이 `buyer_id` 소속**이어야 한다. 아니면 `422 buyer_mismatch`(오배치 방지).
  🔒 **이 422 를 약화시키지 말 것** — board 의 화면 제약(바이어 블록 안에서만 체크)은 실수 방지일 뿐이고,
  `toggleReqVehicle(buyerId, vehicleId)` 는 공개 Livewire 액션이라 조작된 클라이언트는 섞인 묶음을 만들 수 있다.
  **바이어 혼합을 실제로 막는 건 서버의 이 422 하나뿐이다.**
- **매입 신호**(`purchase_deposit`·`purchase_balance`·구 `purchase_payment`)에 `vehicle_ids` 를 2개 이상
  보내면 **각각 별개 요청**으로 생성된다(단위가 1대라서). 응답 `batch_id` 가 `null` 인 이유이기도 하다 —
  돌려줄 묶음이 하나로 정해지지 않는다(행에는 각자 uuid 가 들어간다).
  ⇒ 매입 신호를 취소하려면 `GET /requests` 로 `batch_id` 를 먼저 조회한다.
- 금액 필수 type 에 `amount_krw` 가 없거나 0 이면 **`422 amount_required`** — 한 대도 만들지 않는다.
  조용히 null 로 넘기면 받는 사람이 금액을 못 봐 기능 자체가 무의미해진다.
- ✅ **`vehicle_id` 는 `/purchases`·`/sales` 응답에 있다**(2026-08-08 추가). `/sales` 는 `buyer_id` 도 준다 —
  바이어를 이름 문자열로 맞추면 동명이인·표기흔들림에서 위 422 로 튕긴다.
  ⚠️ 이 필드들을 지우면 **예외도 로그도 없이 board 버튼만 안 켜진다**(board 는 "전송 불가"로 비활성 처리).
  가드 = `BoardPortalApiTest::test_portal_exposes_ids_needed_for_board_requests`.

#### `GET /requests` — 상태 폴링 (칩 갱신)

`?salesman_email=…&status=open|all|done|rejected|cancelled&since=<ISO8601>` (기본 `status=open`)

- ⚠️ `status` 는 **라인 단위** 필터다(종전 동작) — `open` 이면 묶음 안의 open 라인만 남아 `partial`·`rejected` 가 보이지 않는다.
  **거절·확인 결과를 보려면 `status=all`**(또는 `rejected`)로 부른다. 묶음 단위 필터로 바꾸는 건 별건(2026-10-12 보류).
- `since=`(2026-10-12) = `updated_at >= since`(**포함** — 중복은 무해, 누락은 사고). `status` 와 독립. 없으면 전량(구 board 호환).
  파싱 실패는 `422 since_invalid`. 확인·거절·취소·금액 갱신이 전부 `updated_at` 을 움직인다.

```jsonc
{
  "count": 1,                                // 묶음 개수
  "requests": [{
    "batch_id": "9f1c…",
    "type": "sale_payment_confirm",
    "status": "partial",                   // open | partial | done | rejected | cancelled
    "buyer_name": "ABC TRADING",
    "amount_krw": null,                    // 매입 신호면 요청 금액, 판매대금확인이면 null
    "resent_count": 0,                     // 재전송 회차 (2026-10-27) — 매입 신호는 1대=1묶음이라 head = 그 줄
    "last_resent_at": null,                // 마지막 재전송 시각 (ISO8601 · 없으면 null)
    "resend_limit": 5,                     // 상한 — board 는 「계약금 재전송 (N/5)」 분모로만 쓴다
    "requested_at": "2026-08-07T10:00:00+09:00",
    "resolved_at": "2026-08-07T14:20:00+09:00",   // 확인·거절 공통 처리 시각 — 묶음은 가장 늦게 처리된 라인 (2026-10-12)
    "resolved_by": "재무담당",                     // 처리자 표시 이름(자동 해소면 null)
    "reject_reason": null,                        // 묶음 안 첫 거절 라인의 사유
    "vehicles": [
      { "vehicle_number": "18누0304", "status": "done", "amount_krw": null, "resent_count": 0, "last_resent_at": null, "confirmed_at": "2026-08-07T14:20:00+09:00",
        "resolved_at": "2026-08-07T14:20:00+09:00", "resolved_by": "재무담당", "reject_reason": null },
      { "vehicle_number": "22가1111", "status": "rejected", "amount_krw": null, "confirmed_at": null,
        "resolved_at": "2026-08-07T15:00:00+09:00", "resolved_by": "재무담당", "reject_reason": "바이어 입금 전이라 잔금 송금 불가" }
    ]
  }]
}
```

- `status` 집계 규칙(단일 출처 `BoardRequest::batchStatus`, board 는 재계산 없이 그대로 그린다):

  | live(= cancelled 제외) 라인 | 묶음 status |
  |---|---|
  | 없음 | `cancelled` |
  | 전부 `rejected` | `rejected` (2026-10-12) |
  | 전부 `done` | `done` |
  | done 도 rejected 도 0 | `open` |
  | 그 외(done·rejected·open 섞임) | `partial` |

- 🚫 **거절(`rejected`, jin 2026-10-12)** — ERP 사용자가 드로어에서 「거절」+사유(필수, 200자). 라인별(판매대금확인 N대도 차량별).
  권한 = 입금 확인과 같은 `canConfirmFinance`. 알림톡 없음(board 웹푸시). **`confirmed_at` 은 거절 라인에서 null** —
  구 board 가 그 키를 「확인됨」으로 읽기 때문에 처리 시각은 `resolved_at` 로 따로 준다. 거절 뒤 같은 차 재요청은 허용(멱등 가드는 open 만).
  감사로그 `board_request_rejected`(new_value = 사유).
- **마진·PII 없음**(§3 화이트리스트 유지). 차량번호·상태·시각 + **요청 금액**뿐.
- `amount_krw` 는 묶음·라인 **양쪽에** 실린다(매입 신호는 1대=1묶음이라 같은 값). board 는 어느 쪽을 읽어도 된다.

#### `POST /requests/{batch_id}/cancel` — 오클릭 취소 (선택 구현)

`open` 라인만 `cancelled`. 이미 `done` 인 라인은 남긴다(회신 기록 보존). 없으면 `409`.

### 11-4. board 측 작업 (board repo·board 세션 — 복사 금지)

1. `CarErpReadService` 에 `sendBoardRequest(type, vehicleIds, buyerId?, note?, amountKrw?)` + `fetchBoardRequests(status?)` 추가.
   HMAC 은 §1 canonical **바이트 단위 일치**(POST 는 body 포함).
2. **금액칸 + [계약금] [매입잔금] 2버튼** — 차량 1대 행에서. 칩도 type 별로 가른다
   (한 차에 「계약금 확인됨」 + 「잔금 요청중」이 동시에 성립한다).
   ⚠️ **금액 자동계산 금지**(잔금 = 매입가 − 계약금 자동채움 ❌) — 계약금은 board 가 알 수 없다.
3. **[판매대금확인] 버튼** — 바이어를 고르고 그 바이어 차량 N대를 **체크해서** 전송(선적요청 UI 와 같은 감각).
   ⚠️ 서로 다른 바이어의 차를 한 묶음에 담지 못하게 board 에서 먼저 막는다(ERP 도 `422` 로 이중 방어).
4. **상태 칩** — `GET /requests` 폴링. `partial` 이면 `3/5` 처럼 보여준다.
   ERP 값 **그대로** 표시(재계산·완료 coerce 금지 — §8 degrade 원칙 동일).
5. **degrade** — 401/5xx/미설정이면 "**전송 불가**" 표시. 성공한 척하지 말 것(영업이 보냈다고 착각하면 카톡보다 나쁘다).
6. **금액을 비운 채 전송하지 않는다** — ERP 가 `422 amount_required` 로 튕긴다(§11-2).
7. **금액 정정은 그냥 다시 보내면 된다** — 금액칸을 고쳐 같은 버튼을 누르면 ERP 가 제자리에서 갱신한다.
   무르기 버튼을 따로 만들 필요 없다(jin 2026-08-11).

### 11-5. 흡수 금지 (신호)

- 요청 금액(`amount_krw`)을 ERP 회계 컬럼(`final_payments`·`purchase_balance_payments`·`vehicles.*`)에
  **간접적으로라도 쓰기**. 표시 전용이다 — 재무가 보고 직접 기입한다(자동 기입은 은행 API 연동 이후).
- board 가 요청을 **스스로 done 처리**(확인은 ERP 쪽 사람의 행위다 — 요청자와 확인자가 갈리는 게 이 기능의 존재 이유).
- 신호를 `vehicles` 상태 컬럼에 적재(§9 와 동일 — 게이트 회귀).

---

## 12. 운항 상태 (🚢 운항중 / ⚓ 도착예정) — 2026-08-09 신설

> **ERP 차량목록에 먼저 만들고 같은 축을 board 에도 내보낸다.** 판정은 `Vehicle::scopeSailing` **단일 출처**.
> board 가 조건을 옮겨 적으면 "ERP 엔 운항중인데 board 엔 아님"이 생긴다(§8 #44 와 같은 형태).

### 12-1. 무엇인가 — 진행상태와 **직교하는 축**

`progress_status`(매입중~거래완료)의 **한 단계가 아니다.** 선적일(= 실제 출항일)과 도착예정일이 둘 다 있으면
배가 떴다고 보고, ETA 가 미래면 `운항중`, 지났으면 `도착예정`이다.

```
선적일 있음 + ETA 미래  →  운항중     (in_transit)
선적일 있음 + ETA 과거  →  도착예정   (arrived)
둘 중 하나라도 없음     →  null
```

- **진행상태를 가로지른다** — 실측(heymanerp 239대) 기준 운항중 97대가 `선적중·선적완료·통관중·거래완료`
  네 단계에 흩어져 있다. 그래서 진행상태 필터와 **동시에** 걸 수 있다.
- ⚠️ **「도착예정」은 ETA 가 지났다는 뜻이지 실제 입항 확인이 아니다.** board 화면 문구도 그렇게 쓸 것.
  실제 입항을 알려면 포워더 소스가 필요한데 2026-08-09 현재 ERP 에 없다.
- 🚫 **`progress_status` cascade 에 넣지 않았다** — 넣으면 정산 자동생성(거래완료 진입 감지)과
  재고 판정이 동시에 깨진다. board 도 이 값을 진행상태로 **승격시켜 쓰지 말 것**.

### 12-2. 응답 필드 (`GET /sales` · `GET /inventory`)

| 필드 | 값 | 용도 |
|---|---|---|
| `sailing` | `in_transit` \| `arrived` \| `null` | **기계용 키.** 필터 파라미터와 같은 값 — 분기·아이콘 매핑은 이걸로 |
| `sailing_status` | `운항중` \| `도착예정` \| `null` | **표시 라벨.** ERP 값 그대로(재명명 금지) |
| `vessel_name` | 선박명(VSL) \| `null` | 같은 배에 실린 차를 묶어 보여줄 때 |
| `shipping_date` | `YYYY-MM-DD` \| `null` | 출항일 |
| `eta_date` | `YYYY-MM-DD` \| `null` | 도착예정일 |

> `sailing` 과 `sailing_status` 는 **같은 판정의 두 표현**이다. 둘 중 하나만 보고 다른 하나를 만들어내지 말 것.
> 재고(`지급대기`·`일반`·`선적전`)는 출고 전이라 대개 `null` 이고, **`출고완료`(`shipped_out`) 탭에서 의미가 있다**
> — "나갔다"만으로는 배 위인지 도착했는지 모른다.

### 12-3. 필터 — `GET /sales?sailing=in_transit`

- 값은 **영문 키만**(`in_transit` | `arrived`). ⚠️ 라벨(한글)을 쿼리에 쓰지 말 것 —
  쿼리 문자열은 §1 HMAC **서명 대상**이라 인코딩이 한 바이트만 달라도 서명이 깨진다.
- 화이트리스트 밖 값은 **무시**(필터 없음)한다. 422 로 죽이지 않는다 — board 구버전 호환.
- `exclude_status` 와 **동시에** 걸린다(직교 축). 예: `sailing=in_transit&exclude_status=거래완료`
  = "배 위에 있는데 아직 B/L 안 나온 차".
- 서버에서 거르므로 트래픽이 실제로 준다(board 가 받아놓고 감추면 의미 없음 — §4 와 같은 원칙).

### 12-4. board 측 작업 (board repo·board 세션 — 복사 금지)

1. `CarErpReadService` 의 `sales()`/`inventory()` 응답 매핑에 위 5개 필드를 태운다.
   **없으면 `null` 로 두고 조용히 넘어갈 것**(ERP 배포 전이면 필드가 안 온다 — degrade).
2. **칩 표시** — 목록 행에 `sailing_status` 를 뱃지로. ERP 색과 맞추면 `운항중`=파랑 / `도착예정`=초록.
   분기는 `sailing`(영문 키)으로 하고 문구는 `sailing_status` 를 그대로 출력한다.
3. **필터** — 「운항중만 보기」 토글이면 `sailing=in_transit` 를 쿼리에 얹는다(서명에 포함).
4. **선박명 묶기** — `vessel_name` 으로 그룹핑하면 "이 배에 실린 내 차" 목록이 된다.
   ERP 차량목록도 선박명 컬럼·정렬을 같은 목적으로 추가했다.
5. ⚠️ **문구에 "도착"만 쓰지 말 것** — 반드시 「도착예정」. 영업이 바이어에게 "도착했다"고 전하면
   지연 시 그대로 클레임이 된다.

### 12-5. 흡수 금지 (운항)

- board 가 **선적일·ETA 로 자체 판정**(조건 복제 = drift). ERP 가 준 `sailing` 을 그대로 쓴다.
- `sailing` 을 `progress_status` 자리에 끼워 넣어 **한 축으로 합치기** — 두 축은 독립이다.
- 「도착예정」을 **입항 확정**으로 표시하거나, 그걸 근거로 정산·미수 판단을 하기.

---

## 13. 정산 월배치 미러 (2026-08-31 board 인계 — 영업 「내가 받은 돈」)

`GET /api/internal/board/payout-batches?salesman_email=` — §1 인증·§4 와 **같은 prefix·미들웨어**.

### 13-1. 왜 차량별 합계로는 안 되나

`settlement_payout_adjustments` 는 마이그 주석 그대로 **「개별 차량 정산은 무손상, 배치 총액에만 반영」**.
⇒ 환수(−)·특별지급(+)이 있던 달은 **차량별 `actual_payout` 을 정확히 합해도 통장 금액과 다르다.**
board 는 조정의 존재조차 모르므로 배치를 미러해야 숫자가 맞는다.

곁다리로 하나 더 해소된다 — `GET /settlements` 는 **상태 필터가 없어** `confirmed`(지급 전)까지 섞여 온다.
배치 미러는 「승인돼서 실제 나간 묶음」만 보므로 그 혼선이 원천 소멸. 🚫 **그렇다고 `/settlements` 를
고치지 말 것** — board 의 기존 폴백 화면이 그걸 쓰고 있다.

### 13-2. 응답

```json
{
  "count": 1,
  "data": [{
    "batch_id": 12,
    "kind": "month",                 // 2026-10-15 가산 — "month"=월정산 / "leaver"=퇴사 정산(그 한 사람의 즉시 정산, month=퇴사월). board 는 무시해도 된다
    "month": "2026-07",              // 귀속월 (ERP 화면 라벨과 같은 축)
    "status": "approved",
    "decided_at": "2026-08-10",      // 승인 확정일 ≈ 지급일
    "settlements": [{"vehicle_number": "11가1111", "actual_payout": 1000000, "margin_rate": 0.031, "paid_at": "2026-08-10"}],   // margin_rate = Settlement::margin_rate(2026-10-14 jin) · null = 분모 없음/내수
    "adjustments": [{"amount": -300000, "reason": "62두1461 5월 배치 환율오류 과지급 환수"}],
    "settlement_total": 1000000,
    "adjustment_total": -300000,
    "net_payout": 700000,            // ⭐ 이 사람이 이 배치로 실제 받은 금액 — ⚠️ 보류·추가는 반영하지 않는다(13-7)
    "holds":  [{"month": "2026-07", "amount_krw": 1800000, "status": "held", "note": "마이너스 처리 뒤 보류", "released_at": null}],   // 13-7
    "extras": [{"month": "2026-07", "amount_krw": -100000, "status": "queued", "note": "과지급 회수", "released_at": null}],
    "held_total": 1800000,
    "extra_total": -100000,
    "held_payout_part": 1800000,     // 보류 구성(13-7) — 지급 몫
    "held_extra_part": 0,            //              — 보류가 지급합계를 넘어 추가를 흡수한 몫
    "extra_outside_total": -100000,  // 보류에 흡수되지 않은 추가 — ➕ 뱃지는 이 값으로(0 이면 ➕ 없음)
    "finalized_at": null             // 월정산 최종 확정 도장(날짜) — null 이면 보류·추가가 아직 바뀔 수 있다
  }],
  "unbatched_paid": [{"vehicle_number": "44라4444", "actual_payout": 800000, "margin_rate": null, "paid_at": "2026-06-15"}]
}
```

### 13-3. 🚨 `unbatched_paid` 는 예외가 아니라 **본류**다

배치는 2026-07 에 생긴 개념이라 **그 전에 적재된 과거 정산은 전부 배치 밖**이다.
**2026-08-31 운영 실측**:

| 박스 | paid 총계 | 배치 밖 | 배치 안 | 월배치 |
|---|---|---|---|---|
| ssancarerp | 3,815 | **3,815 (100%)** | 0 | **0건** |
| heymanerp | 155 | **101 (65%)** | 54 | 2건 |

⇒ **그 달 수령액 = Σ `net_payout` + Σ `unbatched_paid`(그 달)** 이다.
`net_payout` 만 그리면 **ssancarerp 영업 화면은 통째로 빈다**.
원인은 「대표 직접 지급」이 아니라 **과거 데이터 적재**다(note = `과거적재 —` / `재생성 CK정산`).
🅿️ 이 비율은 시간이 지나며 배치 쪽으로 옮겨간다 — 하지만 **과거분은 영원히 배치 밖**이다.

### 13-4. 스코프 — 여기가 제일 중요

- `settlements[]`·`adjustments[]` 둘 다 **`salesman_id` = 해소된 영업 본인 것만.**
- 🚫 **`total_payout`·`settlement_count`(배치 전체 스냅샷)를 실어 보내지 말 것 — 전 영업 합계다.**
  세 합계(`settlement_total`·`adjustment_total`·`net_payout`)는 **본인 행만 재집계**한 값이다.
- 본인 행이 0인 배치는 **제외**(0원짜리가 뜨면 「왜 0원이지」가 된다).
- **`status='approved'` 만.** 배치 쪽 필터 **하나면 충분**하다 — `rejectBy()` 가 멤버의
  `payout_batch_id` 를 떼면서 정산을 `confirmed` 로 남기므로, 반려 배치에 `paid` 가 붙어 있을 수 없다.
- 승인 사다리(누가 서명했는지)·마진 raw 는 **미포함**(§3 그대로).

### 13-5. `adjustments[].reason` 은 **준다** (2026-08-31 car-erp 판단)

안 주면 board 에 「조정 −729,250」만 떠서 **설명 없이 깎인 것**으로 보인다 — 영업은 반드시 물어보게 되고
그 답이 결국 이 문장이다. 본인 조정·본인 차 얘기다.
🔒 대신 **입력 화면에 「해당 영업담당자에게 그대로 보입니다」를 띄운다**
(`settlement.batch.adjust_reason_visible`). 위험한 건 API 가 아니라 **쓰는 사람이 외부 노출을 모르는 것**
이다(SKILLS §8 #60). 새 자유 입력 칸을 밖으로 내보낼 땐 **입력 자리에 그 사실을 적을 것**.

### 13-7. ⏸ 지급보류 · ➕ 지급추가 미러 (jin 2026-11-09 결정 · ✅ ERP 구현 — `InternalPortalController::payoutBatches`, 가드 `BoardPayoutBatchApiTest::test_holds_*`·`test_batch_with_only_my_hold_rows_*`)

> 배경 = ERP 사내직원 월정산의 ⏸ 지급보류 / ➕ 지급추가(2026-11-06, `payout_holds`). jin «board 쪽에도 그 인원에 대해 지급보류나 지급추가된 달에 대해서는 그 내역이 나왔으면» · «erp 쪽에서 사라지면 당연히 board 쪽에서도 없어지는 것».
> board 쪽 경위 파일 = `meetings/handoff-carerp-settlement-batch-mirror.md`(이 절로 링크, 복사 ❌).

- **배치마다** 본인(`salesman_id`) 줄만, **`cancelled` 만 제외**(처리 끝난 `released_*` 줄도 포함 — ERP 사내직원관리 뱃지·카드와 같은 집계). ERP 에서 취소하면 다음 응답부터 빠진다 — **board 는 저장하지 않고 매번 비춘다.**
- `holds[]` / `extras[]` = `{month, amount_krw, status, note, released_at}`.
  - `amount_krw` — **hold 는 그 사람 지급합계와 같은 부호의 「크기」**(보통 +, 환수 달이면 −; `SettlementPayoutBatch::holdPayout` 부호 검사) / **extra 는 +/− 서명값**. 🔀 **board 는 저장값 부호 그대로 그린다**(jin 11-09 «그대로 미러» — ERP 사내직원관리 뱃지와 동일. hold 를 − 로 뒤집지 않는다).
  - `status` — `held`(보류 중) · `queued`(다음 월정산 추가 대기) · `released_batch`(다음 월정산에 반영됨) · `released_paid`(월정산 밖 지급 완료 / 최종 확정 때 닫힌 extra). 모르는 값은 원문 표시.
  - `note` — 사유. **보낸다**(jin 11-09 «보내자» — 입력자는 영업에게 보이는 것을 안다, 입력칸 안내 불필요). `month` = 항상 소속 배치의 `month`(board 는 안 그려도 된다).
  - `released_at` — 처리 날짜(`released_*` 일 때).
- `held_total` · `extra_total` = 위 줄들의 합(취소 제외). **board 뱃지는 이 값을 그대로 쓴다**(재합산 ❌).
- 🔀 **보류 구성(jin 2026-11-09 «보류 1,321만과 추가 300만이 따로 서면 중복으로 보인다 — 최종 금액 하나만, 구성은 그 안에»)** — 보류 한도가 「지급합계 + 추가」라 보류가 지급합계를 **넘은 만큼은 추가를 흡수**한 것이다(이용빈: 지급 10,216,156 + 추가 3,000,000 = 보류 13,216,156). 단일 출처 `SettlementPayoutBatch::holdCompositionFor`.
  - `held_payout_part` + `held_extra_part` = `held_total`. `extra_outside_total` = `extra_total` − `held_extra_part`.
  - **board 표시 규칙** = ⏸ 뱃지 하나(`held_total`) + `held_extra_part ≠ 0` 이면 툴팁/보조문 「지급 X + 추가 Y」. **➕ 뱃지는 `extra_outside_total` 이 0 이 아닐 때만** 그 값으로(`extra_total` ❌ — 이용빈처럼 전액 흡수면 ➕ 가 안 뜬다). ERP 월정산 카드·사내직원관리 뱃지도 같은 규칙.
- `adjustments[].kind`(manual·carryover·loss·incentive·deposit·held_release·extra_release — `string(16)` 컬럼이라 더 생길 수 있다, 모르는 값은 reason 만) · `adjustments[].source_months[]`(held_release/extra_release 만 — 그 줄이 반영한 원본 보류·추가의 귀속월, 여러 달이 한 줄로 합쳐질 수 있어 배열). board 는 받아도 **안 그린다**(jin «뱃지만») — 실어 보내는 건 무방.
- `finalized_at` — 월정산 최종 확정 날짜(없으면 null).
- 🚫 **ERP 는 「실제 송금액」을 계산해 주지 않고 `net_payout` 도 바꾸지 않는다**(jin (가)). §13 응답엔 급여 줄이 없어 board 가 `net_payout − held_total + extra_total` 을 계산하면 ERP 카드와 어긋난다 — board 는 계산하지 않는다(board 11-09 확인).
- 「본인 행 없는 배치 제외」(13-4)에 **보류·추가도 본인 행으로 친다** — 정산 0건이고 보류만 있는 달도 배치가 남는다.
- 흐름 주의(board): 보류가 `released_batch` 되면 M월 배치 `holds[]` 에 그대로 남고 M+1월 배치 `adjustments[]`(kind=held_release) 에 + 로 **두 번 보이는 게 정상**(시점이 다른 돈). 상계하지 않는다.
- 운영 실측(2026-11-09): ssancarerp #9(2026-10) 에 hold 2(손세훈 −9,830,583 · 이용빈 +13,216,156) · extra 1(이용빈 +3,000,000 released_paid). heymanerp 0.

### 13-6. 구현 함정

- ⚠️ **차량 soft delete → `belongsTo` 가 null** → 급여 명세에 「번호 없는 줄」이 생긴다. `withTrashed()` 로 번호를 살린다.
- ⚠️ `actual_payout` 은 vehicle·finalPayments·receivableHistories·**salesman** 을 타고 계산된다.
  한 사람이 수백 건일 수 있으므로 **넷 다 eager load**. 🚫 컬럼 제한(`salesman:id,name`) 금지 —
  사내직원 tier 판정이 `per_unit_tier_enabled` 를 읽어 **정산액이 통째로 틀어진다**(예외·경고 0).
- 가드 = `tests/Feature/BoardPayoutBatchApiTest` — **응답 본문 문자열**로 전체 스냅샷 누출을 검사한다
  (매핑 배열만 보는 테스트는 새어도 통과한다). 조정이 운영에 1건뿐이라 **fixture 를 직접** 만든다.

## 14. 송금인(바이어 고객) Name·ID — `vehicles.remitter_*` (2026-11 주말 기획, jin 10-28 결정 · ✅ 2026-10-29 구현, dev — 마이그 `2026_10_29_000001_add_remitter_to_vehicles`, `InternalPortalController::remitter`, 가드 `BoardPortalApiTest::test_remitter_endpoint_*` 3 · `VehicleRemitterSearchTest` 2 · `PurchaseSyncReceiverTest::test_remitter_*` 4)

> 정본 기획 = board `meetings/plan-2026-11-weekend-freight-passport.md` ② 「✅ 결정값」·「분담」. board 는 **이 절의 키 이름을 그대로** 쓴다.
> 배경: 바이어 밑의 실제 손님(송금증에 찍히는 사람)이 차마다 달라 **차량 단위**로 기록한다(바이어 `passport_id`·컨사이니 `id_value` 와 다른 사람). ERP 에서는 **차량관리 검색 「송금증이름」** 으로 찾는 용도뿐이다.
> 🚫 **서류는 ERP 무관** — Travel Services Invoice 는 board 전용 문서(jin 이 양식을 board 에 직접 준다). ERP 통관 SET 양식·매핑·`BOARD_ALLOWED_TYPES` 는 **손대지 않는다**(§6 403 그대로).

### 14-1. 저장 (ERP)

| 컬럼 | 타입 | 비고 |
|---|---|---|
| `vehicles.remitter_name` | string(100) nullable | **평문**(검색용) · `AUDITED_COLUMNS` |
| `vehicles.remitter_id` | text nullable | 여권/ID 번호 · **`$casts` `'encrypted'`**(`purchase_seller_account` 와 같은 관행) · `AuditLog::MASKED_COLUMNS` · `AUDITED_COLUMNS` |

- 화면 = 차량 편집 **기본정보 탭, 영업담당자 옆** 2칸(라벨 「송금인 이름 / 송금인 ID (board 기록)」). 판매 탭 ❌ — 매입예정 단계에 오는 값이라 바이어가 없을 때도 들어온다. `config/column_labels.php` 에 두 컬럼 추가.
- 검색 = `Vehicle::scopeSearchAny` 에 `->orWhere('remitter_name', 'like', …)` 한 줄(누적검색도 같은 scope). 🚨 **ID 는 암호화라 LIKE 불가 — 검색은 이름만.** 가이드·챗봇 카드에 그렇게 적는다.
- 🚫 §3 응답 화이트리스트에 넣지 않는다(읽기 API 로 안 내려준다). board 가 자기 DB 에 보관하는 값이다.

### 14-2. `POST /vehicles/{id}/remitter` — 전용 전송 (won 뒤, ERP 차량이 있을 때)

prefix `/api/internal/board`, 미들웨어·서명·replay = §1 그대로(POST raw body 포함), 스코프 = §2(`salesman_email` 본인 차만 — 남의 차·없는 차 = §2 와 같은 코드).

```jsonc
{
  "salesman_email": "sales@example.com",
  "remitter_name": "JOHN DOE",     // 필수, 100자, trim
  "remitter_id":   "AB1234567"     // 선택, 64자 — 빈 문자열이면 **비우지 않고 무시**(지우기는 ERP 화면에서)
}
```

- **덮어쓰기 + 감사**(jin) — purchase-sync 동봉과 규칙이 **다르다**(14-3). 값이 같으면 no-op(감사 0, `AuditLog::isRealChange`).
- 응답 `200 { "vehicle_id": 12, "updated": ["remitter_name","remitter_id"], "had_previous": true }` — `updated` 는 실제로 바뀐 칸만. `had_previous` = 덮어쓰기 전에 값이 있었나(board 가 「덮어썼다」를 표시할 때).
- 422 = 이름 없음·길이 초과. 차량 soft delete 는 §2 코드. **구현 메모(10-29)**: 남의 차·없는 차·지운 차 = **403**(선적요청 묶음과 같은 코드, 존재 여부 비노출) · `salesman_email` 은 body(query 폴백) · 같은 값은 대입 자체를 안 해서 encrypted 재암호화로 생기는 가짜 dirty 를 막는다.
- 감사 `AuditLog` = `AUDITED_COLUMNS` 훅 그대로(행위자 = 세션 없는 경로라 `user_id` NULL + `note` 에 board·`salesman_email`, §8 #56 과 같은 처리).

### 14-3. purchase-sync 동봉 (won 전에 적은 경우) — `purchase-sync-receiver.md` 「송금인 Name·ID 동봉」

`contract_version` 상향 없음(모르는 필드 무시). **빈 칸만** 채운다(그 컨트롤러의 fill-if-empty 규칙, 있으면 `fields_skipped.remitter_name='already_set'`). ⇒ **두 경로의 규칙이 다르다**: 전용 엔드포인트 = 덮어쓰기 / 동봉 = 빈 칸만. 기획서에 명시(board Q2-12: won 전엔 드로어 전송 버튼 비활성 + 「구매확정 시 함께 전송」 안내).

### 14-4. board 측 작업 (board repo·board 세션 — 복사 금지)

OCR(MRZ, 후보 제시만 · 자동 기입 ❌) · 이미지 폐기 · Name·ID 보관(여권번호 encrypted) · 묶음/바이어 같은 차에 복사 체크 · Travel Services Invoice 생성. 전부 board 정본 기획서.

### 14-5. 흡수 금지

- 🚫 ERP 가 OCR 하지 않는다. 🚫 Travel 시트를 ERP 서류 탭·`BOARD_ALLOWED_TYPES` 에 넣지 않는다. 🚫 `remitter_id` 를 읽기 API·포털 응답에 싣지 않는다. 🚫 바이어 `passport_id` 와 동기화하지 않는다(다른 사람일 수 있다).

## 15. 클레임 미러 — board → ERP (2026-11-11 jin · ✅ 구현 dev, 마이그 `2026_11_11_000002_create_vehicle_claims_table`, `BoardClaimController`, 가드 `BoardClaimMirrorTest` 6)

> 기획 정본 = `docs/design/claim-management.md §10`. 보내는 쪽 = board SKILLS §12/§14-30(복사 금지).

- `POST /api/internal/board/claims` — 인증 = 이 문서 §1 HMAC(본문 서명, nonce). board 결재선 최종 승인 뒤 클레임 담당자가 [ERP 로 보내기] 를 누를 때만(자동 전송 ❌).
- 본문: `board_claim_id`(필수, 멱등 키) · `revision`(필수, ≥1) · `vehicle_id` · `buyer_id` · `buyer_name` · `vehicle_number` · `vin` · **`confirmed_amount`**(필수, 확정 금액 하나 — board 가 어느 칸을 확정액으로 쓸지 정한다) · `currency`(USD/JPY/EUR/GBP/CNY/KRW) · `compensation_type`(`refund` 송금 | `credit` 차감 | null — 담당자가 안 고름) · `result`(`accepted` | `declined`) · `result_reason` · `approved_at` · `approved_by_name` · `handler_name` · `salesman_email` · `buyer_claim_count`(board 가 센 그 바이어 누적) · `board_url`.
- 규칙: **기각(`declined`)은 금액과 무관하게 0 으로 저장**(jin «0원은 기각»). 바이어 = 본문 `buyer_id` → 없으면 그 차의 바이어 → 둘 다 없으면 **422** `{status:'rejected', message:'ERP 에서 이 차의 바이어를 먼저 정해 주세요…'}`(저장 ❌).
- 멱등: 같은 `board_claim_id` — `revision` 이 더 크면 갱신(200 `updated`), 같으면 그대로(200 `unchanged`), 더 작으면 **409** `stale`. 새 건 = **201** `created`. 응답 `{erp_claim_id, status}`.
- ERP 저장 = `vehicle_claims` · 바이어 드로어 **「클레임」 탭**(횟수 · 인정/기각 · 통화별 인정 금액 합 · 목록). 🚫 적립금·미수·정산 무관(기록만). 감사 `board_claim_received`.
- 🔒 (2026-11-24 jin) ERP 판매탭 「클레임 사용」으로 **이미 쓴 클레임**은 더 큰 `revision` 이 와도 바꾸지 않는다 — **409** `used`(같은 회차 재전송은 그대로 `unchanged`). board 도 ERP 로 보낸 클레임의 재결재를 잠근다(board 몫). 여러 건 한 번에 = §20.

## 16. 보관위치 읽기·쓰기 — 탁송 배차 (2026-11-12 board 기획 `meetings/plan-transport-2026-11.md §11`, jin «착수» · ✅ 구현 dev — `InternalPortalController::stockLocation`·`stockLocationShow`, 가드 `BoardPortalApiTest::test_stock_location_*` 2 · `PurchaseSyncReceiverTest::test_stock_location_*` 2 · `BoardRequestAlimtalkTest::test_request_note_*` 1)

> 보내는 쪽(board 탁송 탭)은 board 정본 §11 — 여기는 **받는 쪽**만. board 는 이 경로가 없어도 돌게 만들고(탭에 「ERP 연동 대기」), 배포되면 붙인다 — 배포 순서 제약 없음.

### 16-1. `POST /vehicles/{id}/stock-location` — 쓰기(덮어쓰기)

prefix `/api/internal/board`, 인증·서명·replay = §1, 스코프 = §2(`salesman_email` 본인 차만 — 남의 차·없는 차·지운 차 = **403**, 존재 비노출).

```jsonc
{ "salesman_email": "sales@example.com", "stock_location": "야드", "stock_location_note": "B동 앞" }
```
- `stock_location` 필수 — 값은 **`Vehicle::stockLocations()`**(회사별 3종: 공통 홈플·화물·야드 / karaba 쇼링·항입고·야드) 밖이면 **422**. 목록은 16-3 응답 `options` 로 받아 버튼을 그린다(상수 복사 금지 — §8 #45).
- `stock_location_note` 선택(≤200) — **키가 오면 그 값**(빈 문자열 = 비움), **안 오면 그대로**.
- **덮어쓰기 + 감사**(board 가 ERP 현재값을 보여 주고 확인창 뒤에만 보낸다 — purchase-sync 동봉 16-2 는 빈 칸만. §14 와 같은 구조). 같은 값은 감사 0.
- 응답 `200 { vehicle_id, stock_location, stock_location_note, previous: { stock_location, note }, updated: [...] }` — `updated` 는 실제로 바뀐 칸만.
- 감사 = `AUDITED_COLUMNS`(`stock_location` 10-23 부터 · `stock_location_note` 11-12 추가), 행위자 = `salesman_email` 의 User(§8 #56). 재고관리 화면 저장과 같은 훅이라 두 경로의 기록이 한 줄에 섞여 보인다(감사로그 라벨 「보관위치」·「보관위치 비고」).

### 16-2. purchase-sync 동봉 — `purchase-sync-receiver.md` 「보관위치 동봉」(ERP 차량이 아직 없는 차, 빈 칸만, 목록 밖 값은 그 칸만 건너뜀)

### 16-3. `GET /vehicles/{id}/stock-location?salesman_email=` — 읽기(탁송 탭 열 때 ERP 현재값)

응답 `200 { vehicle_id, stock_location, stock_location_note, updated_at, updated_by_name, options: ["홈플","화물","야드"] }`
- `updated_at`(ISO8601)·`updated_by_name` = 감사 행(보관위치·비고)의 **마지막 것** — 11-12 이전에 적힌 값이나 세션 없는 경로는 null 일 수 있다. 스코프·코드 = 16-1 과 같다(403).

### 16-4. board 요청 `note` → 알림톡 `#{요청내역}` 한 줄 (§11 ④)

`POST /requests` 의 `note`(≤200)가 있으면 `erp_board_request` 본문의 차량 줄 아래 **한 줄**(개행은 공백으로, 200자)로 실린다. 템플릿 고정문 불변·변수 내용만이라 **BizM 재승인 없음**(board 확인). board 는 매입잔금 요청에 「배차: 업체 · 기사전화(가운데 마스킹) · 배차일시」를 싣는다 — 🚫 전화번호 원문을 note 에 넣지 않는다(카톡 본문·alimtalk_logs 에 그대로 남는다).

### 16-5. 흡수 금지
- 🚫 ERP 가 배차(업체·기사·일시)를 저장하지 않는다 — 그건 board 탁송 탭. ERP 는 보관위치·비고(기존 칸)와 알림톡 한 줄뿐.
- 🚫 보관위치 목록을 board 에 복사하지 않는다(16-3 `options`).

## 17. 매입 락 해제 요청 — board → ERP 승인큐 (jin 2026-11-19 · ✅ 구현 dev — `PurchaseLockRequestController`, `BoardPurchaseLockAllowance`, 마이그 `2026_11_19_000001_make_approval_requester_nullable`, 가드 `BoardPurchaseLockRequestTest` 11 · `AlarmCenterApprovalSectionTest` 6)

락 걸린 바이어는 board 에서 구매확정이 막힌다. 예전엔 ERP 저장 때 관리자가 사유를 적고 등록했는데 board 가 매입 입구가 되며 그 길이 없어졌다.
⇒ board 가 「이 바이어로 **N대 더 등록**」을 요청 → ERP 승인큐에서 관리 이상이 승인(줄여서 승인 가능)·거절 → 승인된 대수만큼 board 구매확정 통과.
설계·결정 근거 = `docs/design/board-purchase-lock-approval.md`. 인증·스코프는 §2 그대로(읽기 HMAC + `salesman_email` 매핑, super `scope=all`).

**규칙 (jin 확정)**
- 판단은 대수뿐 — 🚫 **금액을 받지 않는다**(차값·판매가·통화·환율·첨부). 보내도 저장하지 않는다. 금액은 승인 전후로 자유롭게 바뀐다.
- **단순 카운트**: 그 바이어로 **새 차량이 ERP 에 등록될 때**(purchase-sync 201) 1대 차감. 락이 걸렸는지는 안 따진다. 재전송(200)·바이어 미정·바이어 없는 건은 차감 없음.
- 승인 후 **7일**(`BoardPurchaseLockAllowance::VALID_DAYS`) — 남은 대수는 소멸. 대수가 남아 있어도 추가 요청 가능, 승인되면 **더해진다**(승인 건마다 자기 7일, 먼저 만료되는 것부터 차감).
- 그 바이어에 승인 대기 건이 있으면 새 요청은 안 받는다(409).
- 승인 = 관리 이상 전원 중 먼저 본 사람. **요청을 누른 사람**(`requested_by_email`)과 명의 영업 본인은 그 건을 결정할 수 없다.
- 구매확정 되돌림·차 삭제 후 재등록 = 대수 복구 없음(재등록은 한 번 더 차감). 대수가 0 인데 차가 들어와도 **sync 는 거부하지 않는다**(돈이 나간 뒤다) — 감사 `board_purchase_lock_overshoot`.

### 17-1. `POST /purchase-lock-requests` — 요청
body: `salesman_email`(등록 영업) · `buyer_id` · `requested_count`(1~999) · `reason`(5~500자) · `requested_by_name`(≤50) · `requested_by_email`(실제 누른 사람의 로그인 이메일) · `purchase_listing_id`?(정수) · `vehicle_number`? · `vehicle_label`?

| 응답 | 뜻 |
|---|---|
| `201 { id, status:"pending", requested_count }` | 접수 |
| `409 { error:"already_pending", request:{…17-2 latest} }` | 그 바이어에 대기 건이 있다 |
| `409 { error:"not_locked" }` | 지금 그 바이어는 락이 아니다(요청 불필요) |
| `404` | 그 영업의 바이어가 아니다(남의 것·없는 것 구분 안 함) |
| `422` | 검증 실패 |

### 17-1b. `POST /purchase-lock-requests/{id}/cancel` — 대기 중인 요청 거두기 (jin 11-19 «3대를 30대로 잘못하면 그쪽에서도 취소»)
body: `salesman_email` · `cancelled_by_name`?(≤50). 범위 = 요청과 같다(그 영업의 바이어, super 전체).

| 응답 | 뜻 |
|---|---|
| `200 { id, status:"cancelled" }` | 거뒀다 — 승인큐·벨에서 사라지고, 바로 다시 요청할 수 있다 |
| `409 { error:"already_decided", request:{…latest} }` | 이미 승인·거절됐다(승인된 대수는 못 거둔다) |
| `404` | 없는 건이거나 그 영업의 바이어 건이 아니다 |

### 17-2. `GET /purchase-lock-requests?buyer_id=&salesman_email=` — 한 바이어(구매확정 직전 재조회)
`200 { buyer_id, allowance: { remaining, approved_count, expires_at } | null, latest: { id, status, requested_count, approved_count, used_count, reason, decision_note, requested_by_name, requested_at, decided_at, decided_by_name, expires_at } | null }`
- `allowance` = 살아 있는 승인들의 합. `expires_at` = 가장 먼저 만료되는 시각. 남은 게 없으면 `null`. **board 판정 = `allowance.remaining >= 1` 하나.**
- `latest.status` ∈ `pending` · `approved`(쓸 수 있음) · `rejected` · `exhausted`(다 씀) · `expired`(7일 지남) · `cancelled`(board 에서 거둠).

### 17-3. `GET /purchase-lock-requests?salesman_email=&since=` — 결정된 건 목록(종·웹푸시)
`buyer_id` 없이 부르면 목록. `since`(ISO8601, 기본 7일 전) 이후 승인·거절된 건, 그 영업의 바이어 범위, 최대 100. 행 = 17-2 `latest` + `buyer_id` · `buyer_name`.

### 17-4. `GET /buyers` — `purchase_lock_allowance: { remaining, expires_at } | null` 추가
`purchase_locked` 는 **원판정 그대로**다(승인이 있어도 true). board 는 「locked 이고 `purchase_lock_allowance.remaining >= 1` 이면 통과」로 읽는다.

### 17-5. purchase-sync — 선택 필드 `purchase_listing_id`, 응답 `purchase_lock`
권위 = `purchase-sync-receiver.md` 「매입 락 해제 승인 차감」. 새 차량 응답(201)에 `purchase_lock: { consumed, remaining }`.

### 17-6. ERP 화면
- 승인큐(`erp/approvals`): 종류 「매입 락 해제 (board)」. 결정 창 = 바이어·요청 대수·요청한 차·영업/누른 사람·사유 + **지금** 계산한 바이어 미수(진행 대수·미수·미수율/락 기준) + 「승인할 대수」 칸(1~요청 대수).
- 알림 벨: 위쪽 「승인 대기」 고정 구역 — 승인큐 전체 종류, `actionable()` + pending(사이드바 뱃지와 같은 집합). [확인] 없음, 결정돼야 사라진다. 알림톡은 없다.

### 17-7. 흡수 금지
- 🚫 금액·바이어 재무 숫자를 요청에 싣지 않는다 — 승인 화면의 미수는 ERP 가 그때 계산한다.
- 🚫 「살아 있는 승인」 조건을 board 에 옮겨 적지 않는다 — `allowance` 만 본다(7일·합산·차감 순서는 ERP 가 바꿀 수 있다).
- 🚫 purchase-sync 수신부가 락을 새로 검사하지 않는다(종전과 같다).

## 18. 일반재고 인원당 상한 2억 — 재고매입 사전 조회 (jin 2026-11-20 · ✅ 구현 dev — `GeneralStockCapController`, `GeneralStockCap`, 가드 `GeneralStockCapTest` 7)

board 가 「재고매입(바이어 미정)」을 체크할 때 미리 묻는다. 실제 차단은 purchase-sync 수신이 한다(`purchase-sync-receiver.md` 「일반재고 인원당 상한 2억」) — 여기는 같은 판정을 미리 보여 주는 읽기 전용 창구다.

### 18-1. `GET /api/internal/board/general-stock-cap`

서명·헤더는 §1 과 같다(읽기 HMAC).

| 파라미터 | 필수 | 뜻 |
|---|---|---|
| `salesman_email` | ✅ | 누른 사람(로그인 이메일) |
| `car_erp_salesman_id` | | 차량 담당자를 명시할 때(대리 등록). purchase-sync 와 같은 우선순위 — 있으면 이쪽이 이긴다 |
| `incoming` | | 이번 차 매입가(원, 정수). purchase-sync 로 보낼 `purchase_price_krw`(없으면 `final_price`)와 **같은 값**. 생략하면 0 |

응답 200:

```json
{ "applies": true, "blocked": false, "salesman_id": 12, "salesman_name": "김영업",
  "cap": 200000000, "used": 150000000, "count": 3, "incoming": 40000000, "remaining": 50000000 }
```

- `used`·`count` = 그 담당자의 일반재고(매입 완납 · 출고 전 · 바이어 미정 · 판매가 없음) 매입가 합·대수. 지급 전 차는 안 들어간다.
- `blocked` = `used + incoming > cap`. `incoming` 을 안 보내면 0 으로 계산한다 — 이미 `used` 가 `cap` 을 넘은 담당자는 그래도 `blocked=true` 다(2026-11-20 board 실측으로 정정: 「늘 false」가 아니다).
- `applies=false` = 담당자를 못 찾음(한도 미적용, `salesman_id` null). 수신도 그대로 통과시킨다.
- 422 = 파라미터 형식 오류 · 401 = 서명 실패.

### 18-2. board 가 할 일 (제안 — board 화면은 board 가 정한다)

- 「재고매입」 체크 시(또는 매입가 입력 뒤) 조회 → `blocked=true` 면 체크·구매확정을 막고 `used`/`cap`/`remaining` 을 보여 준다.
- 구매확정 전송 뒤 409 `general_stock_cap_exceeded` 가 오면 같은 안내(자동 재시도 금지).
- 바이어를 지정하거나 판매가를 넣어 보내는 차는 조회·차단 대상이 아니다.

### 18-3. 같이 바뀐 것 — `/inventory` 의 `general`·`pre_ship` 뜻 (2026-11-20)

- `category=general` = 바이어 미정 **그리고** 판매가 없음 / `category=pre_ship` = 바이어 지정 **또는** 판매가 있음.
- 구 기준은 판매가만 봤다 — 바이어만 지정하고 판매가를 안 넣은 차가 `general` 에서 `pre_ship` 으로 옮겨 간다(실측 ssancarerp 14대 · heymanerp 7대). 응답 형식은 그대로다.

## 19. 재고매입 차에 바이어 + 판매 금액 지정 — board → ERP (jin 2026-11-24 · ✅ 구현 dev — `BoardAssignBuyerController`, 가드 `BoardAssignBuyerTest` 5)

재고매입(바이어 미정)으로 ERP 에 넘어간 차에, 나중에 board 가 바이어와 판매 금액을 정해 보낸다. ERP 에선 **일반재고 → 선적전 재고**로 옮겨 간다.
purchase-sync 재전송(`fillEmptyFields`)으로 `buyer_id` 를 채우는 길엔 락 검사가 없어서(`purchase-sync-receiver.md` 「재고매입」) 그 길을 넓히지 않고 **전용 경로**를 낸다. 락은 ERP 가 직접 판정한다.

**jin 결정 (2026-11-24, board 세션에서 확인 · 이 세션에서 초안 승인)**
- 바이어와 판매 금액을 **함께** 보낸다. 판매일은 **받은 날**로 찍힌다(신규 purchase-sync 와 같은 판단 — board 에 판매일 개념이 없다. 정확한 날짜가 필요하면 ERP 에서 고친다. 채권 유예 기산점이 이 날이다).
- 매입 등록 락은 **구매확정과 똑같이** — 락 걸린 바이어는 §17 승인 대수가 남아 있을 때만 통과하고 1대 차감.

### 19-1. `POST /vehicles/{id}/assign-buyer`

prefix `/api/internal/board`, 인증·서명·replay = §1, 스코프 = §2(`salesman_email` = **등록 영업**, 그 영업의 차만 — 남의 차·없는 차·지운 차 = **403**, 존재 비노출). `scope=all` 은 보지 않는다(쓰기).

```jsonc
{
  "salesman_email": "sales@example.com",        // 필수 — 등록 영업(차의 담당자)
  "buyer_id": 12,                               // 필수 — 그 영업의 활성 바이어(/buyers 목록)
  "consignee_id": 34,                           // 선택 — 그 바이어의 활성 컨사이니
  "sale_price": 9000,                           // 필수 > 0 — 판매통화 금액
  "sale_currency": "USD",                       // 필수 — USD·JPY·EUR·GBP·CNY·KRW
  "sale_exchange_rate": 1400,                   // 외화면 필수 > 0 · KRW 면 무시(1 로 고정)
  "transport_fee": 1500,                        // 선택 — 운임비(판매통화). 0·생략 = 안 바꿈
  "transport_fee_usd": 1500,                    // 선택 — USD 메모
  "usd_exchange_rate": 1400,                    // 선택 — USD 메모 환율
  "board_listing_id": 501,                      // 선택 — 승인 대수 차감 기록에 남는 board 차 id
  "requested_by_email": "manager@example.com"   // 선택 — 실제 누른 사람(감사 행위자). 없으면 salesman_email
}
```

**응답**

| 응답 | 뜻 |
|---|---|
| `200 { vehicle_id, buyer_id, consignee_id, sale_date, updated:[…], purchase_lock:{ locked, consumed, remaining } }` | 반영됨. `updated` = 실제로 바뀐 ERP 칸(`buyer_undecided` 포함). `purchase_lock.locked` = 지정 직전 판정, `consumed`/`remaining` = 승인 대수 차감 결과 |
| `422 { error:"already_has_buyer" }` | ERP 에 이미 바이어가 있다 — 바꾸기는 ERP 화면에서 |
| `422 { error:"purchase_locked", purchase_lock:{ locked:true, consumed:false, remaining:0 } }` | 락 걸린 바이어인데 남은 승인 대수가 없다 → §17 로 요청 |
| `422 { error:"purchase_cancelled" }` | 매입취소된 차 |
| `422 { error:"settlement_locked" }` · `422 { error:"ledger_closed" }` | 정산이 확정·지급됐거나 2차 마감된 차(안전장치 — 재고 차엔 보통 없다) |
| `422 { error:"invalid_buyer" }` | 그 영업의 활성 바이어가 아니다 |
| `422 { error:"invalid_consignee" }` | 그 바이어의 활성 컨사이니가 아니다 |
| `422 { error:"missing_exchange_rate" }` | 외화인데 환율이 없다 |
| `422 { message, errors }` | 형식 검증 실패(Laravel 기본 — 판매가 0·통화 목록 밖 등) |
| `403` | 남의 차·없는 차·지운 차 |

board 는 `error` 값을 사람 말로 바꿔 보여 준다(원문도 같이). 같은 차를 다시 보내면 두 번째는 `already_has_buyer` 다(멱등 — 두 번 반영되지 않는다).

### 19-2. ERP 가 하는 일
- 바이어·컨사이니·판매가·통화·환율·판매일(오늘)·운임비 3칸을 넣는다. `buyer_undecided` 는 `Vehicle::saving` 이 내린다.
- 진행상태가 **판매중**이 되고, 재고 분류가 `general` → `pre_ship` 으로 바뀐다(§18-3 — 바이어 지정 또는 판매가 있음). 매입대금을 아직 안 치른 차(지급대기)도 똑같이 받는다(ERP 화면에서 바이어를 넣을 때와 같다).
- 락 판정 = `PurchaseRegistrationGate::forBuyer`(지정 직전, 그 바이어의 게이지). 통과하면 `BoardPurchaseLockAllowance::consume` — **락이 아니어도 살아 있는 승인이 있으면 1대 쓴다**(§17 「단순 카운트」, 구매확정과 같다).
- 감사 = 칸별 변경 행(행위자 = `requested_by_email` 의 User, 없으면 `salesman_email` 의 User) + 출처 행 `board_buyer_assigned`(「재고매입 차 바이어 지정 (board)」, 구역 = 판매·입금) + 차감 행 `board_purchase_lock_used`.
- 판매가 수정 알림(TaskAlarm)은 울리지 않는다 — 처음 기입이라서(판매가가 있던 차만 대상).

### 19-3. 흡수 금지
- 🚫 purchase-sync 재전송에 `buyer_id` 를 싣지 않는다(그 길엔 락이 없다 — `purchase-sync-receiver.md`).
- 🚫 락·승인 대수 판정을 board 에 옮겨 적지 않는다 — board 는 `/buyers` 의 `purchase_locked` · `purchase_lock_allowance` 로 **미리 보여 주기만** 하고, 최종 판정은 이 응답이다.
- 🚫 이미 바이어가 있는 차의 바이어 교체는 이 경로로 하지 않는다(ERP 화면 — 교체 때도 락이 걸린다).

**배포 순서**: ERP 먼저(3사) → board 화면. ERP 미배포 상태에서 부르면 404 다.

## 20. 클레임 묶음 — 같은 바이어 N건을 한 번에 board → ERP (jin 2026-11-24 · ✅ 구현 dev — `BoardClaimController::bundle`, 마이그 `2026_11_24_000001_add_board_bundle_id_to_vehicle_claims`, 가드 `BoardClaimMirrorTest` 9)

> 결재는 board 에서 지금처럼 **건당**. ERP 로 보낼 때만 같은 바이어의 승인 건을 골라 묶는다. 묶음 단위 = **바이어**(판매 영업이 달라도 섞어도 된다 — jin «영업이 퇴사해도 바이어는 남는다»). 단건 규칙 = §15.

- `POST /api/internal/board/claims/bundle` — 인증 = §1 HMAC(본문 서명). board 가 `?salesman_email=`(누른 담당자)을 붙여도 된다(ERP 는 이 엔드포인트에서 범위 검사에 안 쓴다).
- 본문: `board_bundle_id`(필수, 문자열 ≤ 40자, board 가 정한 값 그대로 저장 — 대소문자 구분) · `buyer_id`(필수) · `currency`(필수) · `total`(필수, 항목 확정 금액 합 — 기각은 0) · `requested_by_email`(누른 담당자, 감사 기록용) · `items`(필수, 1~200건, 각 항목 = §15 단건 본문 그대로. 항목 `salesman_email` = 그 차의 판매 영업).
- **전부 받거나 전부 거절**(한 트랜잭션). 거절 사유:
  - **422** `rejected` — ERP 에 없는 바이어 · 같은 `board_claim_id` 두 번 · 항목 바이어(항목 `buyer_id` → 없으면 묶음 `buyer_id` → 그 차 바이어)가 묶음 바이어와 다름 · 항목 통화가 묶음 통화와 다름 · `total` ≠ 항목 합(0.005 초과). 항목 문제면 `board_claim_id` 를 같이 준다.
  - **409** `other_bundle` — 그 클레임이 이미 **다른** 묶음에 있다(옮기지 않는다).
  - **409** `bundle_mismatch` — 같은 `board_bundle_id` 로 이미 받은 묶음과 항목 구성이 다르다.
  - **409** `stale` · `used` — 항목 하나라도 §15 규칙에 걸림(더 옛 회차 · 이미 판매탭에서 쓴 클레임의 새 회차).
  - 응답 = `{board_bundle_id, status:'rejected', message, (board_claim_id)}` — board 는 `message` 를 그대로 보여 준다.
- 성공 = **201**(새로 만든 항목이 있을 때) / **200**. `{board_bundle_id, status:'accepted', items:[{board_claim_id, erp_claim_id, status}]}` — 항목 `status`:
  - `created` 새 건 · `updated` 더 큰 회차로 갱신 · `linked` 단건(§15)으로 먼저 받은 같은 회차 → 묶음에 연결만 · `unchanged` 같은 묶음 재전송(멱등).
- ERP 저장 = 행마다 `vehicle_claims.board_bundle_id`. **묶음 표·합계는 저장하지 않는다**(합계는 화면이 행을 더한다 — 1건이 재결재돼도 어긋나지 않는다). 묶음 안 1건의 다음 회차는 §15 단건으로 보내면 묶음에 남는다.
- 바이어 드로어 「클레임」 탭 = 묶음은 머리 줄 하나(「묶음 N대」 · 결재일 범위 · 묶음 id · 통화 합계), 누르면 차량별 줄. 묶음 없는 건은 종전대로 한 줄. 판매탭 「클레임 사용」은 행 단위라 그대로.
- 감사 = 항목마다 `board_claim_received`(새 값 끝에 묶음 id · 연결은 `linked <묶음 id>`).

**배포 순서**: ERP 먼저(3사, 마이그 1) → board. ERP 미배포 상태에서 부르면 404 다.

## 21. 바이어 전체 기준 거래·미수 요약 — 클레임 담당자 창 (jin 2026-11-27 · ✅ 구현 dev — `InternalPortalController::buyerSummary`, 가드 `BoardPortalApiTest::test_buyer_summary_is_buyer_wide_and_opens_only_with_a_claim_context`)

> 배경: 클레임 담당자를 ERP 에서 관리(본인 팀만)로 좁히면 다른 영업이 판 차의 클레임을 볼 때 그 바이어의 구매 대수·미수·입금률을 볼 곳이 없다. 영업 명의 응답은 「그 영업이 판 차」만 주므로 신용도(§ `/buyers/{id}/credit`)처럼 **바이어 id 로**(전 영업) 모은다.

`GET /api/internal/board/buyers/{id}/summary?salesman_email=…&vehicle_id=…` — 인증 §1 HMAC. `salesman_email` = 스코프 아님(접근 기록용).

🚪 **문 (jin «클레임이 있는 바이어만»)** — 금액이 영업 구분 없이 나가는 첫 응답이라 아무 바이어나 열지 않는다. 아래 중 하나일 때만 200:
1. `vehicle_id` 가 **이 바이어에게 판 차**(`buyer_id` 일치 · 판매가 > 0) — 클레임이 걸린 그 차. 새 클레임 접수 때는 이 길.
2. ERP 에 이 바이어의 클레임 기록(`vehicle_claims`)이 이미 있다 — `vehicle_id` 없이도 열린다.

둘 다 아니면 **403** `{"error":"claim_context_required"}`. 없는·지운 바이어 = 404. (board 클레임은 최종 승인 뒤 [ERP 로 보내기] 때에야 ERP 에 오므로(§15) 2번만으로는 새 클레임을 못 본다 — 그래서 1번을 같이 둔다. **board 는 접수 때 `vehicle_id` 를 꼭 붙인다.**)

```jsonc
{"data": {
  "buyer_id": 7,
  "vehicle_count": 15,                // 그 바이어에게 판 전체 대수(전 영업, 판매가 > 0, 지운 차 제외)
  "vehicle_count_12m": 6,             // 판매일이 최근 12개월
  "first_sale_date": "2024-03-11",    // 없으면 null
  "by_currency": [{"currency":"USD","vehicle_count":10,"sale_total":123000,"unpaid":12000,"paid_ratio":0.902}],   // 대수 많은 통화부터
  "unpaid_total_krw": 21500000,       // 환율 있는 차만 합(원화 미수 캐시), 과입금은 0 으로
  "paid_ratio": 0.91,                 // 1 − 집계 미수율(환율 없는 외화 차 제외). 판정 불가면 null
  "unpaid_vehicle_count": 3,          // 완납이 아닌 차(환율 없는 차 포함)
  "fx_missing_count": 1,              // 환율 미입력(완납 판정 불가)
  "vehicle": {"vehicle_id":55,"currency":"USD","sale_total":12000,"unpaid":0,"unpaid_ratio":0.0,"fully_paid":true,
              "margin_rate":0.035,"total_margin_krw":1234000}   // 1번 길로 열렸을 때만, 아니면 null · 마진 두 키는 2026-12-02 추가
}}
```
- 값은 전부 ERP 기존 값 그대로다 — `sale_total` = 총판매가(`sale_total_amount`) · `unpaid` = `sale_unpaid_amount`(통화 그대로, `by_currency` 에서는 차마다 0 아래로 안 내려간다 — 한 차의 과입금이 다른 차 미수를 깎지 않게) · `unpaid_ratio`·`fully_paid` = §3 `/receivables`·`/shippable` 과 같은 뜻 · `paid_ratio`(전체) = `Vehicle::aggregateUnpaidRatioPct`. 🚫 board 는 다시 계산·분류하지 않는다.
- 💰 **마진은 클레임이 걸린 그 차 한 대만**(jin 2026-12-02 «마진율에 대한 금액도») — `vehicle.margin_rate`(비율, /settlements 와 같은 accessor) · `vehicle.total_margin_krw`(원화 정수, 그 차 정산 행의 총마진 — karaba 는 영업이익). 정산 행이 없거나 내수면 둘 다 null. 다시 계산한 값이 아니다(board 가 마진율 × 판매가로 만들면 정산환율이 달라 어긋난다). 🚫 영업에게 보이는 응답(/settlements · /payout-batches)에는 금액을 넣지 않는다 — 금액이 나가는 곳은 이 한 칸뿐이고, board 는 클레임 담당자·결재자 창에만 쓴다.
- 🚫 연락처·주소·정산·차량 목록 없음(바이어 전체 합계에는 마진이 없다). 접근 기록 1행 `board_buyer_summary_read`(old = `salesman_email`, new = `vehicle:{id}` 또는 `claim-on-file`).
- board 사용 조건 = 클레임 담당자 창(과 jin 이 정하면 결재 화면)만, 영업 화면 ❌, 접수·[ERP 다시 불러오기] 때 1회 읽어 클레임 행에 스냅샷.

