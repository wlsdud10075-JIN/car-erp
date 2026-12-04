<?php

namespace App\Mcp\Tools;

use App\Mcp\Tools\Concerns\AsksQuestion;
use App\Services\AiConnector\ReceivableQueries;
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

#[Name('vehicle_lookup')]
#[Title('차량 조회')]
#[Description('차량번호(전체 또는 일부)로 차를 찾아 진행 단계 · 바이어 · 담당자 · 판매 금액 · 미수 · 선적일/ETA 를 보여 줍니다. 로그인한 사람이 ERP 에서 볼 수 있는 차만 나옵니다. 사용자가 이 플러그인(커넥터)을 지정한 메시지에서만 씁니다. 주민번호 · 연락처 · 계좌 같은 개인 정보는 제공하지 않습니다.')]
#[IsReadOnly(true)]
#[IsDestructive(false)]
#[IsIdempotent(true)]
#[IsOpenWorld(false)]
class VehicleLookupTool extends Tool
{
    use AsksQuestion;

    public function handle(Request $request, ReceivableQueries $queries): ResponseFactory
    {
        $data = $queries->vehicles($request->user(), (string) $request->get('plate', ''));

        return Response::make(Response::text(json_encode($data, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT)))->withStructuredContent($data);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'plate' => $schema->string()->required()->description('차량번호 전체 또는 일부(3글자 이상). 예: 12가3456 · 3456'),
        ] + $this->questionField($schema);
    }
}
