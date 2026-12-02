// 씬 점검 — settlement-gate-candidates (정산 처리 화면 「🚪 예외 대상」 창). 가이드 씬이 아니라 화면 회귀용(2026-12-02 수정분).
// ⚠️ 초안 — scratchpad 에서 단독 실행으로만 돌려 봤다(run.js 묶음 실행은 안 해 봤다).
// 계정 = finance@. 예시 차 = 00가1604(로컬 「합계 카드」 데모 00가1601~1604 중 하나 — EUR · 미수 남음 · 정산 없음 → 후보).
//   ⚠️ 이 차는 시더가 만들지 않는다. 없거나 후보가 아니면 사전 단계에서 멈춘다(만들지 않는다).
// 흐름: [예외 대상] → 제목·「대상 N대」·닫기 단추 40×40 → 다음/이전 → 차번호 검색 1대
//      → 🖱️ 검색 칸에서 누른 채 바깥(어두운 배경)까지 끌고 놓기 → 창 그대로(12-02 ①)
//      → [예외로 정산 생성] → 사유 창 → [예외로 처리] → 창은 열린 채 · 검색 칸 비움 · 전체 목록 N−1대(12-02 ②) · DB 정산 행
//      → 같은 자리를 그냥 누르면 닫힘 · 닫기 단추로도 닫힘(12-02 ③).
// 🚨 알림톡 — 정산이 새로 생기면 서버가 erp_settle_pending 을 보낸다(Settlement::created, 로컬 BizM = 실발송).
//   run.js 와 같은 방법(alimtalk-guard.php 의 마스터 스위치)으로 「꺼짐」을 확인한 뒤에만 [예외로 처리]를 누른다.
//   켜져 있거나 확인이 실패하면 그 단계는 건너뛰고(사유 창까지만) [취소]로 나온다.
// 되돌리기 = gate-restore.php(씬 시작·끝 둘 다) — 차번호 + 사유 표식 + pending + 배치 미편입 정산만 지운다. 시더 조각 = restore_snippet.php.
const path = require('path');
const { execFileSync } = require('child_process');

// 🔀 레포로 옮길 때: 아래 한 줄을  const L = require('./lib');  로 바꾼다.
const L = require('./lib');

const SLUG = 'settlement-gate-candidates';
const STEP6 = '6단계 [예외로 처리] → 창 유지 · 검색 칸 비움 · 전체 목록 N−1대 · 그 차 빠짐 · DB 정산 행';
const PLATE = '00가1604';
// 씬 전용 사유 표식 — 되돌리기가 이 문구로 정산을 찾는다(gate-restore.php · 시더 조각과 같은 값. 바꾸면 세 곳 다).
const REASON = '씬 점검 예외 — 운임 도착 후 정산 예정 (되돌림 대상)';

// 🔀 gate-probe.php · gate-restore.php 는 이 파일과 같은 폴더에 둔다(레포에선 scripts/scene/check/).
function php(file, input) {
  const out = execFileSync('php', [path.join(__dirname, file)], {
    input: JSON.stringify(input || {}), cwd: L.ROOT, env: { ...process.env, MSYS_NO_PATHCONV: '1' }, timeout: 120000,
  }).toString();
  const j = JSON.parse(out);
  if (j && j.error) throw new Error(`${file}: ${j.error}`);
  return j;
}
const probe = () => php('gate-probe.php', { plate: PLATE, reason: REASON });
const restore = () => php('gate-restore.php', { plate: PLATE, reason: REASON });

/** run.js 와 같은 판정 — 알림톡 마스터 스위치가 꺼져 있을 때만 true. 확인 실패는 「켜짐」으로 본다(안전 쪽). */
function alimtalkOff() {
  if (process.env.SCENE_GATE_ASSUME_ALIMTALK_ON) return false;   // 건너뜀 길 확인용(켜진 것처럼) — 반대 방향(강제로 누르기) 스위치는 두지 않는다
  try {
    const g = JSON.parse(execFileSync('php', [path.join(L.ROOT, 'scripts', 'scene', 'check', 'alimtalk-guard.php')], { cwd: L.ROOT, timeout: 60000 }).toString());
    return !g.error && g.enabled === false;
  } catch { return false; }
}

