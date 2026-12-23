<?php

declare(strict_types=1);

namespace Escolar\Ai\Support;

use Escolar\Ai\Contracts\AiAgentRunner;
use Escolar\Ai\Contracts\AiAgentRunResult;
use Illuminate\JsonSchema\JsonSchemaTypeFactory;
use Laravel\Ai\Ai;
use Laravel\Ai\Contracts\Agent;
use Laravel\Ai\Contracts\HasStructuredOutput;
use Laravel\Ai\Contracts\Providers\TextProvider;
use Laravel\Ai\Enums\Lab;
use Laravel\Ai\Prompts\AgentPrompt;
use Laravel\Ai\Responses\AgentResponse;
use Laravel\Ai\Responses\StructuredAgentResponse;
use RuntimeException;

/**
 * Implementação real do runner sobre o SDK `laravel/ai`. Funciona na 0.11 (PROFESSOR) e na
 * 1.x (APP).
 *
 * A chave da escola nunca entra em `config()` nem no `AiManager`: o provedor é montado a cada
 * chamada pela {@see SchoolAiProviderFactory} e descartado no fim.
 *
 * Todo o acoplamento ao SDK fica aqui — as ações de negócio só conhecem {@see AiAgentRunner}.
 */
class LaravelAiAgentRunner implements AiAgentRunner
{
    public function __construct(private readonly SchoolAiProviderFactory $providers) {}

    public function run(string $agentClass, string $prompt, array $options = []): AiAgentRunResult
    {
        if (! class_exists($agentClass)) {
            throw new \InvalidArgumentException("Agente inexistente: {$agentClass}");
        }

        if (($options['provider'] ?? null) === 'minimax_native') {
            return $this->runMiniMaxNativeChatCompletionV2($agentClass, $prompt, $options);
        }

        return $this->runAgentPrompt($agentClass, $prompt, $options);
    }

    private function runAgentPrompt(string $agentClass, string $prompt, array $options): AiAgentRunResult
    {
        $agent = $agentClass::make();

        $provider = $options['provider'] ?? null;
        $provider = $provider instanceof Lab ? $provider->value : $provider;
        $model = isset($options['model']) && $options['model'] !== '' ? (string) $options['model'] : null;
        $timeout = isset($options['timeout']) ? (int) $options['timeout'] : null;
        $attachments = (array) ($options['attachments'] ?? []);

        $started = hrtime(true);

        // Com provider definido, ele é montado na hora com a chave da escola e usado direto.
        // Sem provider (ou com lista para failover), quem escolhe é o SDK, só com a config da plataforma.
        $response = is_string($provider) && $provider !== ''
            ? $this->promptWith(
                $agent,
                $this->providers->forAgent($provider, $options['credential_override'] ?? null),
                $prompt,
                $attachments,
                $model,
                $timeout,
            )
            : $agent->prompt(
                prompt: $prompt,
                attachments: $attachments,
                provider: is_array($provider) ? $provider : null,
                model: $model,
                timeout: $timeout,
            );

        $latencyMs = (int) ((hrtime(true) - $started) / 1_000_000);

        $structured = $response instanceof StructuredAgentResponse
            ? $response->structured
            : ['text' => $response->text];

        return new AiAgentRunResult(
            provider: $response->meta->provider ?? 'unknown',
            model: $response->meta->model ?? 'unknown',
            // laravel/ai 1.x: inputTokens/outputTokens; 0.x (PROFESSOR): promptTokens/completionTokens.
            tokensInput: $response->usage->inputTokens ?? $response->usage->promptTokens ?? 0,
            tokensOutput: $response->usage->outputTokens ?? $response->usage->completionTokens ?? 0,
            latencyMs: $latencyMs,
            structured: $structured,
            rawText: $response->text,
            metadata: [
                'invocation_id' => $response->invocationId ?? null,
            ],
        );
    }

