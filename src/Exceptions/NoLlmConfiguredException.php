<?php

declare(strict_types=1);

namespace Escolar\Ai\Exceptions;

use DomainException;
use Escolar\Ai\Support\ResolveSchoolLlm;

/**
 * Fase 9 (governança de IA) — lançada quando NÃO há LLM utilizável para uma
 * ação: a escola não tem `SchoolLlmSetting` default+ativa com provider/model
 * E também não há fallback global válido (provider do agente sem credencial).
 *
 * As Actions/orchestrators capturam e devolvem a mensagem amigável; a UI
 * desabilita os botões de IA via flag `ai_available` (ver
 * {@see ResolveSchoolLlm}).
 */
class NoLlmConfiguredException extends DomainException
{
    public const USER_MESSAGE = 'A IA não está disponível nesta unidade agora. Fale com a equipe EducaEinstein.';

    /** F2 da Resolução CNE/CP 1/2026: a escola está "Sem IA" (ADMIN › perfil da escola › IA / LLM). */
    public const MESSAGE_SCHOOL_WITHOUT_AI = 'Esta unidade está sem IA. Quem liga é a equipe EducaEinstein.';

    /** A escola usa IA própria, mas não há uma cadastrada e ativa com chave. */
    public const MESSAGE_OWN_AI_MISSING = 'Esta unidade usa IA própria, mas ela não está cadastrada ou ativa. Fale com a equipe EducaEinstein.';

    public function __construct(
        public readonly ?int $schoolId,
        public readonly string $agentKey,
        string $message = self::USER_MESSAGE,
    ) {
        parent::__construct($message);
    }
}
