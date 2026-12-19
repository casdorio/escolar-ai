<?php

declare(strict_types=1);

namespace Escolar\Ai\Support;

use Closure;

/**
 * Vaga reservada por {@see CostGuard::reserve()} enquanto a chamada ao
 * provedor está em andamento. Liberada uma única vez: no `release()` ou
 * quando o objeto sai de escopo (fim do método, inclusive por exceção).
 */
final class CostReservation
{
    private ?Closure $onRelease;

    public function __construct(?Closure $onRelease)
    {
        $this->onRelease = $onRelease;
    }

    public static function none(): self
    {
        return new self(null);
    }

    public function release(): void
    {
        $release = $this->onRelease;
        $this->onRelease = null;
        if ($release !== null) {
            $release();
        }
    }

    public function __destruct()
    {
        $this->release();
    }
}
