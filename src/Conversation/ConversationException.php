<?php

declare(strict_types=1);

namespace Escolar\Ai\Conversation;

use RuntimeException;

/**
 * Falha de conversa que pode ser registrada em log: traz só código, status HTTP e
 * a classe do erro original. A exceção do provedor NUNCA vai como `previous`: o
 * texto dela carrega trecho da resposta (e, em alguns provedores, da pergunta).
 */
abstract class ConversationException extends RuntimeException
{
    final public function __construct(
        public readonly string $reason,
        public readonly ?int $status = null,
        public readonly ?string $causeClass = null,
        /** Tokens já gastos em passos anteriores ao erro (para `ai_calls`). */
        public readonly int $tokensInput = 0,
        public readonly int $tokensOutput = 0,
        public readonly bool $usageEstimated = false,
    ) {
        parent::__construct(sprintf(
            '%s: %s%s',
            static::summary(),
            $reason,
            $status !== null ? " (HTTP {$status})" : '',
        ));
    }

    abstract protected static function summary(): string;
}
