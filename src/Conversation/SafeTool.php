<?php

declare(strict_types=1);

namespace Escolar\Ai\Conversation;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Database\QueryException;
use Illuminate\Validation\ValidationException;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Tools\Request;
use Laravel\Ai\Tools\ToolNameResolver;
use RuntimeException;
use Stringable;
use Throwable;

/**
 * O SDK devolve ao modelo a mensagem crua da exceção de uma ferramenta ("The tool
 * call failed: SQLSTATE… values (…)") e também a da validação. Aqui o erro é
 * reportado e o modelo só recebe uma frase neutra.
 */
final readonly class SafeTool implements Tool
{
    public const FAILURE = '{"erro":"Consulta indisponível agora. Não invente o resultado."}';

    public function __construct(private Tool $tool) {}

    /**
     * @param  iterable<Tool>  $tools
     * @return list<self>
     */
    public static function wrapAll(iterable $tools): array
    {
        $wrapped = [];
        foreach ($tools as $tool) {
            // Tipado de propósito: ferramenta do provedor (busca na web, código) e sub-agente não são `Tool`.
            $wrapped[] = $tool instanceof self ? $tool : new self($tool);
        }

        return $wrapped;
    }

    public function name(): string
    {
        return ToolNameResolver::resolve($this->tool);
    }

    public function description(): Stringable|string
    {
        return $this->tool->description();
    }

    public function handle(Request $request): Stringable|string
    {
        try {
            return (string) $this->tool->handle($request);
        } catch (ValidationException $e) {
            // Só o nome dos campos, para o modelo corrigir o pedido.
            return (string) json_encode(['erro' => 'Pedido inválido.', 'campos' => array_keys($e->errors())], JSON_UNESCAPED_UNICODE);
        } catch (Throwable $e) {
            report($e instanceof QueryException ? $this->withoutValues($e) : $e);

            return self::FAILURE;
        }
    }

    /** A mensagem do erro de banco traz os valores da consulta (nomes, por exemplo): o log fica com o SQL sem eles. */
    private function withoutValues(QueryException $e): RuntimeException
    {
        return new RuntimeException(sprintf('Ferramenta [%s]: erro de banco %s em: %s', $this->name(), $e->getCode(), $e->getSql()));
    }

    public function schema(JsonSchema $schema): array
    {
        return $this->tool->schema($schema);
    }
}
