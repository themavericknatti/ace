<?php

namespace Ace;

/**
 * Static checker for Ace view templates.
 *
 * Detects unbalanced block directives, stray closing directives, misplaced
 * @else/@elseif/@case/@empty, duplicate @extends, and missing @endphp/@endverbatim.
 */
class ViewLinter
{
    /** @var array<string, string> block directive => expected closing directive */
    private const OPEN_DIRECTIVES = [
        'if' => 'endif',
        'unless' => 'endunless',
        'isset' => 'endisset',
        'empty' => 'endempty',
        'auth' => 'endauth',
        'guest' => 'endguest',
        'can' => 'endcan',
        'cannot' => 'endcannot',
        'canany' => 'endcanany',
        'env' => 'endenv',
        'production' => 'endproduction',
        'foreach' => 'endforeach',
        'forelse' => 'endforelse',
        'for' => 'endfor',
        'while' => 'endwhile',
        'switch' => 'endswitch',
        'section' => 'endsection',
        'component' => 'endcomponent',
        'slot' => 'endslot',
        'push' => 'endpush',
        'prepend' => 'endprepend',
        'once' => 'endonce',
        'error' => 'enderror',
        'session' => 'endsession',
        'template' => 'endtemplate',
    ];

    /** @var array<string, string> closing directive => block type it closes */
    private const CLOSE_DIRECTIVES = [
        'endif' => 'if',
        'endunless' => 'unless',
        'endisset' => 'isset',
        'endempty' => 'empty',
        'endauth' => 'auth',
        'endguest' => 'guest',
        'endcan' => 'can',
        'endcannot' => 'can',
        'endcanany' => 'can',
        'endenv' => 'env',
        'endproduction' => 'production',
        'endforeach' => 'foreach',
        'endforelse' => 'forelse',
        'endfor' => 'for',
        'endwhile' => 'while',
        'endswitch' => 'switch',
        'endsection' => 'section',
        'stop' => 'section',
        'show' => 'section',
        'endcomponent' => 'component',
        'endslot' => 'slot',
        'endpush' => 'push',
        'endprepend' => 'push',
        'endonce' => 'once',
        'enderror' => 'error',
        'endsession' => 'session',
        'endtemplate' => 'template',
    ];

    /**
     * @return array<int, array{line: int, directive: string, message: string, severity: string}>
     */
    public static function lintFile(string $file): array
    {
        if (!is_file($file) || !is_readable($file)) {
            return [[
                'line' => 0,
                'directive' => '',
                'message' => "View file not readable: {$file}",
                'severity' => 'error',
            ]];
        }

        return self::lint((string) file_get_contents($file), $file);
    }

