<?php

declare(strict_types=1);

namespace Escolar\Ai\Exceptions;

use DomainException;

/**
 * Lançada antes de chamar o provider quando a escola (ou a rede) passou do
 * teto de custo — diário ou mensal — decidido pelo
 * {@see \Escolar\Ai\Support\CostGuard}.
 */
class AiCostLimitExceeded extends DomainException
{
    public const DAILY = 'daily';

    public const MONTHLY = 'monthly';

    /** A trava do limite não respondeu a tempo: fecha por padrão. */
    public const BUSY = 'busy';

    public function __construct(
        /** Id do tenant: ULID em texto nos apps (aceita int por compatibilidade). */
        public readonly int|string|null $tenantId,
        public readonly float $usedUsd,
        public readonly float $limitUsd,
        public readonly string $action,
        public readonly string $period = self::DAILY,
        public readonly ?int $schoolId = null,
    ) {
        $who = ($tenantId !== null ? (string) $tenantId : '(global)')
            .($schoolId !== null ? ", escola {$schoolId}" : '');

        parent::__construct(match ($period) {
            self::MONTHLY => sprintf(
                'Limite mensal de custo de IA excedido para tenant %s na ação "%s": usado US$ %.4f, limite US$ %.4f.',
                $who, $action, $usedUsd, $limitUsd,
            ),
            self::BUSY => sprintf(
                'Limite de custo de IA não pôde ser conferido agora para tenant %s na ação "%s". Tente de novo em instantes.',
                $who, $action,
            ),
            default => sprintf(
                'Limite diário de custo de IA excedido para tenant %s na ação "%s": usado US$ %.4f, limite US$ %.4f.',
                $who, $action, $usedUsd, $limitUsd,
            ),
        });
    }
}
