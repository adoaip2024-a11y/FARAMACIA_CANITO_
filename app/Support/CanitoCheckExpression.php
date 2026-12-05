<?php

namespace App\Support;

use RuntimeException;

/** Structural parser for the deterministic SQL expressions used by this schema. */
final class CanitoCheckExpression
{
    /** @var list<array{kind: string, value: string}> */
    private array $tokens = [];

    private int $position = 0;

    public function __construct(string $sql)
    {
        $length = strlen($sql);
        for ($offset = 0; $offset < $length;) {
            $character = $sql[$offset];
            if (ctype_space($character)) {
                $offset++;

                continue;
            }
            if ($character === "'" || $character === chr(96)) {
                $quote = $character;
                $value = '';
                $offset++;
                $closed = false;
                while ($offset < $length) {
                    $character = $sql[$offset++];
                    if ($character === $quote) {
                        if ($offset < $length && $sql[$offset] === $quote) {
                            $value .= $sql[$offset++];

                            continue;
                        }
                        $closed = true;
                        break;
                    }
                    if ($quote === "'" && $character === '\\' && $offset < $length) {
                        $character = match ($sql[$offset++]) {
                            'n' => "\n", 'r' => "\r", 't' => "\t", '0' => "\0",
                            'b' => "\x08", 'Z' => "\x1a",
                            default => $sql[$offset - 1],
                        };
                    }
                    $value .= $character;
                }
                if (! $closed) {
                    throw new RuntimeException('Expresión SQL sin cerrar.');
                }
                $this->tokens[] = ['kind' => $quote === "'" ? 'string' : 'identifier', 'value' => $quote === "'" ? $value : strtolower($value)];

                continue;
            }
            if (preg_match('/\G(?:[0-9]+(?:\.[0-9]+)?)/A', $sql, $match, 0, $offset)) {
                $this->tokens[] = ['kind' => 'number', 'value' => $match[0]];
                $offset += strlen($match[0]);

                continue;
            }
            if (preg_match('/\G[a-zA-Z_][a-zA-Z_0-9]*/A', $sql, $match, 0, $offset)) {
                $this->tokens[] = ['kind' => 'word', 'value' => strtolower($match[0])];
                $offset += strlen($match[0]);

                continue;
            }
            if (preg_match('/\G(?:<=>|<>|!=|<=|>=|[=<>+*\/(),-])/A', $sql, $match, 0, $offset)) {
                $this->tokens[] = ['kind' => 'symbol', 'value' => $match[0] === '!=' ? '<>' : $match[0]];
                $offset += strlen($match[0]);

                continue;
            }
            throw new RuntimeException('Sintaxis SQL no admitida por el comparador estructural.');
        }
    }

    public static function canonical(string $sql): string
    {
        $parser = new self($sql);
        $tree = $parser->expression();
        if ($parser->position !== count($parser->tokens)) {
            throw new RuntimeException('Expresión SQL parcialmente interpretada; se detiene la comparación.');
        }

        return json_encode($tree, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
    }

    private function peek(): ?string
    {
        return $this->tokens[$this->position]['value'] ?? null;
    }

    private function accept(string $value): bool
    {
        if ($this->peek() === $value && ($this->tokens[$this->position]['kind'] ?? '') !== 'string') {
            $this->position++;

            return true;
        }

        return false;
    }

    private function expect(string $value): void
    {
        if (! $this->accept($value)) {
            throw new RuntimeException('Estructura SQL inesperada.');
        }
    }

    /** @return array<mixed> */
    private function expression(int $minimum = 0): array
    {
        $left = $this->atom();
        while (($operator = $this->peek()) !== null) {
            if (($this->tokens[$this->position]['kind'] ?? '') === 'string') {
                break;
            }
            $precedence = match ($operator) {
                'or' => 1, 'and' => 2, '=', '<>', '<', '>', '<=', '>=', '<=>', 'is', 'in', 'not' => 4,
                '+', '-' => 5, '*', '/' => 6, default => -1,
            };
            if ($precedence < $minimum) {
                break;
            }
            $this->position++;
            if ($operator === 'is') {
                $negated = $this->accept('not');
                $this->expect('null');
                $left = [$negated ? 'is-not-null' : 'is-null', $left];

                continue;
            }
            if ($operator === 'in' || $operator === 'not') {
                if ($operator === 'not') {
                    $this->expect('in');
                }
                $this->expect('(');
                $values = [];
                do {
                    $values[] = $this->expression();
                } while ($this->accept(','));
                $this->expect(')');
                $left = [$operator === 'not' ? 'not-in' : 'in', $left, $values];

                continue;
            }
            $right = $this->expression($precedence + 1);
            if ($operator === 'and' || $operator === 'or') {
                $arguments = [];
                foreach ([$left, $right] as $child) {
                    if ($child[0] === $operator) {
                        array_push($arguments, ...$child[1]);
                    } else {
                        $arguments[] = $child;
                    }
                }
                $left = [$operator, $arguments];
            } else {
                $left = [$operator, $left, $right];
            }
        }

        return $left;
    }

    /** @return array<mixed> */
    private function atom(): array
    {
        $token = $this->tokens[$this->position++] ?? throw new RuntimeException('Expresión SQL incompleta.');
        if ($token['kind'] === 'string' || $token['kind'] === 'number') {
            return [$token['kind'], $token['value']];
        }
        $value = $token['value'];
        if ($value === '(') {
            $tree = $this->expression();
            $this->expect(')');

            return $tree;
        }
        if (($token['kind'] === 'word' && in_array($value, ['binary', 'not'], true))
            || ($token['kind'] === 'symbol' && in_array($value, ['+', '-'], true))) {
            return [$value, $this->expression($value === 'not' ? 3 : 7)];
        }
        if ($value === 'null' && $token['kind'] === 'word') {
            return ['null'];
        }
        if ($value === 'case' && $token['kind'] === 'word') {
            $branches = [];
            while ($this->accept('when')) {
                $condition = $this->expression();
                $this->expect('then');
                $branches[] = [$condition, $this->expression()];
            }
            $this->expect('else');
            $otherwise = $this->expression();
            $this->expect('end');

            return ['case', $branches, $otherwise];
        }
        if (! in_array($token['kind'], ['word', 'identifier'], true)) {
            throw new RuntimeException('Operando SQL no admitido.');
        }
        if ($this->accept('(')) {
            if ($value === 'cast') {
                $argument = $this->expression();
                $this->expect('as');
                if ($this->accept('binary')) {
                    $this->expect(')');

                    return ['binary', $argument];
                }
                $this->expect('char');
                if (! $this->accept('charset')) {
                    $this->expect('character');
                    $this->expect('set');
                }
                $this->expect('binary');
                $this->expect(')');

                return ['binary', $argument];
            }
            $arguments = [];
            if (! $this->accept(')')) {
                do {
                    $arguments[] = $this->expression();
                } while ($this->accept(','));
                $this->expect(')');
            }
            if (! in_array($value, ['char_length', 'trim', 'concat'], true)) {
                throw new RuntimeException('Función SQL no aprobada.');
            }

            return ['function', $value, $arguments];
        }

        return ['identifier', $value];
    }
}
