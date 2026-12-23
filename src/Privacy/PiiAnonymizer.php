<?php

declare(strict_types=1);

namespace Escolar\Ai\Privacy;

/**
 * Pseudonimização de PII antes de enviar texto a um LLM externo (LGPD by
 * design — D1 do PLANO-MESTRE).
 *
 * Estratégia (defesa-em-profundidade, prefere super-mascarar a vazar):
 *  1. PII estruturada por regex — pega automaticamente em QUALQUER agente:
 *     e-mail, CNPJ (inclusive alfanumérico), CPF e telefone (com ponto, traço
 *     ou espaço), RG, CEP, data de nascimento (com rótulo), CID/diagnóstico
 *     médico e sequências de 8–14 dígitos (docs/telefones sem formatação).
 *  2. Termos conhecidos (nomes de alunos/responsáveis) que o chamador passa em
 *     `sensitive_terms` — casados por palavra inteira, sem diferenciar caixa
 *     nem acento ("João" = "Joao" = "JOAO").
 *
 * Tokens estáveis `[[TIPO_N]]`: o mesmo valor recebe sempre o mesmo token, e a
 * reidratação ({@see rehydrate}) reverte na resposta.
 */
class PiiAnonymizer
{
    /**
     * Data como costuma aparecer em ficha: 15/03/2015, 15-03-2015, 15.03.2015,
     * 2015-03-15 ou "3 de maio de 2013".
     */
    private const DATE = '(?:\d{1,2}[\/.\-]\d{1,2}[\/.\-]\d{2,4}|\d{4}-\d{2}-\d{2}|\d{1,2}\s+de\s+[a-zç]+\s+de\s+\d{4})';

    /**
     * Ordem importa: padrões formatados (mais específicos) antes do catch-all
     * de dígitos. Nomes entram por último (classe de caractere diferente).
     *
     * Quando o padrão tem o grupo nomeado `v`, só ele vira token (o rótulo
     * "RG", "nascido em", "CID" continua no texto para o modelo entender).
     *
     * @var list<array{0: string, 1: string}> [regex, tipo do token]
     */
    private const PATTERNS = [
        ['/[A-Za-z0-9._%+\-]+@[A-Za-z0-9.\-]+\.[A-Za-z]{2,}/', 'EMAIL'],
        // CNPJ alfanumérico (IN RFB 2.229/2024): 12 posições letra/número + 2
        // DVs numéricos. Sem máscara só entra com letra E número nas 12
        // primeiras posições (só dígitos já cai em NUM; evita palavra comum).
        ['/\b[0-9A-Za-z]{2}\.[0-9A-Za-z]{3}\.[0-9A-Za-z]{3}\/[0-9A-Za-z]{4}\-\d{2}\b/', 'CNPJ'],
        ['/\b(?=[0-9A-Za-z]{0,11}[A-Za-z])(?=[0-9A-Za-z]{0,11}\d)[0-9A-Za-z]{12}\d{2}\b/', 'CNPJ'],
        // Data de nascimento: só com o rótulo por perto (data de prova/evento fica).
        ['/(?:\bnascid[oa]s?\s+(?:em|no\s+dia)|\bnasceu\s+(?:em|no\s+dia)|\bdata\s+de\s+nascimento|\bnascimento|\bnasc\.?|\bD\.?N\.?)\s*[:\-]?\s*(?<v>'.self::DATE.')/iu', 'NASC'],
        // CPF com ponto, espaço ou nada entre os blocos (123.456.789-09, 123 456 789 09).
        ['/\b\d{3}[.\s]\d{3}[.\s]\d{3}[\-.\s]\d{2}\b/', 'CPF'],
        // RG formatado com dígito verificador (12.345.678-9 / -X) ou depois do rótulo.
        ['/\b\d{1,2}\.\d{3}\.\d{3}\-[\dXx]\b/', 'RG'],
        ['/\bRG\s*(?:n[º°o]\.?\s*)?[:\-]?\s*(?<v>(?:[A-Z]{2}[\-\s]?)?\d[\d.\-]{3,12}[\dXx])/iu', 'RG'],
        ['/(?<!\d)\d{2}\.?\d{3}\-\d{3}(?!\d)/', 'CEP'],
        // Telefone com DDD/+55 e separador traço OU espaço ("(11) 98765 4321", "11 9 8765 4321").
        ['/(?:\+?55\s?)?\(?\b\d{2}\)?[\s\-]?(?:9\s?)?\d{4}[\s\-]\d{4}\b/', 'TEL'],
        ['/\(?\d{2}\)?\s?9?\d{4}\-\d{4}/', 'TEL'],
        // Saúde (art. 11 LGPD): código CID com rótulo, código CID-10 com
        // subcategoria (F84.0) e o texto de um diagnóstico/laudo médico.
        ['/\bCID(?:\s*\-?\s*1[01])?\s*[:\-]?\s*(?<v>[A-Z]\d{2}(?:\.\d{1,2})?)\b/i', 'SAUDE'],
        ['/\b[A-TV-Z]\d{2}\.\d\b/', 'SAUDE'],
        ['/(?:\bdiagn[oó]stico\s+(?:m[eé]dico|cl[ií]nico)|\bdiagn[oó]stico\s*:|\bdiagnosticad[oa]s?\s+com|\blaudo\s+(?:m[eé]dico\s+)?(?:de|:))\s*[:\-]?\s*(?<v>[^.;,\n()]{2,80})/iu', 'SAUDE'],
        ['/\b\d{8,14}\b/', 'NUM'],
    ];

