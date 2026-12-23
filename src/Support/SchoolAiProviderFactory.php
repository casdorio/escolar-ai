<?php

declare(strict_types=1);

namespace Escolar\Ai\Support;

use Illuminate\Support\Str;
use InvalidArgumentException;
use Laravel\Ai\AiManager;
use Laravel\Ai\Contracts\Providers\TextProvider;
use RuntimeException;

/**
 * Monta o provedor do `laravel/ai` na hora, com a chave da escola, e o entrega solto.
 *
 * O worker de fila atende muitas escolas no mesmo processo. Por isso a chave não passa
 * por `config()`, nem por `Ai::instance()`/`Ai::build()`: os dois guardam o provedor (e a
 * chave) dentro do `AiManager`, que é singleton. Aqui só usamos os métodos
 * `create*Driver`, que devolvem um objeto novo e não guardam nada. Eles existem na 0.11
 * (PROFESSOR) e na 1.x (APP).
 */
final readonly class SchoolAiProviderFactory
{
    private const COMPATIBLE = 'openai-compatible';

    public function __construct(private AiManager $ai) {}

    /**
     * Provedor para os agentes de uma pergunta só (mesmo comportamento de sempre).
     *
     * @param  ?array{key?: string, url?: string}  $override
     */
    public function forAgent(string $provider, #[\SensitiveParameter] ?array $override = null): TextProvider
    {
        return $this->create($this->configFor($provider, $override));
    }

    /**
     * Provedor para conversa com ferramentas. Endereço que não é do provedor oficial fala
     * `chat/completions` puro, sem parâmetro exclusivo de ninguém.
     *
     * @param  ?array{key?: string, url?: string}  $override
     */
    public function forConversation(string $provider, #[\SensitiveParameter] ?array $override = null): TextProvider
    {
        if ($provider === 'minimax_native') {
            $url = self::text($override, 'url');

            return $this->create([
                'driver' => self::COMPATIBLE,
                'name' => 'minimax',
                'key' => self::text($override, 'key')
                    ?? throw new InvalidArgumentException('Chave da MiniMax ausente.'),
                'url' => MiniMaxNativeConfig::resolveApiOrigin($url).'/v1',
            ]);
        }

        $config = $this->configFor($provider, $override);

        if ($this->isUnofficialHost($config)) {
            $config = [
                'driver' => self::COMPATIBLE,
                'name' => $config['name'],
                'key' => $config['key'] ?? null,
                'url' => $config['url'],
            ];
        }

        return $this->create($config);
    }

    /**
     * @param  ?array{key?: string, url?: string}  $override
     * @return array<string, mixed>
     */
    private function configFor(string $provider, #[\SensitiveParameter] ?array $override): array
    {
        $config = config("ai.providers.{$provider}");
        if (! is_array($config)) {
            if ($provider !== 'custom') {
                throw new RuntimeException("Configuração inexistente para o provider de IA [{$provider}].");
            }
            $config = ['driver' => self::COMPATIBLE, 'key' => null, 'url' => null];
        }

        $key = self::text($override, 'key');
        $url = self::text($override, 'url');

        if ($key !== null) {
            $config['key'] = $key;
        } elseif ($url !== null && ! $this->sameHost($url, $config['url'] ?? null)) {
            // Endereço informado pela escola sem chave: a chave da plataforma não vai para lá.
            $config['key'] = null;
        }

        if ($url !== null) {
            $config['url'] = rtrim($url, '/');
        }

        if ($config['driver'] === 'openai') {
            $config['url'] = OpenAiProviderConfig::ensureValidBaseUrl($config['url'] ?? null);
            $config['store'] = false;
        }

        if ($config['driver'] === self::COMPATIBLE && blank($config['url'] ?? null)) {
            throw new InvalidArgumentException('Endereço (Base URL) do provedor de IA ausente.');
        }

        $config['name'] = $provider;

        return $config;
    }

    /** @param  array<string, mixed>  $config */
    private function create(#[\SensitiveParameter] array $config): TextProvider
    {
        $method = 'create'.Str::studly((string) $config['driver']).'Driver';
        if (! method_exists($this->ai, $method)) {
            throw new RuntimeException("Provider de IA não suportado [{$config['driver']}].");
        }

        $provider = $this->ai->{$method}($config);
        if (! $provider instanceof TextProvider) {
            throw new RuntimeException("O provider de IA [{$config['driver']}] não gera texto.");
        }

        return $provider;
    }

    /** @param  array<string, mixed>  $config */
    private function isUnofficialHost(array $config): bool
    {
        $official = match ($config['driver']) {
            // `ResolveSchoolLlm` devolve `groq` para "openai com URL própria".
            'openai' => ['openai.com', 'azure.com'],
            'groq' => ['groq.com'],
            'openrouter' => ['openrouter.ai'],
            default => null,
        };

        $host = $this->host($config['url'] ?? null);

        if ($official === null || $host === '') {
            return false;
        }

        foreach ($official as $domain) {
            if ($host === $domain || str_ends_with($host, '.'.$domain)) {
                return false;
            }
        }

        return true;
    }

    private function sameHost(string $a, mixed $b): bool
    {
        return $this->host($a) !== '' && $this->host($a) === $this->host($b);
    }

    private function host(mixed $url): string
    {
        return is_string($url) ? strtolower((string) parse_url($url, PHP_URL_HOST)) : '';
    }

    /** @param  ?array<string, mixed>  $values */
    private static function text(#[\SensitiveParameter] ?array $values, string $key): ?string
    {
        $value = $values[$key] ?? null;

        return is_string($value) && trim($value) !== '' ? trim($value) : null;
    }
}
