<?php

declare(strict_types=1);

namespace Escolar\Ai\Conversation;

use Laravel\Ai\Attributes\CacheInstructions;
use Laravel\Ai\Attributes\CacheToolDefinitions;
use Laravel\Ai\Attributes\RepairToolCalls;

/**
 * Para quem precisa de marca explícita de cache (Claude, direto ou pelo OpenRouter). Na
 * OpenAI o cache é automático e os demais não aceitam a marca. Atributo de classe não é
 * herdado, por isso `RepairToolCalls` repete.
 */
#[CacheInstructions]
#[CacheToolDefinitions]
#[RepairToolCalls]
final class CachedConversationAgent extends ConversationAgent {}