    /**
     * Variações sem/com acento de cada letra, para casar "João" com "Joao".
     *
     * @var array<string, string>
     */
    private const ACCENT_CLASSES = [
        'a' => '[aáàâãä]', 'e' => '[eéèêë]', 'i' => '[iíìîï]',
        'o' => '[oóòôõö]', 'u' => '[uúùûü]', 'c' => '[cç]', 'n' => '[nñ]',
    ];

    /**
     * @param  list<string>  $terms  valores conhecidos a mascarar (ex.: nomes)
     */
    public function anonymize(string $text, array $terms = []): AnonymizationResult
    {
        $map = [];        // token => original
        $counters = [];   // tipo => n

        $tokenFor = function (string $value, string $type) use (&$map, &$counters): string {
            foreach ($map as $tok => $orig) {
                if ($orig === $value) {
                    return $tok;
                }
            }
            $n = $counters[$type] = ($counters[$type] ?? 0) + 1;
            $tok = "[[{$type}_{$n}]]";
            $map[$tok] = $value;

            return $tok;
        };

        foreach (self::PATTERNS as [$pattern, $type]) {
            $text = (string) preg_replace_callback(
                $pattern,
                function (array $m) use ($tokenFor, $type): string {
                    if (! isset($m['v']) || $m['v'] === '') {
                        return $tokenFor($m[0], $type);
                    }
                    $value = rtrim($m['v']);
                    $pos = (int) strrpos($m[0], $m['v']);

                    return substr($m[0], 0, $pos).$tokenFor($value, $type).substr($m[0], $pos + strlen($value));
                },
                $text,
            );
        }

        foreach ($terms as $term) {
            $term = trim((string) $term);
            if (mb_strlen($term) < 3) {
                continue; // termos curtos dariam falso-positivo demais
            }
            $text = (string) preg_replace_callback(
                '/(?<![\p{L}\p{N}])'.$this->accentInsensitive($term).'(?![\p{L}\p{N}])/iu',
                function (array $m) use (&$map, &$counters): string {
                    $key = $this->foldName($m[0]);
                    foreach ($map as $tok => $orig) {
                        if (str_starts_with($tok, '[[NOME_') && $this->foldName($orig) === $key) {
                            return $tok;
                        }
                    }
                    $n = $counters['NOME'] = ($counters['NOME'] ?? 0) + 1;
                    $tok = "[[NOME_{$n}]]";
                    $map[$tok] = $m[0];

                    return $tok;
                },
                $text,
            );
        }

        return new AnonymizationResult($text, $map);
    }

    /**
     * Regex do termo em que cada vogal/ç/ñ casa com ou sem acento e espaços
     * repetidos contam como um.
     */
    private function accentInsensitive(string $term): string
    {
        $out = '';
        foreach (mb_str_split($this->foldName($term)) as $char) {
            $out .= match (true) {
                isset(self::ACCENT_CLASSES[$char]) => self::ACCENT_CLASSES[$char],
                $char === ' ' => '\s+',
                default => preg_quote($char, '/'),
            };
        }

        return $out;
    }

    /** Minúsculas, sem acento e com espaço simples — chave de comparação de nomes. */
    private function foldName(string $value): string
    {
        $lower = mb_strtolower(trim((string) preg_replace('/\s+/u', ' ', $value)));

        return strtr($lower, [
            'á' => 'a', 'à' => 'a', 'â' => 'a', 'ã' => 'a', 'ä' => 'a',
            'é' => 'e', 'è' => 'e', 'ê' => 'e', 'ë' => 'e',
            'í' => 'i', 'ì' => 'i', 'î' => 'i', 'ï' => 'i',
            'ó' => 'o', 'ò' => 'o', 'ô' => 'o', 'õ' => 'o', 'ö' => 'o',
            'ú' => 'u', 'ù' => 'u', 'û' => 'u', 'ü' => 'u',
            'ç' => 'c', 'ñ' => 'n',
        ]);
    }

    /**
     * Reverte os tokens para os valores originais.
     *
     * @param  array<string, string>  $map  token → original
     */
    public function rehydrate(string $text, array $map): string
    {
        if ($map === []) {
            return $text;
        }

        // strtr faz longest-match, então [[NUM_11]] é revertido antes de [[NUM_1]].
        return strtr($text, $map);
    }
}
