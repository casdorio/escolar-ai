<?php

declare(strict_types=1);

namespace Escolar\Ai\Support;

use Escolar\Ai\Exceptions\NoLlmConfiguredException;
use Escolar\TenantMigrations\Ai\SchoolAiFeatures;

/**
 * Fase 9 (governança de IA) — gateway único de resolução de LLM por escola.
 *
 * Recebe `schoolId` + `agentKey` (chave em `ai_calls.agents.*`) e devolve
 * provider/model/credenciais já resolvidos, embrulhando o
 * {@see SchoolLlmConfigResolver}. É o ÚNICO ponto que combina "defaults do
 * agente (`ai_calls`)" + "override por escola (`school_llm_settings`)": todos
 * os pontos de IA (Actions, orchestrators, OCR) passam por aqui, em vez de ler
 * `config('ai_calls.agents.X...')` direto e ignorar a LLM default da unidade.
 *
 * Quando não há LLM utilizável (sem cadastro na escola E sem credencial global
 * para o provider do agente), {@see forAgent()} lança
 * {@see NoLlmConfiguredException}. {@see isAvailable()} faz a mesma checagem
 * sem lançar — usado para a flag `ai_available` na UI.
 *
 * F2 da Resolução CNE/CP 1/2026: a escola escolhe qual IA usa (`schools.ai_provider_mode`,
 * lido pela regra única {@see SchoolAiFeatures} do escolar-tenant-migrations):
 * - `none`     → nenhuma chamada (lança {@see NoLlmConfiguredException});
 * - `platform` → só a IA da plataforma (config global), ignorando o cadastro da escola;
 * - `own`      → só a IA cadastrada pela escola, com a chave dela; nunca cai na da plataforma.
 * Sem escola (`schoolId` null) continua a IA da plataforma: é chamada da própria plataforma,
 * e as funções de escola já são barradas antes pela regra de função ligada.
 */
final readonly class ResolveSchoolLlm
{
    public function __construct(
        private SchoolLlmConfigResolver $resolver,
    ) {}

    /**
     * Provider/model/credential_override prontos para o `AiAgentRunner`.
     *
     * @return array{provider: string, model: string, credential_override: ?array{key?: string, url?: string}}
     *
     * @throws NoLlmConfiguredException quando não há LLM utilizável.
     */
    public function forAgent(?int $schoolId, string $agentKey): array
    {
        $mode = $this->modeOf($schoolId);

        if ($mode === 'none') {
            throw new NoLlmConfiguredException($schoolId, $agentKey, NoLlmConfiguredException::MESSAGE_SCHOOL_WITHOUT_AI);
        }

        if ($mode === 'own') {
            $own = $this->ownFor((int) $schoolId);
            if ($own === null) {
                throw new NoLlmConfiguredException($schoolId, $agentKey, NoLlmConfiguredException::MESSAGE_OWN_AI_MISSING);
            }

            return $own;
        }

        $resolved = $this->platformFor($agentKey);

        if (! $this->hasUsableCredentials($resolved)) {
            throw new NoLlmConfiguredException($schoolId, $agentKey);
        }

        return $resolved;
    }

    /**
     * Há LLM utilizável para esta escola/ação? (não lança — para flags de UI).
     */
    public function isAvailable(?int $schoolId, string $agentKey): bool
    {
        return match ($this->modeOf($schoolId)) {
            'none' => false,
            'own' => $this->ownFor((int) $schoolId) !== null,
            default => $this->hasUsableCredentials($this->platformFor($agentKey)),
        };
    }

    /**
     * Limite diário de custo (USD) — passthrough do resolver, para que os
     * consumidores dependam apenas do gateway (single entry de governança).
     */
    public function dailyCostLimitUsd(int|string|null $tenantId, ?int $schoolId): float
    {
        return $this->resolver->dailyCostLimitUsd($tenantId, $schoolId);
    }

    /**
     * Flag geral de "há IA utilizável" para a UI (item 88): a escola tem uma
     * LLM default+ativa cadastrada, OU o provider default global tem credencial.
     * Não é por-agente (decisão fina fica no {@see forAgent()}); serve para
     * desabilitar/avisar botões de IA quando não há nada configurado.
     */
    public function isAnyAvailable(?int $schoolId): bool
    {
        $mode = $this->modeOf($schoolId);
        if ($mode === 'none') {
            return false;
        }
        if ($mode === 'own') {
            return $this->resolver->ownRunnerOptions((int) $schoolId) !== null;
        }

        $defaultProvider = (string) config('ai.default', 'openai');
        $key = config("ai.providers.{$defaultProvider}.key");

        return is_string($key) && trim($key) !== '';
    }

    /**
     * Modo da escola: `none` | `platform` | `own`; `null` = sem escola (chamada da plataforma).
     * Sem o escolar-tenant-migrations carregado não há como saber: `none` (lado seguro).
     */
    private function modeOf(?int $schoolId): ?string
    {
        if ($schoolId === null || $schoolId <= 0) {
            return null;
        }

        if (! class_exists(SchoolAiFeatures::class)) {
            return 'none';
        }

        return (new SchoolAiFeatures)->providerMode($schoolId)->value;
    }

    /**
     * IA própria da escola, já com o modelo; `null` se não há uma utilizável.
     *
     * @return array{provider: string, model: string, credential_override: ?array{key?: string, url?: string}}|null
     */
    private function ownFor(int $schoolId): ?array
    {
        $own = $this->resolver->ownRunnerOptions($schoolId);

        return $own !== null && trim($own['model']) !== '' ? $own : null;
    }

    /**
     * IA da plataforma para a ação (defaults do agente em `ai_calls` + config global).
     *
     * @return array{provider: string, model: string, credential_override: ?array{key?: string, url?: string}}
     */
    private function platformFor(string $agentKey): array
    {
        $defaultProvider = (string) config(
            "ai_calls.agents.{$agentKey}.provider",
            (string) config('ai.default', 'openai')
        );
        $defaultModel = (string) config("ai_calls.agents.{$agentKey}.model", '');

        return $this->resolver->resolveForAgent(null, $defaultProvider, $defaultModel);
    }

    /**
     * Credencial utilizável = override da escola traz `key`, OU o provider
     * (runtime) tem chave no config global (`ai.providers.{provider}.key`).
     * Sem nenhuma das duas, não há como chamar o provider.
     *
     * @param  array{provider: string, model: string, credential_override: ?array{key?: string, url?: string}}  $resolved
     */
    private function hasUsableCredentials(array $resolved): bool
    {
        if (trim($resolved['model']) === '') {
            return false;
        }

        $override = $resolved['credential_override'];
        if (is_array($override) && isset($override['key']) && trim((string) $override['key']) !== '') {
            return true;
        }

        $globalKey = config("ai.providers.{$resolved['provider']}.key");

        return is_string($globalKey) && trim($globalKey) !== '';
    }
}
