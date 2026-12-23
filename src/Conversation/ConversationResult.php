<?php

declare(strict_types=1);

namespace Escolar\Ai\Conversation;

final readonly class ConversationResult
{
    /**
     * @param  int  $tokensInput  soma de todos os passos, já com o que veio do cache
     * @param  bool  $stopped  `shouldStop` mandou parar; `text` pode vir vazio
     */
    public function __construct(
        public string $text,
        public int $tokensInput,
        public int $tokensOutput,
        public string $provider,
        public string $model,
        public int $latencyMs,
        public bool $stopped = false,
        public int $steps = 1,
        public ?string $invocationId = null,
        /** O provedor não informou o uso em algum passo: os tokens são estimativa. */
        public bool $usageEstimated = false,
    ) {}
}
