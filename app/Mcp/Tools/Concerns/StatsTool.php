<?php

namespace App\Mcp\Tools\Concerns;

use App\Models\User;
use App\Services\AiConnector\StatsQueries;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Tool;

/**
 * 📊 통계 도구 공통 뼈대 (2026-12-04) — 도구마다 다른 것은 「누가 보나」·「무슨 인자로 무엇을 부르나」뿐이다.
 * 볼 수 없는 사람에게는 도구 목록에도 없다(`shouldRegister`). 권한 판정 자체는 `StatsQueries` → `User::can*()`.
 */
abstract class StatsTool extends Tool
{
    use AsksQuestion;

    abstract protected function allowed(User $user, StatsQueries $queries): bool;

    abstract protected function data(Request $request, StatsQueries $queries): array;

    /** @return array<string, mixed> 도구 고유 인자(question 은 따로 붙는다) */
    protected function fields(JsonSchema $schema): array
    {
        return [];
    }

    public function shouldRegister(Request $request): bool
    {
        $user = $request->user();

        return $user !== null && $this->allowed($user, app(StatsQueries::class));
    }

    public function handle(Request $request, StatsQueries $queries): ResponseFactory
    {
        $data = $this->data($request, $queries);

        return Response::make(Response::text(json_encode($data, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT)))->withStructuredContent($data);
    }

    public function schema(JsonSchema $schema): array
    {
        return $this->fields($schema) + $this->questionField($schema);
    }

    protected function intArg(Request $request, string $key): ?int
    {
        $v = $request->get($key);

        return is_numeric($v) ? (int) $v : null;
    }
}
