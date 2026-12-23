<?php

declare(strict_types=1);

namespace Escolar\Ai\Conversation;

/** Provedor fora do ar, sem conexão ou no limite de uso. Vale tentar de novo depois. */
final class ConversationUnavailable extends ConversationException
{
    public const RATE_LIMITED = 'rate_limited';

    public const OVERLOADED = 'overloaded';

    public const CONNECTION = 'connection';

    /** Não respondeu no prazo. Repetir na hora costuma só gastar outro prazo inteiro. */
    public const TIMEOUT = 'timeout';

    protected static function summary(): string
    {
        return 'Provedor de IA indisponível';
    }
}
