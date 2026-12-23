<?php

declare(strict_types=1);

namespace Escolar\Ai\Conversation;

use Closure;
use Laravel\Ai\Contracts\Tool;

final readonly class ConversationRequest
{
    /**
     * @param  list<array{role: 'user'|'assistant', content: string}>  $messages  histórico, da mais antiga à mais nova
     * @param  list<Tool>  $tools
     * @param  string  $provider  valor devolvido por `ResolveSchoolLlm` (inclui `minimax_native`)
     * @param  ?array{key?: string, url?: string}  $credentialOverride
     * @param  int  $maxSteps  chamadas ao modelo, contando a da resposta final
     * @param  (Closure(): bool)|null  $shouldStop  conferido antes de cada chamada ao modelo
     */
    public function __construct(
        public string $instructions,
        public array $messages,
        public string $prompt,
        public array $tools,
        public string $provider,
        public string $model,
        #[\SensitiveParameter] public ?array $credentialOverride = null,
        public int $maxSteps = 6,
        public int $maxOutputTokens = 1500,
        public int $timeout = 60,
        public ?Closure $shouldStop = null,
    ) {}
}
