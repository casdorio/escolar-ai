<?php

declare(strict_types=1);

namespace Escolar\Ai\Support;

use Carbon\CarbonImmutable;
use Escolar\Ai\Exceptions\AiCostLimitExceeded;
use Escolar\Ai\Models\AiCall;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;

/**
 * Limite de custo de IA — único lugar que decide se uma chamada pode ir ao
 * provedor (auditoria 19/12, F-H). Antes havia uma cópia do guard em cada
 * Action, com limite diário por rede, `ai_calls.tenants` nunca preenchido e
 * nenhuma trava: N chamadas simultâneas passavam todas pela mesma folga.
 *
 * Regras (todas por **escola** quando ela é conhecida; senão pela rede):
 *  - teto **mensal** (mês corrente): `ai_calls.tenants.<tenant>.schools.<school_id>.monthly_limit_usd`
 *    → `ai_calls.tenants.<tenant>.monthly_limit_usd` → `ai_calls.cost_guard.default_monthly_limit_usd`
 *    (o id da escola só é único dentro da rede, por isso a chave passa pelo tenant);
 *  - teto **diário** (contra rajada): `ai_calls.agents.<ação>.daily_limit_usd`
 *    → limite diário da IA da escola (ADMIN, `school_llm_settings.daily_cost_limit_usd`)
 *    → `ai_calls.cost_guard.default_daily_limit_usd`.
 *
 * Trava atômica: o confere-e-reserva roda sob `Cache::lock` da escola e cada
 * chamada em andamento conta `cost_guard.inflight_reserve_usd` até terminar
 * ({@see CostReservation}). Assim, perto do teto, só passam as chamadas que
 * cabem — e não todas as que chegaram juntas.
 */
class CostGuard
{
    private const LOCK_SECONDS = 10;

    private const LOCK_WAIT_SECONDS = 5;

    /** Reserva órfã (processo morto) some sozinha depois disso. */
    private const INFLIGHT_TTL_SECONDS = 600;

    public function __construct(
        private readonly SchoolLlmConfigResolver $limits,
    ) {}

    public function enabled(): bool
    {
        return (bool) config('ai_calls.cost_guard.enabled', true);
    }

    /**
     * Confere os tetos e reserva a chamada. Guarde o retorno numa variável
     * até a chamada ao provedor terminar: a reserva é liberada no
     * `release()` ou quando o objeto sai de escopo.
     *
     * `$dailyLimitUsd` substitui o teto diário quando o chamador tem um
     * próprio da escola (ex.: "custo máximo por rodada" do monitoramento de risco).
     *
     * @throws AiCostLimitExceeded
     */
    public function reserve(
        string $action,
        int|string|null $tenantId,
        ?int $schoolId = null,
        ?float $dailyLimitUsd = null,
    ): CostReservation
    {
        if (! $this->enabled()) {
            return CostReservation::none();
        }

        $tenantId = $this->tenantKey($tenantId);
        $schoolId = $schoolId !== null && $schoolId > 0 ? $schoolId : null;
        $scope = ($tenantId ?? 'global').':'.($schoolId ?? 'rede');

        try {
            return Cache::lock('ai-cost-guard:'.$scope, self::LOCK_SECONDS)->block(
                self::LOCK_WAIT_SECONDS,
                function () use ($action, $tenantId, $schoolId, $scope, $dailyLimitUsd): CostReservation {
                    $inflight = $this->inflight($scope);
                    $reserved = $inflight * $this->reservePerCall();

                    $now = CarbonImmutable::now();
                    $this->assertWithin(
                        $this->spent($tenantId, $schoolId, $now->startOfMonth(), $now->endOfMonth()) + $reserved,
                        $this->monthlyLimit($tenantId, $schoolId),
                        AiCostLimitExceeded::MONTHLY,
                        $action,
                        $tenantId,
                        $schoolId,
                    );
                    $this->assertWithin(
                        $this->spent($tenantId, $schoolId, $now->startOfDay(), $now->endOfDay()) + $reserved,
                        $dailyLimitUsd ?? $this->dailyLimit($action, $tenantId, $schoolId),
                        AiCostLimitExceeded::DAILY,
                        $action,
                        $tenantId,
                        $schoolId,
                    );

                    $this->setInflight($scope, $inflight + 1);

                    return new CostReservation(fn () => $this->releaseOne($scope));
                },
            );
        } catch (LockTimeoutException) {
            // Fecha por padrão: sem conseguir conferir, não gasta.
            throw new AiCostLimitExceeded(
                tenantId: $tenantId,
                usedUsd: 0.0,
                limitUsd: 0.0,
                action: $action,
                period: AiCostLimitExceeded::BUSY,
                schoolId: $schoolId,
            );
        }
    }

