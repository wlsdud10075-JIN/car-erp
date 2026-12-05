<?php

namespace App\Mcp\Tools;

use App\Mcp\Tools\Concerns\AsksQuestion;
use App\Services\AiConnector\AnalysisQueries;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('sales_payment_analysis')]
#[Title('판매 · 입금 분석표')]
#[Description('기간 안에 판(또는 매입 · 선적한) 차량을 바이어 · 국가 · 담당자 · 진행 단계 · 월 · 도착항 · 채권 위험 등급 · 구입처 · 브랜드 · 모델로 묶어(둘까지 — 예: 모델 × 담당자), 묶음마다 대수 · 매입가 합과 최저 · 평균 · 최고 · 순수 판매가 합과 최저 · 평균 · 최고 · 매입 후 판매까지 평균 일수 · 받을 돈 · 지금 미수와 입금률 · 선적일 시점 평균 입금률 · 선적 전 완납 비율 · B/L 붙은 차의 입금률 · 완납까지 평균 일수 · 우회 승인 횟수를 돌려줍니다. 내 담당 범위로 제한됩니다. 「바이어가 선적 전에 돈을 잘 내?」·「어느 단계에서 입금률이 높아?」·「바이어 신용도 · 결제 습관」·「국가별 미수」·「○○ 바이어 최근 추이」·「담당자별 비교」·「구입처별로 얼마나 샀어」·「사서 팔기까지 며칠 걸려」 같은 분석 질문에 쓰세요(매입 쪽은 date_basis=purchase_date). 【기간】 사용자가 기간을 말했으면 months(또는 from · to)에 그대로 넣고, 말하지 않았으면 비워 두세요 — 그러면 최근 3개월로 조회되고, 답할 때 「기간을 말씀하지 않아 최근 3개월로 조회했다」고 꼭 알려 주세요(period_note). 한 번에 6개월까지입니다(더 길면 기간을 나눠 여러 번). 달별 추이는 group_by=month, 한 대상의 추이는 buyer/country/salesman 으로 거르고 group_by=month, 두 기준은 then_by 로. 신용도 점수는 ERP 에 없으니 지표로 설명하고 점수를 지어내지 마세요. 사용자가 이 플러그인(커넥터)을 지정한 메시지에서만 씁니다.')]
#[IsReadOnly(true)]
#[IsDestructive(false)]
#[IsIdempotent(true)]
#[IsOpenWorld(false)]
class SalesPaymentAnalysisTool extends Tool
{
    use AsksQuestion;

    public function shouldRegister(Request $request): bool
    {
        $user = $request->user();

        return $user !== null && app(AnalysisQueries::class)->canSee($user);
    }

    public function handle(Request $request, AnalysisQueries $queries): ResponseFactory
    {
        $opt = [];
        foreach (['from', 'to', 'date_basis', 'group_by', 'then_by', 'buyer', 'country', 'salesman', 'model', 'progress'] as $key) {
            $opt[$key] = is_string($request->get($key)) ? $request->get($key) : null;
        }
        $opt['months'] = is_numeric($request->get('months')) ? (int) $request->get('months') : null;
        $data = $queries->analyze($request->user(), $opt);

        return Response::make(Response::text(json_encode($data, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT)))->withStructuredContent($data);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'months' => $schema->integer()->description('지난 몇 개월을 볼지(1~6, 이번 달은 늘 포함). 사용자가 기간을 말하지 않았으면 비워 두세요(기본 3).'),
            'from' => $schema->string()->description('시작일 YYYY-MM-DD(to 와 같이 — months 대신 날짜로 줄 때).'),
            'to' => $schema->string()->description('끝일 YYYY-MM-DD.'),
            'date_basis' => $schema->string()->enum(array_keys(AnalysisQueries::DATE_BASIS))->description('기간을 무슨 날짜로 자를지. 비우면 판매일(sale_date).'),
            'group_by' => $schema->string()->enum(array_keys(AnalysisQueries::GROUPS))->description('묶는 기준. 비우면 바이어(buyer).'),
            'then_by' => $schema->string()->enum(array_keys(AnalysisQueries::GROUPS))->description('두 번째 묶는 기준(선택) — 예: group_by=buyer, then_by=month.'),
            'buyer' => $schema->string()->description('바이어 이름의 일부로 거르기(선택).'),
            'country' => $schema->string()->description('국가 이름의 일부로 거르기(선택).'),
            'salesman' => $schema->string()->description('담당자 이름의 일부로 거르기(선택). 여러 명은 쉼표로 — 예: 「이름1, 이름2」(두 사람 비교는 한 번에 부르고 group_by 나 then_by 를 salesman 으로).'),
            'model' => $schema->string()->description('모델(차종 또는 브랜드)의 일부로 거르기(선택). 여러 개는 쉼표로.'),
            'progress' => $schema->string()->description('진행 단계로 거르기(선택) — 매입중 · 매입완료 · 말소완료 · 판매중 · 판매완료 · 선적중 · 선적완료 · 통관중 · 통관완료 · 거래완료 중 하나.'),
        ] + $this->questionField($schema);
    }
}
