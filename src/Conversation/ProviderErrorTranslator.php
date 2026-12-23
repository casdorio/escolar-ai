<?php

declare(strict_types=1);

namespace Escolar\Ai\Conversation;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use InvalidArgumentException;
use Laravel\Ai\Exceptions\InsufficientCreditsException;
use Laravel\Ai\Exceptions\InvalidApiKeyException;
use Laravel\Ai\Exceptions\ProviderConnectionException;
use Laravel\Ai\Exceptions\ProviderOverloadedException;
use Laravel\Ai\Exceptions\RateLimitedException;
use Throwable;

/**
 * Erro do provedor → exceção nossa. O texto do provedor é lido só para classificar e é
 * descartado: não vai para mensagem, log nem `previous`.
 */
final class ProviderErrorTranslator
{
    /**
     * Frases com que cada provedor recusa ferramentas:
     *  - OpenRouter (404): "No endpoints found that support tool use."
     *  - Ollama (400): "… does not support tools"
     *  - Groq (400): "`tool calling` is not supported with this model"
     *  - vLLM (400): "\"auto\" tool choice requires --enable-auto-tool-choice …"
     *  - Mistral/Gemini: "Function calling is not enabled for this model"
     *  - OpenAI e compatíveis: "Unsupported parameter: 'tools' is not supported with this model",
     *    "This model does not support function calling"
     * `tool_choice` recusado sozinho não conta: é o parâmetro, não a ferramenta.
     */
    private const TOOLS_UNSUPPORTED = '~no endpoints found that support tool use'
        .'|tool choice requires --enable-auto-tool-choice'
        .'|\b(?:tools?|functions?)(?:[ _-](?:use|calls?|calling))?[\'"`\\\\]*\s+(?:is|are)\s+not\s+(?:currently\s+)?(?:supported|enabled|available)'
        .'|(?:not|n\'t)\s+(?:currently\s+)?support\s+(?:the\s+)?(?:use\s+of\s+)?[\'"`\\\\]*(?:tools?|functions?)\b(?!_)~i';

    public static function translate(Throwable $e, int $tokensInput = 0, int $tokensOutput = 0, bool $usageEstimated = false): ConversationException
    {
        [$class, $reason, $status] = self::classify($e);

        return new $class($reason, $status, $e::class, $tokensInput, $tokensOutput, $usageEstimated);
    }

    /**
     * MiniMax responde HTTP 200 com o erro em `base_resp`.
     *
     * @return ?array{class-string<ConversationException>, string}
     */
    public static function classifyMiniMax(int $code): ?array
    {
        return match ($code) {
            0 => null,
            1002, 1039, 1041 => [ConversationUnavailable::class, ConversationUnavailable::RATE_LIMITED],
            1001 => [ConversationUnavailable::class, ConversationUnavailable::TIMEOUT],
            1000, 1013, 1024, 1033 => [ConversationUnavailable::class, ConversationUnavailable::OVERLOADED],
            1004, 2049 => [ConversationFailed::class, ConversationFailed::INVALID_KEY],
            1008 => [ConversationFailed::class, ConversationFailed::NO_CREDITS],
            default => [ConversationFailed::class, ConversationFailed::REJECTED],
        };
    }

    /** @return array{class-string<ConversationException>, string, ?int} */
    private static function classify(Throwable $e): array
    {
        $http = $e instanceof RequestException ? $e : $e->getPrevious();
        $response = $http instanceof RequestException ? $http->response : null;
        $status = $response?->status();
        $said = substr($response !== null ? $response->body() : $e->getMessage(), 0, 4000);

        if (preg_match(self::TOOLS_UNSUPPORTED, $said) === 1) {
            return [ConversationToolsUnsupported::class, ConversationToolsUnsupported::REASON, $status];
        }

        // Alguns provedores devolvem 200 com o código do erro no corpo ("… Error: [429] …").
        if ($response === null && preg_match('/Error: \[(\d{3})\]/', $said, $match) === 1) {
            $status = (int) $match[1];
        }

        return match (true) {
            $e instanceof InsufficientCreditsException,
            $status === 402 => [ConversationFailed::class, ConversationFailed::NO_CREDITS, $status],
            $e instanceof RateLimitedException,
            $status === 429 => [ConversationUnavailable::class, ConversationUnavailable::RATE_LIMITED, $status],
            in_array($status, [408, 504, 524], true) => [ConversationUnavailable::class, ConversationUnavailable::TIMEOUT, $status],
            $e instanceof ProviderConnectionException,
            $e instanceof ConnectionException => self::timedOut($e)
                ? [ConversationUnavailable::class, ConversationUnavailable::TIMEOUT, null]
                : [ConversationUnavailable::class, ConversationUnavailable::CONNECTION, null],
            $e instanceof ProviderOverloadedException,
            $status !== null && $status >= 500 => [ConversationUnavailable::class, ConversationUnavailable::OVERLOADED, $status],
            $e instanceof InvalidApiKeyException,
            $status === 401,
            $status === 403 => [ConversationFailed::class, ConversationFailed::INVALID_KEY, $status],
            $status !== null => [ConversationFailed::class, ConversationFailed::REJECTED, $status],
            $e instanceof InvalidArgumentException => [ConversationFailed::class, ConversationFailed::CONFIGURATION, null],
            default => [ConversationFailed::class, ConversationFailed::UNEXPECTED, null],
        };
    }

    private static function timedOut(Throwable $e): bool
    {
        return preg_match('/cURL error 28\b|timed out|timeout/i', $e->getMessage().' '.$e->getPrevious()?->getMessage()) === 1;
    }
}
