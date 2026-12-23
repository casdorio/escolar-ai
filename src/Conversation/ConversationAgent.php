<?php

declare(strict_types=1);

namespace Escolar\Ai\Conversation;

use Closure;
use Laravel\Ai\Attributes\RepairToolCalls;
use Laravel\Ai\Contracts\Agent;
use Laravel\Ai\Contracts\Conversational;
use Laravel\Ai\Contracts\HasMiddleware;
use Laravel\Ai\Contracts\HasTools;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Messages\Message;
use Laravel\Ai\Promptable;

/**
 * Agente interno do runner. `RepairToolCalls`: ferramenta inventada pelo modelo volta
 * como "não existe" em vez de derrubar a conversa.
 */
#[RepairToolCalls]
class ConversationAgent implements Agent, Conversational, HasMiddleware, HasTools
{
    use Promptable;

    /**
     * @param  list<Message>  $history
     * @param  list<Tool>  $toolset
     */
    public function __construct(
        private readonly string $instructionText,
        private readonly array $history,
        private readonly array $toolset,
        private readonly int $stepLimit,
        private readonly int $outputLimit,
        private readonly Closure $eachStep,
    ) {}

    public function instructions(): string
    {
        return $this->instructionText;
    }

    public function messages(): iterable
    {
        return $this->history;
    }

    public function tools(): iterable
    {
        return $this->toolset;
    }

    /** @return list<Closure> */
    public function middleware(): array
    {
        return [$this->eachStep];
    }

    public function maxSteps(): int
    {
        return $this->stepLimit;
    }

    public function maxTokens(): int
    {
        return $this->outputLimit;
    }
}