module.exports.run = async function run({ browser }) {
  const r = L.recorder(SLUG);
  let before;          // 사전 probe
  let total = null;    // 화면에서 읽은 「대상 N대」
  let pages = 1;
  let outside = null;  // 창 바깥(어두운 배경) 좌표 — 끌어 놓기와 그냥 누르기에 같은 자리를 쓴다
  let created = false;

  await r.step('사전: 지난 점검 정산 되돌림 · 예시 차가 「예외 대상」 후보 · 정산 0건', async () => {
    const res = restore();
    before = probe();
    if (!before.plate.exists) throw new Error(`예시 차 ${PLATE} 없음 — 이 씬은 만들지 않는다`);
    if (before.plate.settlements !== 0) throw new Error(`${PLATE} 에 정산이 이미 있다(${before.plate.settlements}건) — 씬 표식이 아닌 정산이라 지우지 않는다`);
    if (!before.plate.candidate) throw new Error(`${PLATE} 가 예외 대상 후보가 아니다(판매가·담당자·미수 상태가 바뀌었나)`);
    if (before.total < 2) throw new Error('후보가 1대뿐 — 「전체 목록으로 돌아옴」을 볼 수 없다');
    return `후보 ${before.total}대 · 사유 ${before.plate.blockers.join('+')} · 되돌린 지난 정산 ${res.deleted}건`;
  });

  const ctx = await L.newContext(browser);
  const p = await L.newPage(ctx);
  // 창을 닫는 요청이 실제로 나갔나(끌기 = 나가면 안 됨 / 그냥 누르기 = 나가야 함)
  let closeCalls = 0;
  p.on('request', (req) => {
    if (/\/livewire[^/]*\/update/.test(req.url()) && /"method"\s*:\s*"closeGateCandidates"/.test(req.postData() || '')) closeCalls++;
  });

  const G = () => p.locator('[data-gate-backdrop]');
  const searchInput = () => G().locator('input[wire\\:model="gateSearch"]');
  const rowOf = (plate) => G().locator('tbody tr', { hasText: plate });
  const reasonBox = () => p.locator('div.fixed', { has: p.locator('button[wire\\:click="confirmGateOverride"]') }).last();
  const gateOpen = async () => (await G().count()) > 0;
  // 이 화면은 wire:poll.30s — 「첫 update 응답」이 poll 일 수 있어 응답이 아니라 화면 상태로 기다린다.
  const waitCount = async (n, stepName) => {
    try {
      await p.waitForFunction((want) => {
        const el = document.querySelector('[data-gate-backdrop]');
        return !!el && el.innerText.includes(`대상 ${want}대`);
      }, n, { timeout: 30000 });
    } catch { throw new Error(`[${stepName}] 「대상 ${n}대」가 안 떴다`); }
  };
  const readCount = async () => {
    const t = await G().innerText();
    const m = t.match(/대상 (\d+)대/);
    if (!m) throw new Error('「대상 N대」 문구 없음');
    return Number(m[1]);
  };
  const openGate = async () => {
    await p.locator('button[wire\\:click="openGateCandidates"]').click();
    await G().waitFor({ state: 'visible', timeout: 30000 });
  };

  try {
    await r.step('1단계 정산 처리 → [🚪 예외 대상] — 창 제목 · 「대상 N대」 · 닫기 단추 40×40', async () => {
      await L.login(p, 'finance@car-erp.test');
      await p.goto(`${L.BASE}/erp/settlements`, { waitUntil: 'networkidle', timeout: 120000 });
      await L.expectText(p, '예외 대상', '버튼 「🚪 예외 대상」');
      await openGate();
      const scope = { scope: '[data-gate-backdrop]' };
      await L.expectText(p, '예외로 정산 만들기', '창 제목', scope);
      for (const t of ['차량번호', '담당자', '미수', '운임비', '막힌 사유', '예외로 정산 생성', '새로고침', '검색']) await L.expectText(p, t, `창 「${t}」`, scope);
      total = await readCount();
      L.assertEq(total, before.total, '화면 「대상 N대」 ↔ 서비스 후보 수');
      const box = await G().locator('[data-gate-close]').boundingBox();
      if (!box || box.width < 39.5 || box.height < 39.5) throw new Error(`닫기 단추가 40×40 보다 작다(${box ? `${Math.round(box.width)}×${Math.round(box.height)}` : '없음'})`);
      await L.assertNoViolations(p);
      return `대상 ${total}대 · 닫기 단추 ${Math.round(box.width)}×${Math.round(box.height)}`;
    });

    await r.step('2단계 쪽 이동 — [이전] 잠김 → [다음] 「2 / P」 → [이전] 「1 / P」', async () => {
      const next = G().locator('[data-gate-next]');
      if (!(await next.count())) { pages = 1; return '한 쪽뿐(쪽 이동 단추 없음) — 볼 것 없음'; }
      const prev = G().locator('[data-gate-prev]');
      const t = await G().innerText();
      const m = t.match(/1 \/ (\d+)/);
      if (!m) throw new Error('「1 / P」 쪽 표시 없음');
      pages = Number(m[1]);
      if (!(await prev.isDisabled())) throw new Error('첫 쪽인데 [이전]이 눌린다');
      const firstBefore = (await G().locator('tbody tr td').first().innerText()).trim();
      await next.click();
      await L.expectText(p, `2 / ${pages}`, `「2 / ${pages}」`, { scope: '[data-gate-backdrop]', timeout: 30000 });
      const firstAfter = (await G().locator('tbody tr td').first().innerText()).trim();
      if (firstAfter === firstBefore) throw new Error('[다음]을 눌렀는데 목록 첫 줄이 그대로다');
      if (await prev.isDisabled()) throw new Error('2쪽인데 [이전]이 잠겨 있다');
      await prev.click();
      await L.expectText(p, `1 / ${pages}`, `「1 / ${pages}」`, { scope: '[data-gate-backdrop]', timeout: 30000 });
      L.assertEq(await readCount(), total, '쪽 이동 뒤 「대상 N대」');
      await L.assertNoViolations(p);
      return `${pages}쪽`;
    });

    await r.step('3단계 차번호 검색 → [검색] — 「대상 1대」 · 그 차 한 줄 · 쪽 단추 없음', async () => {
      await searchInput().fill(PLATE);
      await G().locator('button[wire\\:click="searchGateNow"]').click();
      await waitCount(1, '검색');
      L.assertEq(await G().locator('tbody tr').count(), 1, '검색 결과 줄 수');
      L.assertEq(await rowOf(PLATE).count(), 1, `${PLATE} 줄`);
      const rowText = await rowOf(PLATE).innerText();
      if (!rowText.includes('미수 남음')) throw new Error('그 줄에 「미수 남음」 칩 없음');
      if (await G().locator('[data-gate-next]').count()) throw new Error('1대인데 쪽 이동 단추가 있다');
      await L.assertNoViolations(p);
    });

    await r.step('4단계 🖱️ 검색 칸에서 누른 채 창 바깥까지 끌고 놓기 → 창이 그대로', async () => {
      // 놓을 자리 = 어두운 배경 그 자체인 좌표(창 카드·다른 요소가 아닌 곳)
      const vp = p.viewportSize();
      const cands = [[8, 8], [vp.width - 8, 8], [8, vp.height - 8], [vp.width - 8, vp.height - 8]];
      for (const [x, y] of cands) {
        const ok = await p.evaluate(([a, b]) => { const el = document.elementFromPoint(a, b); return !!el && el.hasAttribute('data-gate-backdrop'); }, [x, y]);
        if (ok) { outside = { x, y }; break; }
      }
      if (!outside) throw new Error('창 바깥(어두운 배경) 좌표를 못 찾았다');
      // 「바깥에서 click 이 실제로 났나」를 기록 — 안 났으면 이 단계는 아무것도 확인하지 못한 것(빈 통과 방지)
      await p.evaluate(() => {
        window.__gateOutsideClicks = 0;
        document.addEventListener('click', (e) => {
          if (e.target && e.target.hasAttribute && e.target.hasAttribute('data-gate-backdrop')) window.__gateOutsideClicks++;
        }, true);
      });
      const ib = await searchInput().boundingBox();
      const closeBefore = closeCalls;
      await p.mouse.move(ib.x + ib.width - 12, ib.y + ib.height / 2);
      await p.mouse.down();
      await p.mouse.move(ib.x + 10, ib.y + ib.height / 2, { steps: 6 });
      await p.mouse.move(outside.x, outside.y, { steps: 12 });
      await p.mouse.up();
      await p.waitForTimeout(1500);
      const clicks = await p.evaluate(() => window.__gateOutsideClicks);
      if (!clicks) throw new Error('끌어 놓기가 바깥 click 을 만들지 못했다 — 이 단계가 아무것도 확인하지 못했다(스크립트 문제)');
      if (closeCalls !== closeBefore) throw new Error('끌다 바깥에서 놓았더니 닫기 요청(closeGateCandidates)이 나갔다');
      if (!(await gateOpen())) throw new Error('끌다 바깥에서 놓았더니 창이 닫혔다');
      L.assertEq(await searchInput().inputValue(), PLATE, '검색 칸 값');
      L.assertEq(await readCount(), 1, '끌기 뒤 「대상 N대」');
      await L.assertNoViolations(p);
      return `바깥 click ${clicks}회 발생 · 닫기 요청 0`;
    });

    await r.step('5단계 [예외로 정산 생성] → 사유 창 문구 · 제안 사유 · 버튼', async () => {
      await rowOf(PLATE).locator('button', { hasText: '예외로 정산 생성' }).click();
      await reasonBox().waitFor({ state: 'visible', timeout: 30000 });
      const t = await reasonBox().innerText();
      for (const want of ['예외 사유', '10자 이상 적어주세요', '이 사유는 감사 기록에 남습니다', '2차 마감하는 순간 환차·이월이 확정됩니다', '취소', '예외로 처리']) {
        if (!t.includes(want)) throw new Error(`사유 창에 「${want}」 없음`);
      }
      const suggested = await reasonBox().locator('textarea').inputValue();
      if (!suggested.startsWith('미수 ')) throw new Error('제안 사유가 「미수 …」로 시작하지 않는다');
      if (!(await gateOpen())) throw new Error('사유 창이 뜨면서 예외 대상 창이 사라졌다');
      await L.assertNoViolations(p);
    });

    // 🚨 [예외로 처리] 직전에 알림톡 마스터 스위치를 한 번 더 본다 — 꺼져 있을 때만 누른다.
    const safe = alimtalkOff();
    if (r.steps.some((x) => x.ok === false)) {
      r.steps.push({ name: STEP6, ok: null, detail: '앞 단계 실패로 건너뜀', ms: 0 });
    } else if (!safe) {
      await reasonBox().locator('button[wire\\:click="cancelGateOverride"]').click({ timeout: 5000 }).catch(() => {});
      await p.waitForFunction(() => !document.querySelector('button[wire\\:click="confirmGateOverride"]'), null, { timeout: 15000 }).catch(() => {});
      r.steps.push({ name: STEP6, ok: null, detail: '건너뜀: 알림톡이 켜져 있거나 상태 확인 실패 — 정산을 만들면 실발송이라 누르지 않았다', ms: 0 });
    } else {
      await r.step(STEP6, async () => {
        await reasonBox().locator('textarea').fill(REASON);
        created = true;   // 누른 뒤엔 실패해도 끝에서 되돌린다
        await L.expectAfter(p, () => reasonBox().locator('button[wire\\:click="confirmGateOverride"]').click(), '예외로 처리했습니다.', '완료 문구', { timeout: 30000 });
        await p.waitForFunction(() => !document.querySelector('button[wire\\:click="confirmGateOverride"]'), null, { timeout: 30000 })
          .catch(() => { throw new Error('사유 창이 닫히지 않았다'); });
        if (!(await gateOpen())) throw new Error('예외 처리 뒤 예외 대상 창이 닫혔다(열린 채여야 한다)');
        await waitCount(total - 1, '예외 처리 뒤');
        L.assertEq(await searchInput().inputValue(), '', '검색 칸(비어야 한다)');
        if (await G().getByText('검색 결과가 없습니다.').count()) throw new Error('「검색 결과가 없습니다.」 화면에 머물렀다(전체 목록으로 돌아와야 한다)');
        if ((await G().locator('tbody tr').count()) < 1) throw new Error('전체 목록 줄이 없다');
        if (pages > 1) await L.expectText(p, `1 / ${pages}`, '첫 쪽 표시', { scope: '[data-gate-backdrop]' }).catch(() => L.expectText(p, `1 / ${pages - 1}`, '첫 쪽 표시', { scope: '[data-gate-backdrop]' }));
        await L.assertNoViolations(p);

        // DB — 그 차의 정산 1건 · 예외 도장 · 사유 · 감사로그
        const veh = L.dbOne('select id from vehicles where vehicle_number = ? and deleted_at is null', [PLATE]);
        const rows = L.dbQuery('select id, settlement_status ss, gate_override_at at, gate_override_reason reason, gate_override_by by_id, gate_override_blockers bl, note, attributed_month am, payout_batch_id pb from settlements where vehicle_id = ? and deleted_at is null', [veh.id]);
        L.assertEq(rows.length, 1, 'DB 정산 행 수');
        const s = rows[0];
        L.assertEq(s.ss, 'pending', 'DB 정산 상태');
        if (!s.at) throw new Error('DB gate_override_at 이 비어 있다');
        L.assertEq(s.reason, REASON, 'DB 예외 사유');
        const fin = L.dbOne("select id from users where email = 'finance@car-erp.test'");
        L.assertEq(s.by_id, fin.id, 'DB 예외 처리자');
        if (!String(s.bl || '').includes('unpaid')) throw new Error('DB gate_override_blockers 에 unpaid 없음');
        L.assertEq(s.note, `예외 처리로 생성 — ${REASON}`, 'DB 비고');
        if (!s.am) throw new Error('DB 귀속월이 비어 있다(자동 생성과 같은 본체라면 채워진다)');
        const logs = L.dbOne("select count(*) c from audit_logs where auditable_id = ? and action = 'settlement_gate_overridden' and auditable_type like '%Settlement'", [s.id]);
        L.assertEq(Number(logs.c), 1, 'DB 감사로그 settlement_gate_overridden');

        // 그 차를 다시 찾으면 없다(Enter 로 검색) → 검색어를 지우면 전체 목록
        await searchInput().fill(PLATE);
        await searchInput().press('Enter');
        await L.expectText(p, '검색 결과가 없습니다.', '다시 검색 「검색 결과가 없습니다.」', { scope: '[data-gate-backdrop]', timeout: 30000 });
        await searchInput().fill('');
        await searchInput().press('Enter');
        await waitCount(total - 1, '검색어 지운 뒤');
        return `대상 ${total}대 → ${total - 1}대`;
      });
    }

    await r.step('7단계 닫기 — 같은 바깥 자리를 그냥 누르면 닫힘 · 다시 열어 닫기 단추로도 닫힘', async () => {
      if (!(await gateOpen())) throw new Error('닫기 전에 창이 이미 없다');
      const c0 = closeCalls;
      await p.mouse.click(outside.x, outside.y);
      await G().waitFor({ state: 'detached', timeout: 30000 }).catch(() => { throw new Error('바깥을 눌렀는데 창이 안 닫힌다'); });
      if (closeCalls !== c0 + 1) throw new Error(`닫기 요청 횟수가 다르다(기대 1 / 실제 ${closeCalls - c0})`);
      await openGate();
      L.assertEq(await searchInput().inputValue(), '', '다시 연 창의 검색 칸');
      await G().locator('[data-gate-close]').click();
      await G().waitFor({ state: 'detached', timeout: 30000 }).catch(() => { throw new Error('닫기 단추를 눌렀는데 창이 안 닫힌다'); });
      await L.assertNoViolations(p);
    });
  } finally {
    await ctx.close();
  }

  // 뒷정리 — 이 씬이 만든 pending 정산을 바로 지운다(뒤 씬·대시보드 건수에 남기지 않는다). 시더에도 같은 되돌리기를 둔다.
  await (async () => {
    const t0 = Date.now();
    try {
      const res = restore();
      const after = probe();
      if (after.plate.scene_settlements !== 0 || after.plate.settlements !== 0) throw new Error('되돌린 뒤에도 그 차에 정산이 남아 있다');
      if (!after.plate.candidate) throw new Error('되돌린 뒤 그 차가 후보로 돌아오지 않았다');
      // 후보 수 전체는 실패 조건으로 삼지 않는다 — 도는 동안 누가 로컬에서 다른 차를 저장하면 달라진다(그 차 기준 검사만 필수).
      if (created && res.deleted !== 1) throw new Error(`지운 정산 수가 1이 아니다(${res.deleted})`);
      r.steps.push({ name: '뒷정리: 씬 정산 삭제 → 그 차가 다시 후보', ok: true, detail: `정산 ${res.deleted}건 · 감사로그 ${res.audit}건 삭제 · 후보 ${after.total}대${after.total !== before.total ? `(처음 ${before.total}대)` : ''}`, ms: Date.now() - t0 });
    } catch (e) {
      r.steps.push({ name: '뒷정리: 씬 정산 삭제 → 그 차가 다시 후보', ok: false, detail: String(e && e.message || e).slice(0, 300), ms: Date.now() - t0 });
    }
  })();

  return r.result();
};

// ── 단독 실행(scratchpad 확인용) — 🔀 레포로 옮기면 run.js 가 부르므로 이 블록은 지워도 된다 ──
//   PLAYWRIGHT_CORE=…/pw/node_modules/playwright-core node settlement-gate-candidates.js
if (require.main === module) {
  (async () => {
    if (!alimtalkOff()) console.log('알림톡이 켜져 있거나 확인 실패 — 6단계([예외로 처리])는 건너뛴다.');
    const browser = await L.launch();
    let res;
    try { res = await module.exports.run({ browser }); } finally { await browser.close(); }
    for (const s of res.steps) console.log(`${s.ok === true ? '통과' : s.ok === false ? '실패' : '건너뜀'}  ${s.name}${s.detail ? ` — ${s.detail}` : ''}  (${(s.ms / 1000).toFixed(1)}s)`);
    const failed = res.steps.filter((s) => s.ok === false).length;
    const skipped = res.steps.filter((s) => s.ok === null).length;
    console.log(`SUMMARY ${SLUG} 통과 ${res.steps.length - failed - skipped} / 실패 ${failed} / 건너뜀 ${skipped}`);
    process.exit(failed ? 1 : 0);
  })().catch((e) => { console.error(e); process.exit(1); });
}