    /**
     * @return array<int, array{line: int, directive: string, message: string, severity: string}>
     */
    public static function lint(string $content, string $source = ''): array
    {
        $issues = [];
        $stack = [];
        $extendsLine = null;
        $len = strlen($content);
        $i = 0;
        $line = 1;

        $add = static function (int $line, string $directive, string $message, string $severity = 'error') use (&$issues): void {
            $issues[] = [
                'line' => $line,
                'directive' => $directive,
                'message' => $message,
                'severity' => $severity,
            ];
        };

        while ($i < $len) {
            $char = $content[$i];

            // Blade comments {{-- ... --}}
            if ($char === '{' && substr($content, $i, 4) === '{{--') {
                $end = strpos($content, '--}}', $i + 4);
                if ($end === false) {
                    $add($line, '{{--', 'Unclosed view comment (missing --}}).');
                    break;
                }
                $line += substr_count(substr($content, $i, $end + 4 - $i), "\n");
                $i = $end + 4;
                continue;
            }

            // Raw PHP blocks
            if ($char === '<') {
                $open = null;
                if (substr($content, $i, 5) === '<?php') {
                    $open = 5;
                } elseif (substr($content, $i, 3) === '<?=') {
                    $open = 3;
                }
                if ($open !== null) {
                    $end = strpos($content, '?>', $i + $open);
                    if ($end === false) {
                        $line += substr_count(substr($content, $i), "\n");
                        break;
                    }
                    $line += substr_count(substr($content, $i, $end + 2 - $i), "\n");
                    $i = $end + 2;
                    continue;
                }
            }

            if ($char === "\n") {
                $line++;
                $i++;
                continue;
            }

            if ($char !== '@') {
                $i++;
                continue;
            }

            $start = $i;

            if (($content[$i + 1] ?? '') === '@') {
                $i += 2;
                continue;
            }
            if (substr($content, $i + 1, 2) === '{{') {
                $i += 3;
                continue;
            }

            $nextChar = $content[$i + 1] ?? '';
            if ($nextChar === '' || !preg_match('/[A-Za-z_]/', $nextChar)) {
                $i++;
                continue;
            }

            $j = $i + 1;
            while ($j < $len && (ctype_alnum($content[$j]) || $content[$j] === '_')) {
                $j++;
            }
            $name = substr($content, $i + 1, $j - $i - 1);
            $directiveLine = $line;

            // @verbatim ... @endverbatim
            if ($name === 'verbatim') {
                $endTag = '@endverbatim';
                $end = strpos($content, $endTag, $j);
                if ($end === false) {
                    $add($directiveLine, '@verbatim', 'Unclosed @verbatim block (missing @endverbatim).');
                    break;
                }
                $line += substr_count(substr($content, $start, $end + strlen($endTag) - $start), "\n");
                $i = $end + strlen($endTag);
                continue;
            }

            // @php(...) or @php ... @endphp
            if ($name === 'php') {
                $k = $j;
                while ($k < $len && ctype_space($content[$k])) {
                    $k++;
                }
                if (($content[$k] ?? '') === '(') {
                    $parsed = self::parseParenthesized($content, $k);
                    if ($parsed !== null) {
                        [, $after] = $parsed;
                        $line += substr_count(substr($content, $start, $after - $start), "\n");
                        $i = $after;
                        continue;
                    }
                }

                $end = strpos($content, '@endphp', $j);
                if ($end === false) {
                    $add($directiveLine, '@php', 'Unclosed @php block (missing @endphp).');
                    break;
                }
                $line += substr_count(substr($content, $start, $end + strlen('@endphp') - $start), "\n");
                $i = $end + strlen('@endphp');
                continue;
            }

            $k = $j;
            while ($k < $len && ctype_space($content[$k])) {
                $k++;
            }
            $hasParen = ($content[$k] ?? '') === '(';
            $args = null;
            $advance = $j;
            if ($hasParen) {
                $parsed = self::parseParenthesized($content, $k);
                if ($parsed !== null) {
                    [$args, $advance] = $parsed;
                    $args = trim($args);
                }
            }

            $line += substr_count(substr($content, $start, $advance - $start), "\n");
            self::processDirective($name, $hasParen, $args, $directiveLine, $stack, $extendsLine, $add);
            $i = $advance;
        }

        // Any blocks left open at EOF
        foreach ($stack as $open) {
            $add(
                $open['line'],
                '@' . $open['directive'],
                'Unclosed @' . $open['directive'] . ' block (expected @' . $open['closes'] . ').'
            );
        }

        usort($issues, static function (array $a, array $b): int {
            return $a['line'] <=> $b['line'];
        });

        return $issues;
    }