    /**
     * O mesmo que `$agent->prompt()` faz com um provider só, mas com a instância pronta em
     * vez do nome (o SDK só aceita nome, e resolver por nome guarda a chave no `AiManager`).
     *
     * @param  array<int, mixed>  $attachments
     */
    private function promptWith(
        Agent $agent,
        TextProvider $provider,
        string $prompt,
        array $attachments,
        ?string $model,
        ?int $timeout,
    ): AgentResponse {
        if (Ai::hasFakeGatewayFor($agent)) {
            $provider = $provider->useTextGateway(Ai::fakeGatewayFor($agent));
        }

        // Regras de modelo e tempo do próprio agente (método ou atributo) são protegidas no trait `Promptable`.
        [$model, $timeout] = (function () use ($provider, $model, $timeout): array {
            return [
                $model
                    ?? array_values($this->getProvidersAndModels($provider->name(), null))[0]
                    ?? $this->getDefaultModelFor($provider),
                $this->getTimeout($timeout),
            ];
        })->call($agent);

        return $provider->prompt(new AgentPrompt($agent, $prompt, $attachments, $provider, $model, $timeout));
    }

    /**
     * MiniMax API nativa: POST /v1/text/chatcompletion_v2 (não o modo OpenAI `/v1/chat/completions` nem Responses).
     *
     * @param  array<string, mixed>  $options
     */
    private function runMiniMaxNativeChatCompletionV2(string $agentClass, string $prompt, array $options): AiAgentRunResult
    {
        /** @var array{key?: string, url?: string}|null $credentials */
        $credentials = $options['credential_override'] ?? null;
        $apiKey = is_array($credentials) ? ($credentials['key'] ?? null) : null;
        if (! is_string($apiKey) || $apiKey === '') {
            throw new \InvalidArgumentException(
                'Configure a chave API MiniMax para esta unidade (Integrações → IA) ou no .env.'
            );
        }

        $storedUrl = is_array($credentials) && isset($credentials['url']) && is_string($credentials['url'])
            ? $credentials['url']
            : null;
        $origin = MiniMaxNativeConfig::resolveApiOrigin($storedUrl);

        $model = (string) ($options['model'] ?? '');
        if ($model === '') {
            throw new \InvalidArgumentException('Modelo MiniMax ausente nas opções do agente.');
        }

        $agent = $agentClass::make();
        $instruction = (string) $agent->instructions();
        if ($agent instanceof HasStructuredOutput) {
            $schema = $agent->schema(new JsonSchemaTypeFactory);
            $instruction .= "\n\nDevolva APENAS um único objeto JSON válido (sem markdown, sem texto fora do JSON) "
                ."que obedeça ao seguinte schema:\n"
                .json_encode($schema, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
        }

        $messages = [
            ['role' => 'system', 'content' => $instruction],
            ['role' => 'user', 'content' => $prompt],
        ];

        $started = hrtime(true);
        $client = new MiniMaxNativeTextClient;
        $timeout = isset($options['timeout']) ? (int) $options['timeout'] : 120;
        $result = $client->chatCompletionV2($origin, $apiKey, $model, $messages, max(30, $timeout));
        $latencyMs = (int) ((hrtime(true) - $started) / 1_000_000);

        $raw = $result['content'];
        $structured = $this->decodeStructuredJsonFromMiniMaxAssistantContent($raw);

        return new AiAgentRunResult(
            provider: 'minimax',
            model: $result['model'],
            tokensInput: $result['prompt_tokens'],
            tokensOutput: $result['completion_tokens'],
            latencyMs: $latencyMs,
            structured: $structured,
            rawText: $raw,
            metadata: [],
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function decodeStructuredJsonFromMiniMaxAssistantContent(string $raw): array
    {
        $trimmed = trim($raw);
        if ($trimmed === '') {
            throw new RuntimeException('MiniMax devolveu conteúdo vazio.');
        }

        if (str_starts_with($trimmed, '```')) {
            $trimmed = (string) preg_replace('/^```(?:json)?\s*/i', '', $trimmed);
            $trimmed = (string) preg_replace('/\s*```$/', '', $trimmed);
        }

        $decoded = json_decode($trimmed, true);
        if (json_last_error() !== JSON_ERROR_NONE || ! is_array($decoded)) {
            throw new RuntimeException(
                'MiniMax não devolveu JSON válido para o plano estruturado. Tente reformular a pergunta ou verifique o modelo.'
            );
        }

        return $decoded;
    }
}
