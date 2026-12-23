<?php

declare(strict_types=1);

namespace Escolar\Ai\Conversation;

/** O modelo cadastrado na escola não aceita ferramentas. */
final class ConversationToolsUnsupported extends ConversationException
{
    public const REASON = 'tools_unsupported';

    protected static function summary(): string
    {
        return 'O modelo de IA não aceita ferramentas';
    }
}
