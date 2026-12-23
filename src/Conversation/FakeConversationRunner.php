<?php

declare(strict_types=1);

namespace Escolar\Ai\Conversation;

use Laravel\Ai\Tools\Request;
use LogicException;
use Throwable;

/**
 * Runner de teste: segue uma fila de roteiros e executa de verdade as ferramentas
 * recebidas, com a mesma proteção de erro do runner real ({@see SafeTool}).
 *
 *     $fake = new FakeConversationRunner;
 *     $fake->push(
 *         text: fn (array $retornos) => "Total: {$retornos[0]}",
 *         calls: [['previsao_recebimento', ['mes' => '2027-01']]],
 *     );
 *     $this->app->instance(ConversationRunner::class, $fake);
 */
final class FakeConversationRunner implements ConversationRunner
{
    /** @var list<ConversationRequest> */
    public array $requests = [];

    /** @var list<string> retornos das ferramentas, de todas as execuções, na ordem */
    public array $toolOutputs = [];

    /** @var list<array{text: mixed, calls: list<array{0: string, 1: array<string, mixed>}>}|Throwable> */
    private array $scripts = [];

    /**
     * @param  string|callable(list<string>): string  $text
     * @param  list<array{0: string, 1: array<string, mixed>}>  $calls
     */
    public function push(string|callable $text, array $calls = []): self
    {
        $this->scripts[] = ['text' => $text, 'calls' => $calls];

        return $this;
    }

    /** Próxima execução falha com esta exceção. */
    public function pushFailure(Throwable $exception): self
    {
        $this->scripts[] = $exception;

        return $this;
    }

    public function run(ConversationRequest $request): ConversationResult
    {
        $this->requests[] = $request;

        $script = array_shift($this->scripts)
            ?? throw new LogicException('FakeConversationRunner sem roteiro: chame push() antes de cada execução.');

        if ($script instanceof Throwable) {
            throw $script;
        }

        if ($this->shouldStop($request)) {
            return $this->result($request, '', steps: 0, stopped: true);
        }

        $outputs = [];
        foreach ($script['calls'] as [$name, $arguments]) {
            $this->toolOutputs[] = $outputs[] = $this->callTool($request, $name, $arguments);
        }

        if ($script['calls'] !== [] && $this->shouldStop($request)) {
            return $this->result($request, '', steps: 1, stopped: true);
        }

        // Texto como "date" também é callable: string é sempre texto.
        $text = is_string($script['text']) ? $script['text'] : (string) $script['text']($outputs);

        return $this->result($request, $text, steps: $script['calls'] === [] ? 1 : 2);
    }

    /** @param  array<string, mixed>  $arguments */
    private function callTool(ConversationRequest $request, string $name, array $arguments): string
    {
        foreach (SafeTool::wrapAll($request->tools) as $tool) {
            if ($tool->name() === $name) {
                return (string) $tool->handle(new Request($arguments, 'call_fake_'.count($this->toolOutputs)));
            }
        }

        throw new LogicException("FakeConversationRunner: a ferramenta [{$name}] não foi enviada na conversa.");
    }

    private function shouldStop(ConversationRequest $request): bool
    {
        return $request->shouldStop !== null && ($request->shouldStop)() === true;
    }

    private function result(ConversationRequest $request, string $text, int $steps, bool $stopped = false): ConversationResult
    {
        return new ConversationResult(
            text: $text,
            tokensInput: $steps * 100,
            tokensOutput: $steps * 20,
            provider: $request->provider,
            model: $request->model,
            latencyMs: 1,
            stopped: $stopped,
            steps: $steps,
            invocationId: 'fake-'.count($this->requests),
        );
    }
}
