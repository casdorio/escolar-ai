<?php

declare(strict_types=1);

namespace Escolar\Ai\Conversation;

use Closure;
use Escolar\Ai\Support\SchoolAiProviderFactory;
use Laravel\Ai\Gateway\StepResponse;
use Laravel\Ai\Gateway\StepResult;
use Laravel\Ai\Messages\AssistantMessage;
use Laravel\Ai\Messages\Message;
use Laravel\Ai\Messages\ToolResultMessage;
use Laravel\Ai\Messages\UserMessage;
use Laravel\Ai\PendingStep;
use Laravel\Ai\Prompts\AgentPrompt;
use Laravel\Ai\Responses\Data\FinishReason;
use Laravel\Ai\Responses\Data\TextUsage;
use Laravel\Ai\ToolChoice;
use Throwable;

/**
 * Runner real, sobre `laravel/ai` 1.7+ (middleware por passo).
 *
 * O provedor é montado a cada chamada pela {@see SchoolAiProviderFactory} e usado direto,
 * sem registrar nome no SDK. Só entram ferramentas nossas ({@see SafeTool}): nada de busca
 * na web, código, sub-agente ou `RemembersConversations`.
 */
final readonly class LaravelAiConversationRunner implements ConversationRunner
{
    /** Quando os passos acabam e o modelo ainda queria consultar. */
    public const OUT_OF_STEPS = 'Não consegui concluir com as consultas que fiz. Tente uma pergunta mais específica, com a unidade e o período.';

    /**
     * Modelos que "pensam" gastam o limite de saída pensando; sem folga, a resposta vem vazia.
     */
    private const REASONING_MODEL = '~(?:^|/)(?:o\d|gpt-[5-9]|deepseek-r|minimax|qwq|qwen3|magistral|gemini-(?:2\.5|[3-9]))|think|reason~i';

    private const REASONING_HEADROOM = 4000;

    public function __construct(private SchoolAiProviderFactory $providers) {}

    public function run(ConversationRequest $request): ConversationResult
    {
        $started = hrtime(true);
        $spent = new TextUsage;
        $estimated = false;
        $stopped = false;
        $callerError = null;

        $eachStep = function (PendingStep $step, Closure $next) use ($request, &$spent, &$estimated, &$stopped, &$callerError): StepResult {
            $spent = $step->usage;

            try {
                $stopped = $request->shouldStop !== null && ($request->shouldStop)() === true;
            } catch (Throwable $e) {
                $callerError = $e;

                throw $e;
            }

            if ($stopped) {
                return StepResult::stop();
            }

            $result = $next($step->isFinalStep ? $this->answerOnly($step, $request) : $step);
            if (($response = $result->response()) !== null) {
                $estimated = $this->normalize($response, $step) || $estimated;
                $spent = $spent->add($response->usage);
                $this->throwIfMiniMaxError($response, $spent, $estimated);
            }

            return $result;
        };

        try {
            $provider = $this->providers->forConversation($request->provider, $request->credentialOverride);
            $response = $provider->prompt(new AgentPrompt(
                agent: $this->agent($request, $eachStep),
                prompt: $request->prompt,
                attachments: [],
                provider: $provider,
                model: $request->model,
                timeout: $request->timeout,
            ));
        } catch (ConversationException $e) {
            throw $e;
        } catch (Throwable $e) {
            throw $e === $callerError
                ? $e
                : ProviderErrorTranslator::translate($e, $spent->inputTokens, $spent->outputTokens, $estimated);
        }

        $steps = $response->steps->count();
        $text = $stopped ? '' : $this->visibleText($response->text);

        if ($text === '' && ! $stopped) {
            if ($steps < max(1, $request->maxSteps)) {
                throw new ConversationFailed(ConversationFailed::EMPTY, null, null, $spent->inputTokens, $spent->outputTokens, $estimated);
            }
            $text = self::OUT_OF_STEPS;
        }

        return new ConversationResult(
            text: $text,
            tokensInput: $response->usage->inputTokens,
            tokensOutput: $response->usage->outputTokens,
            provider: $request->provider === 'minimax_native' ? 'minimax' : $request->provider,
            model: $request->model,
            latencyMs: (int) ((hrtime(true) - $started) / 1_000_000),
            stopped: $stopped,
            steps: $steps,
            invocationId: $response->invocationId,
            usageEstimated: $estimated,
        );
    }

    private function agent(ConversationRequest $request, Closure $eachStep): ConversationAgent
    {
        $class = $request->provider === 'anthropic'
            || ($request->provider === 'openrouter' && str_starts_with(strtolower($request->model), 'anthropic/'))
                ? CachedConversationAgent::class
                : ConversationAgent::class;

        $thinks = $request->provider === 'minimax_native' || preg_match(self::REASONING_MODEL, $request->model) === 1;

        return new $class(
            $request->instructions,
            array_map(
                static fn (array $m): Message => $m['role'] === 'assistant'
                    ? new AssistantMessage($m['content'])
                    : new UserMessage($m['content']),
                $request->messages,
            ),
            SafeTool::wrapAll($request->tools),
            max(1, $request->maxSteps),
            $request->maxOutputTokens + ($thinks ? self::REASONING_HEADROOM : 0),
            $eachStep,
        );
    }

    /** Último passo: o modelo tem de responder com o que já consultou. */
    private function answerOnly(PendingStep $step, ConversationRequest $request): PendingStep
    {
        if ($step->tools === []) {
            return $step;
        }

        // O Ollama não tem `tool_choice`; nos demais a lista fica, porque o histórico cita as ferramentas.
        return $request->provider === 'ollama'
            ? $step->withTools([])
            : $step->withToolChoice(ToolChoice::none);
    }

    /**
     * Servidor compatível com a OpenAI costuma omitir `finish_reason` e `usage`.
     *
     * @return bool o uso deste passo foi estimado
     */
    private function normalize(StepResponse $response, PendingStep $step): bool
    {
        if ($response->toolCalls !== [] && $response->finishReason === FinishReason::Unknown) {
            $response->finishReason = FinishReason::ToolCalls;
        }

        // Sem `usage` o gasto seria zero e o teto da escola nunca valeria: estima 4 caracteres por token.
        if ($response->usage->inputTokens === 0 && $response->usage->outputTokens === 0) {
            $output = $response->text.json_encode(array_map(fn ($call): array => $call->arguments, $response->toolCalls));
            $response->usage = new TextUsage(
                intdiv($this->sentLength($step), 4) + 1,
                intdiv(strlen($output), 4) + 1,
            );

            return true;
        }

        return false;
    }

    private function sentLength(PendingStep $step): int
    {
        $length = strlen((string) $step->instructions);
        foreach ($step->messages as $message) {
            $length += strlen((string) $message->content);
            if ($message instanceof ToolResultMessage) {
                foreach ($message->toolResults as $result) {
                    $length += strlen($result->text());
                }
            }
        }

        return $length;
    }

    private function throwIfMiniMaxError(StepResponse $response, TextUsage $spent, bool $estimated): void
    {
        $error = ProviderErrorTranslator::classifyMiniMax((int) $response->raw?->json('base_resp.status_code', 0));
        if ($error !== null) {
            [$class, $reason] = $error;

            throw new $class($reason, null, null, $spent->inputTokens, $spent->outputTokens, $estimated);
        }
    }

    /** Alguns modelos abertos mandam o raciocínio dentro do texto, entre `<think>`. */
    private function visibleText(string $text): string
    {
        $text = (string) preg_replace('~<think>.*?(?:</think>|\z)~is', '', $text);
        $orphan = stripos($text, '</think>');

        return trim($orphan === false ? $text : substr($text, $orphan + strlen('</think>')));
    }
}
