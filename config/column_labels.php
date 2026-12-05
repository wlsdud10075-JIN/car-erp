<?php

/**
 * 회의확장씬 보강 (2026-05-23) — 새회의.txt #1 / 사용자 지적.
 *
 * 사용자 노출 컬럼 → 한글 라벨 매핑 사전.
 * - audit_logs UI: column_name 한글 표시
 * - validation 메시지: attribute 라벨 한글화 (lang/ko/validation.php 의 attributes 키)
 * - exception 메시지 등에서 라벨 필요한 곳도 활용 가능
 *
 * 운영 화면에 노출되는 핵심 컬럼만 매핑. 시스템 internal(timestamps, FK id 등)은 영문 그대로.
 *
 * 사용법:
 *   $label = config('column_labels.vehicles.sale_price'); // "판매가"
 *   $label = column_label('Vehicle', 'sale_price');       // helper (별도 정의 시)
 */

return [

    // ─── vehicles ───────────────────────────────────────────────────────
    'vehicles' => [
        // 매입취소 마감 감사로그가 쓰는 논리키(실제 컬럼 아님).
        'cancel_shortfall_krw' => '매입취소 손실액',
        'vehicle_number' => '차량번호',
        'warehouse_out_date' => '출고일',
        'brand' => '브랜드',
        'model_type' => '차종',
        'year' => '연식',
        'cc' => '배기량',
        'kg' => '중량',
        'sales_channel' => '판매 채널',
        'currency' => '통화',
        'exchange_rate' => '환율',
        'progress_status_cache' => '진행상태',
        'is_deregistered' => '말소완료',

        // 매입
        'purchase_date' => '매입일',
        'purchase_seller' => '매입처',
        'purchase_seller_bank' => '매입처 은행',
        'purchase_seller_account' => '매입처 계좌',
        'purchase_seller_holder' => '매입처 예금주',
        'purchase_bank_memo' => '매입 계좌 메모',
        // 탭별 메모 5칸 (2026-08-11) — 감사 대상이라 한글 라벨 필수. 없으면 감사로그에 영문 컬럼명이
        // 그대로 노출된다(SKILLS §8 #41 — jin 이 같은 지적을 4번 했다).
        'memo_purchase' => '매입 탭 메모',
        'memo_sale' => '판매 탭 메모',
        'memo_clearance' => '수출 탭 통관 메모',
        'memo_shipping' => '선적 탭 메모',
        'memo_bl' => 'B/L 탭 메모',
        'purchase_remittance_memo' => '송금 메모',
        'purchase_price' => '매입가',
        'selling_fee' => '매도비',
        'purchase_registration_type' => '매입등록',
        'purchase_evidence_subtype' => '증빙유형',
        'is_dealer_purchase' => '매매상',
        'is_unsecured_down' => '무담보로 지급한 계약금',
        'buyer_undecided' => '바이어 미정 매입',
        'has_mortgage' => '저당 설정 표시',
        'is_deposit_purchase' => '보증금으로 매입',
        'nice_reg_owner_name' => '소유자',
        'nice_reg_owner_rrn' => '주민(법인)등록번호',
        'nice_raw' => 'NICE 조회 원본',
        'payout_hold' => '지급보류·추가금',
        'finalized_at' => '월정산 최종 확정 시각',
        'nice_spec_control_no' => '제원관리번호',
        'nice_spec_form_name' => '형식',
        'nice_spec_max_power' => '최대출력',
        'nice_spec_cylinders' => '기통수',
        'nice_inspection_start' => '검사 시작일',
        'nice_inspection_end' => '검사 종료일',

        // 비용 9개
        'cost_deregistration' => '말소비',
        'cost_license' => '면허비',
        'cost_towing' => '탁송비',
        'cost_carry' => '캐리비',
        'cost_shoring' => '쇼링비',
        'cost_insurance' => '보험료',
        'cost_transfer' => '이전비',
        'cost_parking' => '주차료',
        'cost_extra1' => '기타비1',
        'cost_extra2' => '기타비2',
        'cost_inspection' => '점검비',
        'cost_performance' => '성능비',
        'cost_repair' => '정비비용',
        'cost_advertising' => '광고비용',
        'parts_amount' => '부품',
        'purchase_vat_amount' => '매입세액',
        'deregistration_document' => '말소신청서',

        // 판매
        'sale_date' => '판매일',
        'buyer_id' => '바이어',
        'consignee_id' => '컨사이니',
        'sale_price' => '판매가',
        'tax_dc' => 'TAX D/C(세금 할인)',
        'commission' => '커미션',
        'auto_loading' => '하역비 외',
        'transport_fee' => '운임비',
        'transport_fee_usd' => '운임비(USD, 기록용)',
        'usd_exchange_rate' => 'USD 환율(board 매입 메모)',
        'sale_other_costs' => '기타 판매비용',

        // 입금
        'deposit_down_payment' => '계약금 입금',
        'interim_payment' => '중도금',
        'advance_payment1' => '선수금1',
        'advance_payment2' => '송금 수수료',   // 2026-05-28 — 구 '선수금2' → 송금 수수료(fee) 재용도화
        'savings_used' => '적립금 사용',

        // 수출통관
        'export_buyer_id' => '통관 바이어',
        'export_consignee_id' => '통관 컨사이니',
        'forwarding_company_id' => '포워딩사',
        'export_declaration_amount' => '면장금액',
        'shipping_date' => '선적일',
        'export_route' => '수출 정보 묶음',   // 2026-11-18 일괄 기입 감사줄 — 반입지·포워딩사·선적항·선적방법·인코텀즈·도착항·컨사이니를 한 단어로 접은 것
        'arrival_date' => '도착일자',
        // 2026-07-31 — 감사로그에 쌓이는데 매핑이 없어 영문으로 노출되던 것들.
        'eta_date' => '도착 예정일(ETA)',
        'c_no' => '컨테이너 번호',
        'savings_earned' => '적립금 적립액',
        'misc_loss' => '잡손실(과입금 정리)',
        'company_income' => '회사이익(과입금 전환)',
        'purchase_fee_holder' => '매도비 예금주',
        'purchase_fee_bank' => '매도비 은행',
        'purchase_fee_account' => '매도비 계좌번호',
        // 이벤트가 column_name 자리에 테이블명을 넣는 경우(purchase_payment_after_paid).
        'purchase_balance_payments' => '매입 잔금',
        'shipping_method' => '운송 방식',
        'port_of_loading' => '선적항',
        'discharge_port_id' => '도착 항구',
        'incoterms' => '인코텀즈',
        'export_declaration_document' => '수출신고서',
        'is_export_cleared' => '통관 체크',

        // 선적 / B/L
        'bl_buyer_id' => 'B/L 바이어',
        'bl_consignee_id' => 'B/L 컨사이니',
        'bl_number' => 'B/L번호',
        'container_no' => '컨테이너 No',
        'container_number' => '컨테이너 번호',   // 실제 컬럼명 — 위 container_no 는 옛 키
        'export_declaration_number' => '수출신고번호',
        'bl_loading_location' => '반입지',
        'bl_vsl' => 'VSL',
        'vessel_name' => '선박명(VSL)',
        'bl_document' => 'B/L 문서',
        'checkbill_document' => '체크빌',
        'bl_issue_date' => 'B/L발행일',

        // 서류 발송 (우체국 EMS · DHL) — 캐시 컬럼이지만 감사로그에 그대로 찍힌다.
        //   원본은 vehicle_shipments 행이고, 금액·번호 변경은 이 컬럼명으로 기록된다(SKILLS §8 #41).
        'ems_tracking_no_cache' => 'EMS 등기번호',
        // 2026-11-04 — 발송 줄 단위 감사(차량에 단다)
        'shipment_row' => '서류 발송 줄',
        'shipment_carrier' => '발송 구분',
        'shipment_tracking_no' => '발송 번호',
        'shipment_sent_date' => '발송일',
        'shipment_note' => '발송 비고',
        'shipment_fee' => '발송 금액',
        'dhl_tracking_no_cache' => 'DHL 운송장번호',
        'ems_fee_total_cache' => '우편요금(EMS)',
        'dhl_fee_total_cache' => '청구금액(DHL)',
        'shipping_fee_total_cache' => '발송비(EMS·DHL)',
        'shipping_sent_date_cache' => '발송 접수일',

        // DHL (레거시 — 입력칸은 2026-08-31 제거, 과거 기록 표시용으로 라벨은 남긴다)
        'dhl_recipient_name' => 'DHL 수취인',
        'dhl_sender_name' => 'DHL 발송인',
        'dhl_weight' => 'DHL 중량',
        'dhl_size' => 'DHL 크기',
        'dhl_request' => 'DHL 발송 신청',

        // 담당
        'salesman_id' => '영업담당자',
        'receivable_manager_id' => '채권 담당자',
        'progress_status_rule_version' => '진행상태 규칙 버전',
        // 감사 로그용 논리 라벨(실제 vehicles 컬럼 아님) — 관리자가 영문 없이 읽게.
        'unpaid_override_stage' => '미수 우회 단계',
        'unlock_reason' => '잠금해제 사유',
        'purchase_from' => '구입처',
        'deregistration_notice_phone' => '국내 딜러 알림톡 번호',
        'remitter_name' => '송금인 이름',   // 2026-11 ② — board 기록(차량 단위)
        'remitter_id' => '송금인 ID',   // 2026-11 ④ — board OCR 동봉이 쓰는 첫 칸, AUDITED 등재
        'bank_remittance' => '은행 서류',   // 2026-11-24 — 서류탭 은행 기록 × (감사 bank_remittance_removed, 지운 기록 = 이전 값)
        'deal_type' => '거래 유형 (DP/FD)',   // 2026-11-01 B2B 파트너스 — 거래별 뱃지
        'cancel_status' => '매입취소 상태',
        'stock_location' => '보관위치',
        'kind' => '구분(차량 · 품목)',
        'item_name' => '품목명',
        'hold_vehicle_id' => '홀딩 묶인 차량',
        'stock_location_note' => '보관위치 비고',   // 2026-11-12 탁송 배차 — board 전용 엔드포인트가 덮어쓰는 칸
        'memo' => '메모',
        'deregistration_date' => '말소일',
        'cancel_loss_settled_at' => '취소 손실 반영일',
        'settlement_id' => '정산 번호',
    ],

    // ─── final_payments / purchase_balance_payments ─────────────────────
    'final_payments' => [
        'amount' => '금액',
        'exchange_rate' => '입금 시점 환율',
        'amount_krw' => 'KRW 환산',
        'payment_date' => '입금일',
        'note' => '비고',
        'type' => '구분',
        'confirmed_at' => '재무 확정 시각',
        'confirmed_by_user_id' => '재무 확정자',
        'finance_note' => '재무 메모',
        'transfer_id' => '차량 간 이체',
        'payment_row' => '판매 입금 줄',
        'proof_path' => '전시문(송금증)',
    ],

    // 2026-11-03 — 채권관리 회수 줄(현금·상계·기타·손실). 종전엔 감사 기록 자체가 없었다.
    'receivable_histories' => [
        'history_row' => '채권 회수 줄',
        'method' => '회수 방식',
        'amount' => '금액',
        'exchange_rate' => '환율',
        'collected_at' => '회수일',
        'note' => '비고',
    ],

    'purchase_balance_payments' => [
        'amount' => '금액',
        'payment_date' => '지급일',
        'note' => '비고',
        'type' => '구분',
        'confirmed_at' => '재무 확정 시각',
        'finance_note' => '재무 메모',
        'payment_row' => '매입 지급 줄',
        'proof_path' => '이체확인증',
        'confirmed_by_user_id' => '재무 확정자',
    ],

    // ─── settlements ────────────────────────────────────────────────────
    'settlements' => [
        'settlement_type' => '정산 방식',
        'settlement_ratio' => '정산 비율',
        'per_unit_amount' => '건당 금액',
        'other_deduction' => '기타 공제',
        'attributed_month' => '정산 귀속월',   // 2026-10-06 드로어 「귀속월 한 칸 이동」이 감사로그에 남긴다
        'settlement_status' => '정산 상태',
        'secondary_status' => '2차 정산 상태',
        'gate_override_reason' => '게이트 예외 사유',
        'exchange_difference_krw' => '환차익',
        'exchange_rate_at_close' => '2차 정산 환율',
        'confirmed_at' => '확정 시각',
        'paid_at' => '지급 시각',
        'secondary_closed_at' => '2차 마감 시각',
        'salesman_id' => '영업담당자',
        'note' => '비고',
    ],

    // ─── buyers / consignees ────────────────────────────────────────────
    'salesmen' => [
        'name' => '영업담당자명',
        'type' => '정산 분류',
        'per_unit_tier_enabled' => '차등 정산(tier) 적용',
        // 2026-09-16 신설분이 라벨 없이 영문으로 찍히고 있었다(§8 #41) — 2026-09-20 보충.
        'payout_excluded' => '지급 대상 제외',
        'deposit_krw' => '예치금(프리랜서)',
        'base_salary_krw' => '기본급(사내직원)',
        'is_active' => '활성 상태',
        'phone' => '전화번호',
        'email' => '이메일',
        'initials' => '이니셜',
        'employee_no' => '사원번호(급여대장)',   // 2026-10-14 급여대장 업로드 매칭 키
        'left_at' => '퇴사일',   // 2026-10-15 퇴사자 정산
        'memo' => '메모',
        'pension_split_enabled' => '퇴직연금 1/12 분리',
    ],

    // 2026-10-14 — 계좌별 통장 잔액(업무 대시보드 「+ 계좌 추가」·「숨김」)
    'cash_accounts' => [
        'cash_account' => '계좌 등록',
        'cash_account_active' => '계좌 표시(활성)',
        'is_foreign' => '외화 계좌 표시',
        'cash_balance_krw' => '계좌 잔액(원화)',
        'cash_balance_usd' => '계좌 잔액(달러)',
        'cash_balance_eur' => '계좌 잔액(유로)',
        'bank' => '은행',
        'account_no' => '계좌번호',
        'label' => '구분',
        'is_active' => '활성 상태',
        'balances' => '계좌 잔액(적재)',
    ],

    'vehicle_claims' => [
        'confirmed_amount' => '클레임 확정 금액',   // 2026-11-11 — board 클레임 미러(감사 board_claim_received)
        'claim_used' => '클레임 사용',   // 2026-11-20 — 판매탭 「클레임 사용」 합계(감사 claim_used)
    ],

    'buyers' => [
        'name' => '바이어명',
        'country_id' => '국가',
        'salesman_id' => '영업담당자',
        'contact_name' => '담당자명',
        'contact_email' => '이메일',
        'contact_phone' => '전화번호',
        'address' => '주소',
        'buyer_summary' => '거래·미수 요약',   // 2026-11-27 — board 클레임 담당자 창으로 나간 바이어 전체 요약(감사 board_buyer_summary_read)
        'credit_score' => '신용도 점수',   // 2026-11-11 — board 클레임 보고서로 나간 신용도(감사 board_buyer_credit_read 의 column_name)
        'memo' => '메모',
        'is_active' => '활성 상태',
        'is_inherited' => '승계받은 바이어',
        // 내수(국내 판매) 지정 — 그 바이어로 파는 모든 차의 정산 공식을 바꾼다 (jin 2026-09-08).
        'is_domestic' => '내수 바이어',
        'unsecured_limit_krw' => '무담보 한도',
        // 바이어별 락 필요입금률 (jin 2026-08-21) — super 전용 값이라 감사로그가 유일한 견제다.
        'lock_shipping_entry_pct' => '수출 진입 락 (%)',
        'lock_purchase_registration_pct' => '매입 등록 락 (%)',
        'unsecured_limit_enabled' => '무담보 한도 기능',
        'inherited_from_salesman_id' => '승계 전 담당자',
        'inherited_at' => '승계일',
        'settlement_ratio_pct' => '정산 방식(5:5·7:3)',
    ],

    'consignees' => [
        'name' => '컨사이니명',
        'country_id' => '국가',
        'id_type' => 'ID 종류',
        'id_value' => 'ID 번호',
        'contact_name' => '담당자명',
        'contact_email' => '이메일',
        'contact_phone' => '전화번호',
        'address' => '주소',
        'memo' => '메모',
    ],

    // ─── savings_statuses ───────────────────────────────────────────────
    'savings_statuses' => [
        'currency' => '통화',
        'transaction_type' => '거래 유형',
        'savings' => '적립금 변동액',
        'balance' => '잔액',
        'note' => '메모',
        'created_by' => '처리자',
        // 💳 거래 기록 행의 컬럼 키(SavingsStatus::booted) — 감사 화면 「컬럼」 드롭다운에 종류별로 뜬다(2026-10-16).
        'savings_earned' => '적립금 적립',
        'savings_used' => '적립금 사용',
        'savings_refund' => '적립금 환불(복원)',
        'savings_cancelled' => '적립금 거래 취소',
        'savings_adjustment' => '적립금 조정',
    ],

    // ─── users ──────────────────────────────────────────────────────────
    'users' => [
        'is_viewer' => '뷰어(읽기 전용)',
        'name' => '이름',
        'email' => '이메일',
        'permission' => '권한',
        'role' => '역할',
        'manager_user_id' => '담당 관리자',
        'type' => '유형',
        'is_active' => '활성 상태',
    ],

    // ─── board_requests (board 요청·확인 신호) ──────────────────────────
    'board_requests' => [
        'status' => '요청 상태',
        'reject_reason' => '거절 사유',    // 2026-10-12 거절 씬 — 감사로그 board_request_rejected 가 쓴다
        'resent_count' => '재전송 횟수',   // 2026-10-27 재전송 — 감사로그 board_request_resent 가 쓴다
        'last_resent_at' => '마지막 재전송',
        'amount_krw' => '요청 금액',
        'note' => '요청 메모',
    ],

    // ─── approval_requests ──────────────────────────────────────────────
    'approval_requests' => [
        'action_type' => '액션 유형',
        'status' => '승인 상태',
        'reason' => '사유',
        'decision_note' => '결정 사유',
        'requested_at' => '요청 시각',
        'decided_at' => '결정 시각',
    ],

    // ─── cash_snapshots (통장 마감잔액 — 자금현황 입력 이력, 2026-07-31) ──────
    'cash_snapshots' => [
        'snapshot_date' => '기준일',
        'balance_krw' => '통장 잔액(원화)',
        'balance_usd' => '통장 잔액(달러)',
        'balance_eur' => '통장 잔액(유로)',
        'inventory_krw' => '재고(선적 전)',
        'receivable_krw' => '미수',
        'payable_krw' => '매입 미지급',
        'advance_krw' => '가수금(갚을 돈)',
        'auction_deposit_krw' => '경매 보증금',
        'advance_payment_krw' => '선수금(선적 전 수령)',
        'unsold_inventory_krw' => '미판매 재고',
        'fx_usd' => '적용 환율(달러)',
        'fx_eur' => '적용 환율(유로)',
        'entered_by' => '입력자',
    ],

    // ─── advance_receipts (가수금 — 갚아야 할 돈 / 대표 자산) ──────────────
    // 청산가치를 억 단위로 흔드는 원장이라 생성·삭제·성격변경·상환을 전부 감사한다 (jin 2026-08-12).
    'advance_receipts' => [
        'received_date' => '입금일',
        'company_name' => '상호명',
        'person_name' => '담당자',
        'amount' => '금액',
        'nature' => '성격',
        'note' => '비고',
        'repaid_at' => '상환일',
        'repaid_by' => '상환 처리자',
    ],

    // ─── auction_deposits (경매 보증금) ──────────────────────────────────
    'auction_deposits' => [
        'deposited_date' => '예치일',
        'auction_house' => '경매장',
        'amount' => '금액',
        'note' => '비고',
    ],

    // ─── buyer_cash_receipts (바이어 현금 입금) ──────────────────────────
    'buyer_cash_receipts' => [
        'received_date' => '수령일',
        'currency' => '통화',
        'amount' => '금액',
        'note' => '비고',
    ],

    // ─── settings (기능 설정) ────────────────────────────────────────────
    'settings' => [
        'value' => '설정값',
        'lock_shipping_entry' => '수출 진입 락',
        'capital_principal' => '투입 원금',
        // 🚨 여기 값들은 **컬럼명이 아니라 설정 키·논리명**이다. 감사로그가 그걸 그대로 찍으므로
        //    새 설정을 감사 대상으로 만들면 **같은 커밋에 여기도 한 줄** 넣어야 화면이 한글로 뜬다.
        //    (2026-08-26 jin — 「감사로그에 영문이 계속 쌓인다」 4번째 지적)
        'lock_threshold_shipping_entry' => '수출 진입 필요입금률',
        'lock_threshold_purchase_registration' => '매입등록 필요입금률',
        'lock_threshold_purchase_payment' => '매입지급 필요입금률',
        'unsecured_limit_enabled' => '무담보 한도 사용',
        'buyer_cash_enabled' => '바이어 현금 원장 사용',
        'b2b_partners_enabled' => 'B2B 파트너스 사용',   // 2026-11-02 회사별 토글
        'domestic_payout_enabled' => '내수직원 월정산 사용',   // 2026-11-03 회사별 토글
        'kakao_assistant_enabled' => '카톡자동화(내 카톡 할 일) 사용',   // 2026-11-10 회사별 토글
        'domestic_payout_viewers' => '내수직원 월정산 볼 사람',   // 2026-11-03 기능설정
        'payroll_viewers' => '사내직원관리 공개 범위',   // 2026-11-04 기능설정
        'staff_payout_viewers' => '사내직원 월정산 볼 사람',   // 2026-11-05 기능설정
        'settlement_viewers' => '정산 처리 볼 사람',   // 2026-11-28 기능설정
        'ai_connector_viewers' => '개인 AI 커넥터 쓰는 사람',   // 2026-12-04 기능설정 공개 범위 표
        'ai_connector_enabled' => '개인 AI 커넥터 사용',
        'ai_connector_tokens' => '개인 AI 커넥터 연결(토큰) 수',   // 2026-12-04 AI 조회 로그 [연결 끊기]
        'kakao_viewers' => '카톡자동화 쓰는 사람',   // 2026-11-10 기능설정 공개 범위 표
        'kakao_params' => '카톡자동화 수치',   // 2026-11-10 기능설정
        'fx_settings' => '환차·판매잔금 환율 설정',   // 2026-11-17 기능설정
        'kakao_collector_tokens' => '카톡 에이전트 연결(PC)',   // 2026-11-10 §11
        'unsecured_limit_krw' => '무담보 한도',
        'credit_score_weights' => '신용도 가중치',
        'lock_threshold_bl_issue' => 'B/L 발행 필요입금률',
        'receivable_grace_days' => '채권 결제대기 유예일',
    ],

    // ─── settlement_payout_batches (정산 지급 배치) ───────────────────────
    'settlement_payout_batches' => [
        'month' => '귀속월',
        'status' => '배치 상태',
        'amount' => '조정 금액',
        'total_payout' => '지급 총액',
        'settlement_count' => '정산 건수',
        'current_level' => '현재 승인 단계',
        'submitter_id' => '제출자',
        'breakdown_snapshot' => '지급 내역(박제)',
    ],

    // ─── user_delegations (휴가 대리 위임) ───────────────────────────────
    'user_delegations' => [
        'from_user_id' => '위임한 사람',
        'to_user_id' => '대리인',
        'is_active' => '위임 중',
        'ends_at' => '복귀 예정일',
        'reason' => '사유',
    ],

    // ─── signed_contracts (전자서명) ─────────────────────────────────────
    'signed_contracts' => [
        'status' => '서명 상태',
        'contract_no' => '계약번호',
        'recipient_email' => '수신 이메일',
        'revoked_at' => '무름 시각',
    ],

    // ─── 여러 표에 걸친 이름 — 감사로그 드롭박스에 영문 그대로 뜨던 것(2026-11-22 운영 3사 실측) ───
    'misc' => [
        'tax_dc' => 'TAX D/C(세금 할인)',
        'office_address' => '사무실 주소',
        'city' => '도시',
        'website' => '웹사이트',
        'is_b2b_partner' => 'B2B 파트너 여부',
        'is_dp' => 'DP 거래 여부',
        'is_fd' => 'FD 거래 여부',
        'map_name_public' => '지도 표시 이름',
        'b2b_contract' => 'B2B 계약서',
        'finalized_at' => '최종 확정 시각',
        'kakao_collector_tokens' => '카톡 수집 프로그램',
        'sides' => '방 구분',
        'confirmed_amount' => '확정 금액',
        'note' => '비고',
        'amount' => '금액',
        'buyer_id' => '바이어',
        'dummy' => '테스트 값',
    ],

    // ─── 모델 클래스명 → 한글 ─────────────────────────────────────────────
    // audit_logs.auditable_type 표시에 사용
    'models' => [
        'KakaoCollectorToken' => '카톡 수집 프로그램',
        'ShippingRequest' => '선적요청',
        'VehicleShipment' => '발송(EMS·DHL)',
        'UnpaidExportOverride' => '미입금 우회 승인',
        'SettlementPayoutAdjustment' => '월정산 조정 줄',
        'PayoutHold' => '지급보류·추가금',
        'KakaoRoom' => '카톡 방',
        'VehicleClaim' => '클레임',
        'Vehicle' => '차량',
        'FinalPayment' => '판매 입금',
        'PurchaseBalancePayment' => '매입 지급',
        'Settlement' => '정산',
        'Buyer' => '바이어',
        'Consignee' => '컨사이니',
        'ForwardingCompany' => '포워딩사',
        'ForwardingInvoice' => '포워딩사 인보이스',
        'Salesman' => '사내직원 명부',   // 2026-10-14 영업 외 직원·검차직원도 들어온다
        'SavingsStatus' => '적립금',
        'ReceivableHistory' => '채권 이력',
        'InterVehicleTransfer' => '차량 간 이체',
        'ApprovalRequest' => '승인 요청',
        'User' => '사용자',
        'Country' => '국가',
        'Port' => '항구',
        // 2026-07-31 — 운영 감사로그에 실제로 쌓여 있는데 매핑이 없어 영문으로 노출되던 것들.
        'CashSnapshot' => '통장 잔액',
        'CashAccount' => '통장 계좌',   // 2026-10-14 계좌별 잔액
        'Setting' => '기능 설정',
        'SettlementPayoutBatch' => '정산 지급 배치',
        'SignedContract' => '전자서명 계약',
        'UserDelegation' => '업무 위임',
        // 2026-08-12 — 가수금·경매보증금(청산가치 직결). 종전엔 감사 기록 자체가 없었다.
        'AdvanceReceipt' => '가수금',
        'AuctionDeposit' => '경매 보증금',
        // 2026-09-04 — 바이어 현금 원장.
        'BuyerCashReceipt' => '바이어 현금 입금',
        'SavingsStatus' => '바이어 적립금',
        'BuyerCashFee' => '바이어 현금 수수료',
        'BoardRequest' => 'board 요청',
        'ExternalSettlementPay' => '헤이맨 정산금',
        'PayrollEntry' => '급여대장',
        'CashAccountBalance' => '계좌 잔액',
    ],

    // ─── audit_logs.action 한글 ─────────────────────────────────────────
    'actions' => [
        'kakao_room_fixed' => '카톡 방 고정',
        'nice_mismatch_cleared' => '다른 차 NICE 원본 정리',
        'payout_held' => '지급보류',   // 2026-11-06 월정산
        'payout_hold_cancelled' => '지급보류 취소',
        'payout_hold_paid' => '보류금 지급(월정산 밖)',
        'payout_hold_queue' => '보류금 월정산 추가',
        'payout_hold_unqueue' => '보류금 월정산 추가 취소',
        'payout_extra_added' => '지급추가',   // 2026-11-06 월정산 — 대표가 정한 추가 지급 기입
        'payout_extra_cancelled' => '지급추가 취소',
        'payout_extra_paid' => '추가금 지급(월정산 밖)',
        'payout_extra_queue' => '추가금 월정산 추가',
        'payout_extra_unqueue' => '추가금 월정산 추가 취소',
        'payout_finalized' => '월정산 최종 확정',
        'payout_approval_reverted' => '월정산 대표 승인 되돌림',
        'created' => '생성',
        'updated' => '수정',
        'deleted' => '삭제',
        'restored' => '복원',
        'force_deleted' => '완전 삭제',
        // 커스텀 액션 — 최고관리자가 바로 알아보는 업무 용어로 (2026-07-09 한글화 보강, jin)
        'approved' => '승인',
        'rejected' => '반려',
        'ledger_field_unlocked' => '확정금액 수정 허용',
        'settlement_gate_overridden' => '정산 게이트 예외 처리',
        'settlement_reanchored' => '귀속월 자동 이동(보류 해제)',
        'settlement_gate_override_released' => '정산 게이트 예외 해제',
        'bulk_cost_applied' => '비용 일괄 기입',
        'secondary_bulk_closed' => '2차 정산 일괄 마감',
        'viewer_flag_changed' => '뷰어(읽기 전용) 표시 변경',
        'lock_toggle_changed' => '락 켜기/끄기',
        'unsecured_limit_toggle_changed' => '무담보 한도 기능 켜기/끄기',
        'buyer_cash_toggle_changed' => '바이어 현금 원장 켜기/끄기',
        'b2b_partners_toggle_changed' => 'B2B 파트너스 켜기/끄기',   // 2026-11-02 회사별 토글
        'domestic_payout_toggle_changed' => '내수직원 월정산 켜기/끄기',   // 2026-11-03 회사별 토글
        'kakao_assistant_toggle_changed' => '카톡자동화(내 카톡 할 일) 켜기/끄기',   // 2026-11-10 회사별 토글
        'domestic_payout_viewers_changed' => '내수직원 월정산 볼 사람 변경',   // 2026-11-03 기능설정
        'payroll_viewers_changed' => '사내직원관리 공개 범위 변경',   // 2026-11-04 기능설정
        'staff_payout_viewers_changed' => '사내직원 월정산 볼 사람 변경',   // 2026-11-05 기능설정
        'settlement_viewers_changed' => '정산 처리 볼 사람 변경',   // 2026-11-28 기능설정
        'ai_connector_viewers_changed' => '개인 AI 커넥터 쓰는 사람 변경',   // 2026-12-04
        'ai_connector_toggled' => '개인 AI 커넥터 켬/끔',
        'ai_connector_revoked' => '개인 AI 커넥터 연결 끊기',   // 2026-12-04 AI 조회 로그 화면
        'kakao_viewers_changed' => '카톡자동화 쓰는 사람 변경',   // 2026-11-10 기능설정 공개 범위 표
        'kakao_params_changed' => '카톡자동화 수치 변경(상한·기간)',   // 2026-11-10 기능설정
        'kakao_installer_downloaded' => '카톡 에이전트 설치 파일 받음',   // 2026-11-10 §11 「이 PC 연결하기」
        'kakao_agent_rebound' => '카톡 에이전트를 내 계정으로 다시 연결',   // 2026-11-10 .bat 없이 재연결
        'shipment_added' => '서류 발송 줄 추가',   // 2026-11-04 EMS·DHL 줄 감사
        'shipment_removed' => '서류 발송 줄 삭제',
        'buyer_cash_receipt_added' => '바이어 현금 입금 기재',
        'buyer_cash_fee_added' => '바이어 현금 수수료 처리',
        'buyer_cash_to_savings' => '바이어 남은 현금 → 적립금 전환',
        'buyer_cash_savings_reverted' => '적립금 취소 → 현금 복귀',
        'overpay_converted_to_company_income' => '과입금 → 회사이익 전환',
        // 🚫 매입취소 미수 마감 / 마감 취소 (2026-10-16 — 마감은 07-18 부터 찍혔는데 사전엔 없었다)
        'purchase_cancel_closed' => '매입취소 미수 마감(손실 확정)',
        'purchase_cancel_reopened' => '매입취소 미수 마감 취소',
        // 💳 적립금 거래 (2026-10-16) — SavingsStatus::booted 가 생성 시점에 남긴다. 취소 = 역행 추가.
        'savings_earned' => '적립금 적립',
        'savings_used' => '적립금 사용',
        'savings_refund' => '적립금 환불(복원)',
        'savings_cancelled' => '적립금 거래 취소',
        'savings_adjustment' => '적립금 조정',
        'buyer_cash_fee_deleted' => '바이어 현금 수수료 취소',
        'buyer_cash_receipt_deleted' => '바이어 현금 입금 삭제',
        'lock_threshold_changed' => '락 수치 변경',
        'unpaid_override_approved' => '미수 우회 승인',
        'forwarding_invoice_paid' => '운임 지급 청산',
        'forwarding_invoice_unpaid' => '운임 청산 취소',
        'payment_type_converted' => '결제 유형 변경',
        'payout_adjustment_added' => '정산 지급액 조정 추가',
        'payout_request_resent' => '월정산 승인요청 재전송',
        'payout_adjustment_removed' => '정산 지급액 조정 취소',
        'payout_approved_via_link' => '정산 지급 승인(카톡)',
        'payout_rejected_via_link' => '정산 지급 반려(카톡)',
        'inbound_purchase_sync' => '매입 자동 등록(board)',
        'purchase_sync_amounts_overwritten' => 'board 재전송 금액 덮어쓰기',   // 2026-10-29 — amounts_overwrite 로 판매측 칸이 바뀐 차
        'board_buyer_assigned' => '재고매입 차 바이어 지정 (board)',   // 2026-11-24 — §19 assign-buyer
        // 2026-07-31 — 운영 감사로그 실측으로 확인된 미매핑 액션(영문 노출분).
        'assistant_query' => '챗봇 질문',
        'purchase_gate_override' => '매입 게이트 예외 승인',
        'board_purchase_lock_used' => '매입 락 승인 대수 사용 (board)',
        'board_purchase_lock_overshoot' => '매입 락 승인 대수 초과 등록 (board)',
        'board_purchase_lock_requested' => '매입 락 해제 요청 (board)',
        'board_purchase_lock_cancelled' => '매입 락 해제 요청 취소 (board)',
        'vehicle_deleted_with_reason' => '차량 삭제(사유 기재)',
        'capital_report_viewed' => '자금 보고서 열람',
        'purchase_proof_viewed' => '이체확인증 열람(딜러 알림톡 링크)',
        'purchase_payment_after_paid' => '지급완료 후 매입금 변경',
        'overpay_converted_to_savings' => '초과입금 → 적립금 전환',
        'overpay_converted_to_misc_loss' => '초과입금 → 잡손실 전환',
        // 2026-09-08 — 같은 도구가 선박명·컨테이너·수출신고번호까지 찍는다. 무엇이 바뀌었는지는 column_name 에 남는다.
        'bulk_shipping_date_applied' => '선적·통관 정보 일괄 기입',
        'bulk_document_uploaded' => '서류 일괄 업로드',
        'bulk_export_cleared' => '통관 체크 일괄',
        'bulk_shipment_applied' => '발송 내역 일괄 기입',
        'freight_usd_import' => '운임비(USD) 소급 기입',
        // 퇴사 승계 일괄 (2026-08-27) — A 의 바이어·진행중 차량을 B 로 통째 이관.
        'salesman_handover' => '퇴사 승계 일괄 이관',
        'signing_session_revoked' => '전자서명 요청 무름',
        'cash_balance_entered' => '통장 잔액 입력',
        'capital_recaptured' => '자금현황 재계산',
        // 2026-08-07 — 휴가 대리 위임(담당 영업 스코프). 켜고 끄는 건 본인.
        'delegation_activated' => '담당 영업 위임 시작',
        'delegation_deactivated' => '담당 영업 위임 종료',
        // 2026-10-12 — board 요청 거절(드로어 「거절」+사유). new_value = 사유.
        'board_request_rejected' => 'board 요청 거절',
        // 2026-10-27 — board 영업의 재전송(재촉). new_value = 회차, 행위자 없음(연동 API).
        'board_request_resent' => 'board 요청 재전송',
        'board_buyer_contact_read' => 'board 바이어 연락처 조회 (서류 생성용)',   // 2026-11 ② — GET /buyers/{id} 접근 기록
        'claim_used' => '클레임 사용',   // 2026-11-20 — 판매탭 「클레임 사용」(App/Services/ClaimUsage)
        'bank_remittance_removed' => '은행 서류 삭제',   // 2026-11-24 — 서류탭 은행 기록 ×(이 차에서 뗌, 마지막 차면 파일까지)
        'bank_invoice_replaced' => '은행용 Proforma 수정본 올림',   // 2026-11-26 — 고친 엑셀로 바꿔 넣음(이전·이후 = 파일 이름)
        'board_claim_received' => 'board 클레임 받음',   // 2026-11-11 — POST /internal/board/claims
        'board_buyer_summary_read' => 'board 바이어 거래·미수 요약 조회 (클레임 담당자)',   // 2026-11-27 — GET /buyers/{id}/summary, new_value = 클레임 차량
        'board_buyer_credit_read' => 'board 바이어 신용도 조회 (클레임 보고서)',   // 2026-11-11 — GET /buyers/{id}/credit, 등급/점수가 new_value
        // 2026-11-01 B2B 파트너스 — 바이어 계약서·관리대상·거래 유형
        'deal_type_cleared_on_buyer_change' => '거래 유형(DP/FD) 자동 해제 (바이어 변경)',
        'b2b_partner_toggled' => 'B2B 파트너스 관리대상 지정/해제',
        'buyer_deal_flag_toggled' => '바이어 DP·FD 진행 지정/해제',
        'fx_settings_changed' => '환차·판매잔금 환율 설정 변경',
        'b2b_contract_uploaded' => 'B2B 계약서 업로드',
        'b2b_contract_superseded' => 'B2B 계약서 교체(원본 보관)',
        'b2b_contract_read' => 'B2B 계약서 열람',
        'buyers_portal_backfill' => '바이어 포털 칸 일괄 채움 (주소→사무실주소·도시, 전화→WhatsApp)',   // 2026-11-01 buyers:backfill-portal-info
        'buyer_rebound' => '바이어 재연결(삭제된 바이어 정리)',
        'payout_incentive_added_via_link' => '인센티브 추가(승인 링크)',
        'contract_signed' => '전자서명 완료',
        'purchase_payment_gate_override' => '매입 지급 게이트 예외 승인',
        'purchase_overpay_corrected' => '매입 과지급 정정',
        'progress_rule_v5_backfill' => '진행상태 규칙 일괄 재계산',
        'bulk_document_flag_backfill' => '서류 표시 일괄 보정',
        'cash_account_backfill' => '계좌 잔액 일괄 적재',
        'dummy_resnap' => '시연용 정산 재계산',
        'payment_confirmed' => '재무 확정',
        'payment_unconfirmed' => '재무 확정 취소',
        'settlement_removed_unpaid_revived' => '미수 재발생 — 확정 전 정산 정리',
    ],

    /*
     * ─── 챗봇 질문 유형 (2026-07-31) ───────────────────────────────────
     * ⚠️ action='assistant_query' 인 감사로그는 column_name 에 **컬럼이 아니라 질문 유형(intent)** 을 넣는다
     *   (AssistantService::classify). auditable_type 은 User 라 vehicles/users 사전으로는 절대 안 풀린다.
     *   권한 밖 질문은 '{intent}(denied)' 로 저장되므로 접미사를 떼고 조회한다.
     */
    'assistant_intents' => [
        'guide' => '업무 가이드',
        'system_guide' => '시스템 안내',
        'capital_status' => '자금 현황',
        'break_even' => '손익분기',
        'sales_by_salesman' => '담당자별 매출',
        'receivable_by_salesman' => '담당자별 미수',
        'receivable_by_buyer' => '바이어별 미수',
        'receivable_summary' => '미수 요약',
    ],

    // ─── 감사 로그 '변경' 열 값 한글화 (2026-07-09 jin — 최고관리자가 값도 알아보게) ──────
    // 테이블.컬럼 별 enum 원문값 → 한글. 매핑 없으면 원문 그대로.
    'value_maps' => [
        'receivable_histories' => [
            'method' => ['deposit' => '입금', 'cash' => '현금', 'offset' => '상계', 'other' => '기타', 'write_off' => '손실(셀러부담)',
                'savings' => '적립금 사용', 'misc_loss' => '잡손실', 'company_income' => '회사이익(과입금 전환)'],
        ],
        'settlements' => [
            'settlement_status' => ['pending' => '대기', 'calculating' => '계산중', 'confirmed' => '확정', 'paid' => '지급'],
            'secondary_status' => ['pending' => '2차 대기', 'closed' => '2차 마감'],
            'settlement_type' => ['ratio' => '비율제(프리랜서)', 'per_unit' => '건당(사내직원)'],
        ],
        'final_payments' => [
            'type' => ['deposit_down' => '계약금', 'interim' => '중도금', 'advance_1' => '선수금1', 'fee' => '송금 수수료', 'balance' => '잔금'],
        ],
        'purchase_balance_payments' => [
            'type' => ['down' => '계약금', 'selling_fee' => '매도비', 'balance' => '매입잔금'],
        ],
        'savings_statuses' => [
            'transaction_type' => ['EARNED' => '적립', 'USED' => '사용', 'REFUND' => '반환', 'ADJUSTMENT' => '조정', 'CANCELLED' => '취소'],
        ],
        'users' => [
            'permission' => ['super' => '시스템관리자', 'admin' => '최고관리자', 'manager' => '업무관리자', 'user' => '일반사용자'],
            'type' => ['employee' => '사내직원', 'freelance' => '프리랜서'],
        ],
        'approval_requests' => [
            'status' => ['pending' => '대기', 'approved' => '승인', 'rejected' => '반려'],
        ],
        'advance_receipts' => [
            'nature' => ['liability' => '갚아야 할 돈', 'equity' => '대표 자산'],
        ],
        'vehicles' => [
            'sales_channel' => ['export' => '수출', 'heyman' => '헤이맨', 'carpul' => '카풀'],
            'shipping_method' => ['RORO' => 'RORO', 'CONTAINER' => '컨테이너'],
        ],
    ],

    // boolean 컬럼 (1/0 → 예/아니오) — 감사 로그 값 표시용
    'boolean_columns' => ['is_deregistered', 'is_export_cleared', 'dhl_request', 'is_active'],
];
