<?php

declare(strict_types=1);

namespace Magekwik\FitCheck\Security\Magento;

/**
 * Reads Query and Mutation fields from a schema.graphqls file with their @resolver class.
 * A small scanner, not a full GraphQL parser: it only needs field names, resolvers and lines.
 */
final class GraphQlSchema
{
    /**
     * @return list<array{kind: string, name: string, resolver: ?string, line: int}>
     */
    public static function operations(string $schema): array
    {
        $clean = self::blankOut($schema);
        $out = [];
        if (preg_match_all('/\b(?:extend\s+)?type\s+(Query|Mutation)\b[^{]*\{/', $clean, $matches, PREG_OFFSET_CAPTURE | PREG_SET_ORDER) === false) {
            return [];
        }
        foreach ($matches as $match) {
            $kind = strtolower($match[1][0]);
            $start = $match[0][1] + strlen($match[0][0]);
            $end = self::closing($clean, $start);
            $body = substr($clean, $start, $end - $start);
            foreach (self::fields($body) as [$name, $offset, $text]) {
                $resolver = null;
                if (preg_match('/@resolver\s*\(\s*class\s*:\s*"([^"]+)"/', substr($schema, $start + $offset, strlen($text)), $r) === 1) {
                    $resolver = ltrim(str_replace('\\\\', '\\', $r[1]), '\\');
                }
                $out[] = [
                    'kind' => $kind,
                    'name' => $name,
                    'resolver' => $resolver,
                    'line' => substr_count($schema, "\n", 0, $start + $offset) + 1,
                ];
            }
        }

        return $out;
    }

    /**
     * Field definitions at the top level of a type body: name, offset in the body, full text.
     *
     * @return list<array{0: string, 1: int, 2: string}>
     */
    private static function fields(string $body): array
    {
        $fields = [];
        $depth = 0;
        $length = strlen($body);
        $current = null;
        for ($i = 0; $i < $length; ++$i) {
            $char = $body[$i];
            if ($char === '(') {
                ++$depth;
            } elseif ($char === ')') {
                --$depth;
            } elseif ($depth === 0 && preg_match('/\G([A-Za-z_]\w*)\s*[(:]/', $body, $m, 0, $i) === 1
                && ($i === 0 || preg_match('/[\s,]/', $body[$i - 1]) === 1)
                && ($current === null || self::typeEnded($body, $current[1], $i))) {
                if ($current !== null) {
                    $fields[] = [$current[0], $current[1], substr($body, $current[1], $i - $current[1])];
                }
                $current = [$m[1], $i];
                $i += strlen($m[1]) - 1;
            }
        }
        if ($current !== null) {
            $fields[] = [$current[0], $current[1], substr($body, $current[1])];
        }

        return $fields;
    }

    /** A new field can only start after the previous field's ":" type. */
    private static function typeEnded(string $body, int $from, int $to): bool
    {
        $segment = substr($body, $from, $to - $from);
        $depth = 0;
        $length = strlen($segment);
        for ($i = 0; $i < $length; ++$i) {
            if ($segment[$i] === '(') {
                ++$depth;
            } elseif ($segment[$i] === ')') {
                --$depth;
            } elseif ($segment[$i] === ':' && $depth === 0) {
                return preg_match('/:\s*\[?\s*\w/', substr($segment, $i)) === 1;
            }
        }

        return false;
    }

    private static function closing(string $text, int $start): int
    {
        $depth = 1;
        $length = strlen($text);
        for ($i = $start; $i < $length; ++$i) {
            if ($text[$i] === '{') {
                ++$depth;
            } elseif ($text[$i] === '}' && --$depth === 0) {
                return $i;
            }
        }

        return $length;
    }

    /** Replaces comments and string contents with spaces, keeping offsets and line breaks. */
    private static function blankOut(string $schema): string
    {
        $blank = static fn(array $m): string => preg_replace('/[^\n]/', ' ', is_string($m[0] ?? null) ? $m[0] : '') ?? '';
        $out = preg_replace_callback('/"""[\s\S]*?"""|"(?:[^"\\\\\n]|\\\\.)*"|#[^\n]*/', $blank, $schema);

        return $out ?? $schema;
    }
}
