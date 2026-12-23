<?php

declare(strict_types=1);

namespace Escolar\Ai\Conversation;

/**
 * Conversa com ferramentas: vai e volta com o modelo até ele responder em texto.
 *
 * Implementações: {@see LaravelAiConversationRunner} (real) e
 * {@see FakeConversationRunner} (testes).
 */
interface ConversationRunner
{
    /**
     * @throws ConversationUnavailable provedor fora do ar, sem conexão ou no limite
     * @throws ConversationToolsUnsupported o modelo da escola não aceita ferramentas
     * @throws ConversationFailed qualquer outra falha
     */
    public function run(ConversationRequest $request): ConversationResult;
}
