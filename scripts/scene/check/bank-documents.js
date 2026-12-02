// 씬 점검 — bank-documents (resources/guides/bank-documents). 촬영 원본 = cap/bankbatch_scene.cjs
// 계정 = finance@ (재무). 예시 차 = 00가1151 · 00가1152.
// 보는 가이드 단계 = ④ 6단계(서류 탭 「은행」) · ⑥ 8·9단계(목록 위 버튼 · 모아 보내기 창 · 줄 지우기 ×, 2026-12-02) + 공용 닫기 단추(40×40).
// 안 보는 단계 = ①~③(전신문 올리기 · 이름 읽기 = 회사 GPU PC 호출 · Proforma 만들기) · ⑤ 수정본 올리기 · [PDF 합치기] · 10·11단계(진행 띠 · 보내기).
//
// 🚫 메일을 보내지 않는다 — [N건 한 번에 보내기] · [은행으로 보내기] · [PDF 합치기] · [은행용 Proforma 만들기] 를 누르지 않고,
//    그 요청(Livewire 메서드 · 합치기 주소)은 이 파일이 네트워크에서 한 번 더 막는다(막힌 것이 있으면 그 단계 실패).
// 🔐 로컬 DB 에 실제 이름이 든 은행 기록이 있다 — 이 씬은 준비 PHP(bank-fixture.php)가 만든 가짜 2건(… SAMPLE)만 만지고,
//    건수는 「점검 전 건수(P) + 2」 처럼 상대값으로 본다. × 는 줄 이름이 아니라 **기록 id 의 wire:key** 로만 집는다
//    (lib 가 확인창을 자동 수락하므로 잘못 집으면 실제 기록·파일이 지워진다). 결과·실패 문구에 실제 이름을 찍지 않는다.
// 데이터: 준비 = bank-fixture.php prep(A = JOHN SAMPLE · 1151+1152 / B = MARY SAMPLE · 1152) → 씬이 A 를 × 로 지움 → finally 에서 restore(B 삭제).
//         남는 것 = 감사로그 bank_remittance_removed 2줄(가짜 이름)뿐.

// ▼▼ 레포(scripts/scene/check/)로 옮길 때 고칠 줄 ①②③
const CHECK_DIR = __dirname;   // ① 지운다
const L = require(`${CHECK_DIR}/lib`);                                                             // ② → require('./lib')
const FIXTURE = require('path').join(__dirname, 'bank-fixture.php');                               // ③ 그대로(같은 폴더에 둔다)
// ▲▲
const fs = require('fs');
const { execFileSync } = require('child_process');

const PLATES = ['00가1151', '00가1152'];
// lib.FORBIDDEN_METHODS 에 없는 「밖으로 나가는」 은행 서류 동작 — 레포로 옮길 때 lib 목록에 넣으면 이 route 는 지워도 된다.
const BANK_FORBIDDEN = ['sendBatchMail', 'sendBankMail', 'createBankRecord', 'mergeStarted', 'setMerged'];

function fixture(mode) {
  let out;
  try {
    out = execFileSync('php', [FIXTURE, mode], { cwd: L.ROOT, env: { ...process.env, CAR_ERP_ROOT: L.ROOT, MSYS_NO_PATHCONV: '1' }, timeout: 60000 }).toString();
  } catch (e) { out = (e.stdout || '').toString() || String(e.message); }
  let j;
  try { j = JSON.parse(out); } catch { throw new Error(`bank-fixture ${mode} 응답이 JSON 아님`); }   // 본문은 안 찍는다(이름이 섞일 수 있다)
  if (j.error) throw new Error(`bank-fixture ${mode}: ${j.error}`);
  return j;
}

