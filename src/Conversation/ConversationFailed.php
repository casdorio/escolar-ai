<?php

declare(strict_types=1);

namespace Escolar\Ai\Conversation;

/** Falha que não se resolve tentando de novo. */
final class ConversationFailed extends ConversationException
{
    public const INVALID_KEY = 'invalid_key';

    public const NO_CREDITS = 'no_credits';

    public const REJECTED = 'rejected';

    public const EMPTY = 'empty';

    public const CONFIGURATION = 'configuration';

    public const UNEXPECTED = 'unexpected';

    protected static function summary(): string
    {
        return 'Falha na conversa com a IA';
    }
}