    /**
     * @param array<int, array{type: string, directive: string, line: int, closes: string, hasEmpty: bool}> $stack
     * @param callable(int, string, string, string=): void $add
     */
    private static function processDirective(
        string $name,
        bool $hasParen,
        ?string $args,
        int $line,
        array &$stack,
        ?int &$extendsLine,
        callable $add
    ): void {
        // @section: inline form (2+ args) doesn't open a block
        if ($name === 'section') {
            if (!$hasParen || $args === null || $args === '') {
                $add($line, '@section', '@section requires a section name.');
                return;
            }
            $parts = self::splitArguments($args);
            if (count($parts) === 1) {
                $stack[] = ['type' => 'section', 'directive' => 'section', 'line' => $line, 'closes' => 'endsection', 'hasEmpty' => false];
            }
            return;
        }

        // @empty with parentheses is a block; without parentheses it separates @forelse
        if ($name === 'empty' && !$hasParen) {
            $top = end($stack);
            if ($top === false || $top['type'] !== 'forelse') {
                $add($line, '@empty', '@empty without arguments is only valid inside @forelse.');
                return;
            }
            $stack[count($stack) - 1]['hasEmpty'] = true;
            return;
        }

        if ($name === 'extends' || $name === 'layout') {
            if ($extendsLine !== null) {
                $add($line, '@' . $name, 'Duplicate @' . $name . ' directive (first declared on line ' . $extendsLine . ').', 'warning');
            } else {
                $extendsLine = $line;
            }
            return;
        }

        if (isset(self::OPEN_DIRECTIVES[$name])) {
            if ($name === 'empty' && !$hasParen) {
                return;
            }

            $type = $name;
            if (in_array($name, ['can', 'cannot', 'canany'], true)) {
                $type = 'can';
            } elseif (in_array($name, ['push', 'prepend'], true)) {
                $type = 'push';
            }

            $closes = self::OPEN_DIRECTIVES[$name];
            if ($type === 'can') {
                $closes = 'endcan';
            } elseif ($type === 'push') {
                $closes = 'endpush';
            }

            $stack[] = [
                'type' => $type,
                'directive' => $name,
                'line' => $line,
                'closes' => $closes,
                'hasEmpty' => false,
            ];
            return;
        }

        if (isset(self::CLOSE_DIRECTIVES[$name])) {
            $expected = self::CLOSE_DIRECTIVES[$name];

            if (empty($stack)) {
                $add($line, '@' . $name, 'Unexpected @' . $name . ': no matching block is open.');
                return;
            }

            $top = $stack[count($stack) - 1];
            if ($top['type'] === $expected) {
                if ($top['type'] === 'forelse' && empty($top['hasEmpty'])) {
                    $add($line, '@' . $name, '@forelse block opened on line ' . $top['line'] . ' has no @empty section.', 'warning');
                }
                array_pop($stack);
                return;
            }

            $found = null;
            for ($p = count($stack) - 1; $p >= 0; $p--) {
                if ($stack[$p]['type'] === $expected) {
                    $found = $p;
                    break;
                }
            }

            if ($found === null) {
                $add($line, '@' . $name, 'Unexpected @' . $name . ': @' . $top['directive'] . ' opened on line ' . $top['line'] . ' is still open.');
                return;
            }

            while (count($stack) - 1 > $found) {
                $inner = array_pop($stack);
                $add(
                    $inner['line'],
                    '@' . $inner['directive'],
                    'Unclosed @' . $inner['directive'] . ' block (expected @' . $inner['closes'] . ').'
                );
            }
            array_pop($stack);
            return;
        }

        if ($name === 'else' || $name === 'elseif') {
            $top = end($stack);
            if ($top === false || !in_array($top['type'], ['if', 'unless'], true)) {
                $add($line, '@' . $name, '@' . $name . ' must be inside an @if or @unless block.');
            }
            return;
        }

        if ($name === 'case' || $name === 'default') {
            $top = end($stack);
            if ($top === false || $top['type'] !== 'switch') {
                $add($line, '@' . $name, '@' . $name . ' must be inside a @switch block.');
            }
            return;
        }

        if ($name === 'break' || $name === 'continue') {
            $insideLoopOrSwitch = false;
            foreach (array_reverse($stack) as $frame) {
                if (in_array($frame['type'], ['foreach', 'forelse', 'for', 'while', 'switch'], true)) {
                    $insideLoopOrSwitch = true;
                    break;
                }
            }
            if (!$insideLoopOrSwitch) {
                $add($line, '@' . $name, '@' . $name . ' used outside a loop or @switch block.', 'warning');
            }
            return;
        }
    }

    /**
     * @return array{0: string, 1: int}|null
     */
    private static function parseParenthesized(string $content, int $openPos): ?array
    {
        $len = strlen($content);
        if (($content[$openPos] ?? '') !== '(') {
            return null;
        }

        $depth = 0;
        $quote = null;
        for ($i = $openPos; $i < $len; $i++) {
            $char = $content[$i];
            if ($quote !== null) {
                if ($char === '\\') {
                    $i++;
                    continue;
                }
                if ($char === $quote) {
                    $quote = null;
                }
                continue;
            }
            if ($char === '"' || $char === "'") {
                $quote = $char;
                continue;
            }
            if ($char === '(') {
                $depth++;
                continue;
            }
            if ($char === ')') {
                $depth--;
                if ($depth === 0) {
                    return [substr($content, $openPos + 1, $i - $openPos - 1), $i + 1];
                }
            }
        }

        return null;
    }

    /**
     * @return string[]
     */
    private static function splitArguments(string $args): array
    {
        $parts = [];
        $current = '';
        $len = strlen($args);
        $depth = 0;
        $quote = null;

        for ($i = 0; $i < $len; $i++) {
            $char = $args[$i];
            if ($quote !== null) {
                $current .= $char;
                if ($char === '\\' && $i + 1 < $len) {
                    $current .= $args[++$i];
                    continue;
                }
                if ($char === $quote) {
                    $quote = null;
                }
                continue;
            }
            if ($char === '"' || $char === "'") {
                $quote = $char;
                $current .= $char;
                continue;
            }
            if ($char === '(' || $char === '[' || $char === '{') {
                $depth++;
                $current .= $char;
                continue;
            }
            if ($char === ')' || $char === ']' || $char === '}') {
                $depth--;
                $current .= $char;
                continue;
            }
            if ($char === ',' && $depth === 0) {
                $parts[] = trim($current);
                $current = '';
                continue;
            }
            $current .= $char;
        }

        if (trim($current) !== '' || !empty($parts)) {
            $parts[] = trim($current);
        }

        return $parts;
    }
}