module.exports.run = async function run({ browser }) {
  const r = L.recorder('bank-documents');
  const ctx = await L.newContext(browser);
  // 나중에 건 route 가 먼저 잡힌다 — 해당 없으면 lib 의 가드로 넘긴다(fallback).
  await ctx.route(/\/livewire[^/]*\/update/, (route) => {
    const body = route.request().postData() || '';
    const hit = BANK_FORBIDDEN.find((m) => new RegExp(`"method"\\s*:\\s*"${m}"`).test(body));
    if (hit) { ctx.violations.push(`network:${hit}`); return route.abort(); }
    return route.fallback();
  });
  await ctx.route(/\/bank-remittances\/(merged|\d+\/merge\/)/, (route) => { ctx.violations.push('network:bank-merge'); return route.abort(); });

  const p = await L.newPage(ctx);
  const dialogs = [];
  p.on('dialog', (d) => dialogs.push(d.message()));   // 수락은 lib 가 한다 — 여기선 문구만 모은다

  const veh = (plate) => L.dbOne('select id from vehicles where vehicle_number = ? and deleted_at is null', [plate]);
  const recCount = (id) => Number(L.dbOne('select count(*) c from bank_remittances where id = ?', [id]).c);
  const linkCount = (id) => Number(L.dbOne('select count(*) c from bank_remittance_vehicle where bank_remittance_id = ?', [id]).c);
  const rowSel = (id) => `[data-bank-batch] [wire\\:key="bank-batch-${id}"]`;
  const badge = async () => {
    const b = p.locator('[data-bank-batch-open] [data-bank-batch-badge]');
    return (await b.count()) ? Number((await b.first().innerText()).trim()) : 0;
  };
  const countLine = (n, total) => `${n}건 선택 / 안 보낸 것 ${total}건`;

  let fx = null;   // 준비 결과
  let P = 0;       // 점검 전 「안 보낸 건수」(재무 계정이 보는 수)
  let ids = {};

  try {
    await r.step('사전: 예시 차 2대 · 점검용 가짜 기록 2건 준비(파일 4개)', async () => {
      ids = { v1151: veh(PLATES[0]), v1152: veh(PLATES[1]) };
      if (!ids.v1151 || !ids.v1152) throw new Error('예시 차량(00가1151·00가1152) 없음');
      fx = fixture('prep');
      P = Number(fx.pending_before);
      if (P + 2 > Number(fx.batch_max)) throw new Error(`중단: 안 보낸 건이 이미 ${P}건 — 창이 ${fx.batch_max}건까지만 체크한다(건수 확인이 흔들린다)`);
      for (const f of [...fx.a.files, ...fx.b.files]) if (!fs.existsSync(f)) throw new Error('점검용 파일이 디스크에 없다');
      L.assertEq(linkCount(fx.a.id), 2, 'A 기록의 차 연결');
      L.assertEq(linkCount(fx.b.id), 1, 'B 기록의 차 연결');
      L.unlockVehicles(PLATES);
      return `점검 전 안 보낸 것 ${P}건 · 예시 밖 기록 ${fx.others}건`;
    });

    await r.step('8단계 차량 목록 위 [은행 서류 보내기] — 숫자 = 안 보낸 건수', async () => {
      await L.login(p, 'finance@car-erp.test');
      await p.goto(`${L.BASE}/erp/vehicles`, { waitUntil: 'networkidle', timeout: 120000 });
      await L.expectText(p, '은행 서류 보내기', '목록 위 버튼', { scope: '[data-bank-batch-open]' });
      L.assertEq(await badge(), P + 2, '버튼 숫자(점검 전 + 2)');
    });

    await r.step('9단계 창 — 제목 · 「N건 선택 / 안 보낸 것 N건」 · 줄마다 [전신문] [은행용 Proforma] [수정본 올리기] · 줄 지우기 ×', async () => {
      await p.locator('[data-bank-batch-open]').first().click();
      await p.waitForSelector('[data-bank-batch]', { timeout: 30000 });
      for (const t of ['은행 서류 모아 보내기', '보낼 건 고르기', countLine(P + 2, P + 2), `${P + 2}건 한 번에 보내기`]) {
        await L.expectText(p, t, `모아 보내기 창 「${t}」`, { scope: '[data-bank-batch]' });
      }
      L.assertEq(await p.locator('[data-bank-batch] [data-bank-batch-row]').count(), P + 2, '목록 줄 수(점검 전 + 2)');
      for (const x of [fx.a, fx.b]) {
        const sel = rowSel(x.id);
        for (const t of [x.name, x.plates.join(', '), '전신문', '은행용 Proforma', '수정본 올리기']) {
          await L.expectText(p, t, `${x.name} 줄 「${t}」`, { scope: sel });
        }
        if (!(await p.locator(`${sel} input[type=checkbox]`).isChecked())) throw new Error(`${x.name} 줄이 체크돼 있지 않다(처음엔 전부 체크)`);
        const rm = p.locator(`${sel} [data-bank-batch-remove]`);
        L.assertEq(await rm.count(), 1, `${x.name} 줄 지우기 ×`);
        L.assertEq(await rm.getAttribute('title'), '이 건 지우기', `${x.name} 줄 × 설명`);
      }
      await L.assertNoViolations(p);
    });

    await r.step('닫기 단추 = 공용 부품(누르는 자리 40×40)', async () => {
      const c = p.locator('[data-bank-batch] [data-modal-close]');
      L.assertEq(await c.count(), 1, '창의 닫기 단추 수');
      const box = await c.boundingBox();
      if (!box || Math.round(box.width) < 40 || Math.round(box.height) < 40) throw new Error(`닫기 단추 크기: 기대 40×40 이상 / 실제 ${box ? `${Math.round(box.width)}×${Math.round(box.height)}` : '안 보임'}`);
      return `${Math.round(box.width)}×${Math.round(box.height)}`;
    });

    await r.step('9단계 체크를 풀면 건수가 바뀐다', async () => {
      await p.locator(`${rowSel(fx.b.id)} input[type=checkbox]`).uncheck();
      await L.expectText(p, countLine(P + 1, P + 2), '체크 해제 뒤 건수', { scope: '[data-bank-batch]' });
      await L.expectText(p, `${P + 1}건 한 번에 보내기`, '체크 해제 뒤 보내기 버튼 글자', { scope: '[data-bank-batch]' });
    });

    await r.step('9단계 ② 보내는 방식 두 가지 — 합쳐 보내기는 합치기 전 [보내기]가 안 눌린다', async () => {
      for (const t of ['보내는 방식', 'PDF 한 파일로 합쳐 보내기', '건마다 파일 따로 첨부', 'PDF 합치기']) {
        await L.expectText(p, t, `보내는 방식 「${t}」`, { scope: '[data-bank-batch]' });
      }
      const send = p.locator('[data-bank-batch] [data-bank-batch-send]');
      if (!(await send.isDisabled())) throw new Error('합치기 전인데 [N건 한 번에 보내기]가 눌리는 상태다');
      // 「건마다 파일 따로 첨부」 로 바꾸면 합치기 칸이 사라진다 → 다시 기본(합쳐 보내기)으로. 🚫 보내기는 누르지 않는다.
      await p.locator('[data-bank-batch] input[type=radio][value=files]').check();
      await p.waitForSelector('[data-bank-batch] [data-bank-batch-mode="files"]', { timeout: 15000 });
      L.assertEq(await p.locator('[data-bank-batch] [data-bank-merge-btn]').count(), 0, '파일 따로일 때 [PDF 합치기]');
      await p.locator('[data-bank-batch] input[type=radio][value=merged]').check();
      await p.waitForSelector('[data-bank-batch] [data-bank-merge-btn]', { timeout: 15000 });
      await L.assertNoViolations(p);
    });

    let badgeLive = null;
    await r.step('9단계 줄의 × → 확인창 → 그 건이 통째로 지워진다(기록 · 차 연결 · 파일 · 감사로그 차마다 한 줄)', async () => {
      const sel = rowSel(fx.a.id);
      // 🛡️ 누르기 직전 — 이 줄이 점검용 가짜 건인지 다시 본다(확인창은 자동 수락된다).
      const rowText = await p.locator(sel).innerText();
      if (!rowText.includes('JOHN SAMPLE') || !rowText.includes('00가1151')) throw new Error('중단: × 를 누를 줄이 점검용 건이 아니다');
      const auditBefore = Number(L.dbOne("select count(*) c from audit_logs where action = 'bank_remittance_removed' and old_value like ?", [`#${fx.a.id} JOHN SAMPLE%`]).c);
      const seen = dialogs.length;
      await L.expectAfter(p, () => p.locator(`${sel} [data-bank-batch-remove]`).click(), '은행 서류 기록을 지웠습니다.', '지운 뒤 토스트');
      const msg = dialogs.slice(seen).join(' / ');
      if (!msg.includes('JOHN SAMPLE') || !msg.includes('은행 서류를 지울까요?') || !msg.includes('00가1151, 00가1152')) throw new Error('확인창 문구가 기대(「JOHN SAMPLE」(00가1151, 00가1152) 은행 서류를 지울까요?)와 다르다');
      await p.waitForSelector(sel, { state: 'detached', timeout: 15000 });
      await L.expectText(p, countLine(P, P + 1), '지운 뒤 건수', { scope: '[data-bank-batch]' });
      L.assertEq(await p.locator('[data-bank-batch] [data-bank-batch-row]').count(), P + 1, '지운 뒤 목록 줄 수');
      await L.assertNoViolations(p);
      // DB · 파일
      L.assertEq(recCount(fx.a.id), 0, 'DB 지운 기록');
      L.assertEq(linkCount(fx.a.id), 0, 'DB 지운 기록의 차 연결');
      for (const f of fx.a.files) if (fs.existsSync(f)) throw new Error('지운 건의 파일이 디스크에 남아 있다');
      for (const [pl, v] of [[PLATES[0], ids.v1151], [PLATES[1], ids.v1152]]) {
        const c = Number(L.dbOne("select count(*) c from audit_logs where action = 'bank_remittance_removed' and auditable_id = ? and old_value like ?", [v.id, `#${fx.a.id} JOHN SAMPLE%`]).c);
        L.assertEq(c, 1, `감사로그 bank_remittance_removed (${pl})`);
      }
      L.assertEq(Number(L.dbOne("select count(*) c from audit_logs where action = 'bank_remittance_removed' and old_value like ?", [`#${fx.a.id} JOHN SAMPLE%`]).c), auditBefore + 2, '감사로그 = 차마다 한 줄(2줄)');
      // 남은 건은 그대로
      L.assertEq(recCount(fx.b.id), 1, 'DB 남은 기록');
      L.assertEq(linkCount(fx.b.id), 1, 'DB 남은 기록의 차 연결');
      for (const f of fx.b.files) if (!fs.existsSync(f)) throw new Error('남은 건의 파일이 없어졌다');
      L.assertEq(await p.locator(rowSel(fx.b.id)).count(), 1, '남은 건의 줄');
    });

    await r.step('닫기 단추로 창이 닫힌다', async () => {
      await p.locator('[data-bank-batch] [data-modal-close]').click();
      await p.waitForSelector('[data-bank-batch]', { state: 'detached', timeout: 15000 });
      await p.waitForTimeout(800);
      badgeLive = await badge();   // 새로 고침 전 목록 위 버튼 숫자 — 기록만(판정은 아래 단계에서 새로 고친 뒤)
      await L.assertNoViolations(p);
      return `새로 고침 전 버튼 숫자 ${badgeLive === P + 1 ? '줄어 있음' : `그대로(${badgeLive - P - 1 >= 0 ? '+' : ''}${badgeLive - P - 1})`}`;
    });

    await r.step('6단계 차 창 「서류」 탭 「은행」 — 남은 기록 · 「아직 안 보냄 …」 · 지운 건은 없음', async () => {
      await L.openVehicle(p, '00가1152', 'docs');
      L.assertEq(await badge(), P + 1, '새로 고친 뒤 버튼 숫자(점검 전 + 1)');
      const area = '[data-bank-area]';
      await p.waitForSelector(area, { timeout: 30000 });
      await p.locator(area).first().scrollIntoViewIfNeeded();
      const row = `${area} [wire\\:key="bank-${fx.b.id}"]`;
      // 가이드는 「아직 안 보냄 · 은행 서류 보내기 목록에서 대기 중」 — 화면은 안쪽에 「」가 한 번 더 있어 두 토막으로 본다.
      for (const t of ['MARY SAMPLE', '전신문', '은행용 Proforma', '수정본 올리기', '아직 안 보냄', '목록에서 대기 중']) {
        await L.expectText(p, t, `은행 영역 「${t}」`, { scope: row });
      }
      L.assertEq(await p.locator(`${row} [data-bank-remove]`).count(), 1, '기록 줄 오른쪽 ×');
      L.assertEq(await p.locator(`${area} [wire\\:key="bank-${fx.a.id}"]`).count(), 0, '지운 건의 줄');
      await L.expectText(p, '은행 서류', '[은행 서류] 버튼', { scope: '[data-bank-open]' });
      await L.assertNoViolations(p);
      await L.closePanel(p);
    });
  } finally {
    await ctx.close().catch(() => {});
    // 되돌리기 — 단계가 실패해도 가짜 기록은 남기지 않는다. 예시 밖 기록이 그대로인지도 여기서 본다.
    let restoreErr = null; let after = null;
    try { after = fixture('restore'); L.unlockVehicles(PLATES); } catch (e) { restoreErr = e; }
    const rec = r.result();
    if (restoreErr) rec.steps.push({ name: '되돌리기', ok: false, detail: String(restoreErr.message).slice(0, 200), ms: 0 });
    else if (fx && (after.fingerprint !== fx.fingerprint || after.others !== fx.others)) rec.steps.push({ name: '되돌리기 · 예시 밖 은행 기록 그대로', ok: false, detail: `예시 밖 기록이 달라졌다(건수 ${fx.others} → ${after.others})`, ms: 0 });
    else rec.steps.push({ name: '되돌리기 · 예시 밖 은행 기록 그대로', ok: true, detail: `가짜 기록 ${after.removed}건 삭제 · 예시 밖 ${after.others}건 지문 같음`, ms: 0 });
  }
  return r.result();
};

// ▼▼ scratchpad 단독 실행용 — 레포로 옮기면 이 블록은 지운다(run.js 가 돌린다: node scripts/scene/check/run.js --only=bank-documents)
if (require.main === module) {
  (async () => {
    const browser = await L.launch();
    let res;
    try { res = await module.exports.run({ browser }); } finally { await browser.close(); }
    for (const s of res.steps) console.log(`${s.ok === true ? '통과' : s.ok === false ? '실패' : '건너뜀'}  ${s.name}${s.detail ? ` — ${s.detail}` : ''} (${s.ms}ms)`);
    const failed = res.steps.filter((s) => s.ok === false).length;
    console.log(`SUMMARY bank-documents 통과 ${res.steps.filter((s) => s.ok === true).length} / 실패 ${failed} / 전체 ${res.steps.length}`);
    process.exit(failed ? 1 : 0);
  })().catch((e) => { console.error(String(e && e.message || e).slice(0, 300)); process.exit(1); });
}