    /**
     * Só confere (sem reservar) — para quem quer saber antes de enfileirar.
     */
    public function exceeded(string $action, int|string|null $tenantId, ?int $schoolId = null): bool
    {
        try {
            $this->reserve($action, $tenantId, $schoolId)->release();

            return false;
        } catch (AiCostLimitExceeded) {
            return true;
        }
    }

    public function monthlyLimit(?string $tenantId, ?int $schoolId): float
    {
        $tenant = $tenantId !== null ? config('ai_calls.tenants.'.$tenantId) : null;
        $tenant = is_array($tenant) ? $tenant : [];
        $school = $schoolId !== null ? ($tenant['schools'][$schoolId]['monthly_limit_usd'] ?? null) : null;

        return (float) ($school
            ?? $tenant['monthly_limit_usd']
            ?? config('ai_calls.cost_guard.default_monthly_limit_usd', 150.0));
    }

    public function dailyLimit(string $action, int|string|null $tenantId, ?int $schoolId): float
    {
        $agent = config("ai_calls.agents.{$action}.daily_limit_usd");
        if (is_numeric($agent)) {
            return (float) $agent;
        }

        return $this->limits->dailyCostLimitUsd($tenantId, $schoolId);
    }

    /**
     * Gasto registrado em `ai_calls` da escola (ou da rede, sem escola) no período.
     */
    public function spent(?string $tenantId, ?int $schoolId, CarbonImmutable $from, CarbonImmutable $to): float
    {
        return (float) AiCall::query()
            ->when(
                $tenantId !== null,
                fn ($q) => $q->where('tenant_id', $tenantId),
                fn ($q) => $q->whereNull('tenant_id'),
            )
            ->when($schoolId !== null, fn ($q) => $q->where('school_id', $schoolId))
            ->whereBetween('created_at', [$from, $to])
            ->sum('cost_usd');
    }

    private function assertWithin(
        float $used,
        float $limit,
        string $period,
        string $action,
        ?string $tenantId,
        ?int $schoolId,
    ): void {
        if ($used >= $limit) {
            throw new AiCostLimitExceeded(
                tenantId: $tenantId,
                usedUsd: $used,
                limitUsd: $limit,
                action: $action,
                period: $period,
                schoolId: $schoolId,
            );
        }
    }

    private function reservePerCall(): float
    {
        return max(0.0, (float) config('ai_calls.cost_guard.inflight_reserve_usd', 0.05));
    }

    private function inflight(string $scope): int
    {
        return max(0, (int) Cache::get('ai-cost-guard:inflight:'.$scope, 0));
    }

    private function setInflight(string $scope, int $count): void
    {
        Cache::put('ai-cost-guard:inflight:'.$scope, max(0, $count), self::INFLIGHT_TTL_SECONDS);
    }

    private function releaseOne(string $scope): void
    {
        try {
            Cache::lock('ai-cost-guard:'.$scope, self::LOCK_SECONDS)->block(
                self::LOCK_WAIT_SECONDS,
                fn () => $this->setInflight($scope, $this->inflight($scope) - 1),
            );
        } catch (LockTimeoutException) {
            // A reserva expira sozinha pelo TTL.
        }
    }

    private function tenantKey(int|string|null $tenantId): ?string
    {
        if ($tenantId !== null && (string) $tenantId !== '') {
            return (string) $tenantId;
        }
        if (! function_exists('tenant')) {
            return null;
        }
        $id = tenant('id');

        return $id !== null ? (string) $id : null;
    }
}
