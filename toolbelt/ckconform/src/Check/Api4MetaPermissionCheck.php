<?php

declare(strict_types=1);

namespace CiviKitchen\Ckconform\Check;

use CiviKitchen\Ckconform\Check;
use CiviKitchen\Ckconform\Context;
use CiviKitchen\Ckconform\PhpSource;
use CiviKitchen\Ckconform\Reporter;

/**
 * An APIv4 entity whose getFields/getActions need more than `access CiviCRM`.
 * The API Explorer describes every entity with the user's permissions, SearchKit
 * and FormBuilder every searchable one, and one refusal fails the whole page.
 */
final class Api4MetaPermissionCheck implements Check
{
    /** The permissions() keys core resolves getFields and getActions through. */
    private const META_KEYS = ['meta', 'getFields', 'getActions'];

    /** Permissions every user of those tools holds. */
    private const OPEN = ['access CiviCRM', '*always allow*'];

    private const OPENERS = ['[', '(', '{', T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES, T_ATTRIBUTE];

    public function name(): string
    {
        return 'api4-meta-permission';
    }

    public function run(Context $context, Reporter $reporter): void
    {
        foreach ($context->sourceFiles('', ['.php']) as $file) {
            $source = $context->read($file);
            if ($source === null || preg_match('/^\s*(?:<\?php\s+)?namespace\s+Civi\\\\Api4\b/m', $source) !== 1) {
                continue;
            }
            $specs = $this->metaSpecs($this->permissionsBody(PhpSource::codeTokens($source)));
            // Core reads an action's own key before `meta`, so two own keys leave `meta` unused.
            if (isset($specs['getFields'], $specs['getActions'])) {
                unset($specs['meta']);
            }
            foreach ($specs as $key => [$line, $spec]) {
                $blocking = $this->blocking($context, $file, $spec);
                if ($blocking !== null) {
                    $reporter->failAt(
                        $file,
                        $line,
                        "$file:$line: '$key' needs $blocking — the API Explorer, and SearchKit and FormBuilder "
                        . "for a searchable entity, fail for every user without it; "
                        . "use ['access CiviCRM'] here and guard the records in 'get' and 'default'",
                    );
                }
            }
        }
    }

    /**
     * The tokens between the braces of permissions(), or none.
     *
     * @param  list<\PhpToken> $tokens
     * @return list<\PhpToken>
     */
    private function permissionsBody(array $tokens): array
    {
        foreach ($tokens as $i => $token) {
            if (!$token->is(T_FUNCTION) || strcasecmp(($tokens[$i + 1] ?? $token)->text, 'permissions') !== 0) {
                continue;
            }
            $start = $i;
            while (isset($tokens[$start]) && !$tokens[$start]->is(['{', ';'])) {
                $start++;
            }

            return $this->group($tokens, $start);
        }

        return [];
    }

    /**
     * `'meta' => <spec>` and `$x['meta'] = <spec>` with its line, per key; the
     * last one wins, as it does at runtime.
     *
     * @param  list<\PhpToken> $tokens
     * @return array<string, array{int, list<\PhpToken>}>
     */
    private function metaSpecs(array $tokens): array
    {
        $specs = [];
        foreach ($tokens as $i => $token) {
            $key = $token->is(T_CONSTANT_ENCAPSED_STRING) ? substr($token->text, 1, -1) : '';
            if (!in_array($key, self::META_KEYS, true)) {
                continue;
            }
            $value = match (true) {
                ($tokens[$i + 1] ?? null)?->is(T_DOUBLE_ARROW) === true => $i + 2,
                ($tokens[$i + 1] ?? null)?->text === ']' && ($tokens[$i + 2] ?? null)?->text === '=' => $i + 3,
                default => null,
            };
            if ($value === null) {
                continue;
            }
            $value += ($tokens[$value] ?? null)?->is(T_ARRAY) === true ? 1 : 0;
            // Only a literal list can be judged; a variable or call says nothing here.
            $literal = ($tokens[$value] ?? null)?->text === '[' || $tokens[$value - 1]->is(T_ARRAY);
            $specs[$key] = [$token->line, $literal ? $this->group($tokens, $value) : []];
        }

        return $specs;
    }

    /**
     * The first AND-ed permission that shuts `access CiviCRM` out, as shown to
     * the reader; null when the list is open or not decidable from the source.
     *
     * @param list<\PhpToken> $spec
     */
    private function blocking(Context $context, string $file, array $spec): ?string
    {
        foreach ($this->elements($spec) as $element) {
            // A nested list is OR: one open alternative opens it.
            $open = $element[0]->is(T_ARRAY) ? 1 : 0;
            $nested = $open === 1 || $element[0]->text === '[';
            $alternatives = $nested ? $this->elements($this->group($element, $open)) : [$element];
            $names = array_map(
                fn (array $alternative): ?string => $this->permission($context, $file, $alternative),
                $alternatives,
            );
            if ($names !== [] && !in_array(null, $names, true) && array_intersect($names, self::OPEN) === []) {
                return implode(' or ', array_map(static fn (string $name): string => "'$name'", $names));
            }
        }

        return null;
    }

    /**
     * The value of a string literal or of a class constant core or this repo
     * defines; null for any other expression.
     *
     * @param list<\PhpToken> $element
     */
    private function permission(Context $context, string $file, array $element): ?string
    {
        if (count($element) === 1 && $element[0]->is(T_CONSTANT_ENCAPSED_STRING)) {
            return stripslashes(substr($element[0]->text, 1, -1));
        }
        if (count($element) !== 3 || !$element[1]->is(T_DOUBLE_COLON)) {
            return null;
        }
        $class = PhpSource::shortName($element[0]);
        $constant = $element[2]->text;
        if ($class === 'CRM_Core_Permission') {
            return ['ALWAYS_ALLOW_PERMISSION' => '*always allow*', 'ALWAYS_DENY_PERMISSION' => '*always deny*'][$constant] ?? null;
        }
        $own = in_array($class, ['self', 'static'], true) || $element[0]->is(T_STATIC);
        $definedIn = $own ? [$file] : $context->sourceFiles(
            '',
            ['.php'],
            static fn (string $candidate): bool => basename($candidate, '.php') === $class,
        );
        // Two classes of that short name: which one is meant is not decided here.
        if (count($definedIn) !== 1) {
            return null;
        }
        $pattern = '/\bconst\s+(?:string\s+)?' . preg_quote($constant, '/') . "\s*=\s*(['\"])(.*?)\\1\s*;/";
        $code = PhpSource::withoutComments($context->read($definedIn[0]) ?? '');

        return preg_match($pattern, $code, $match) === 1 ? $match[2] : null;
    }

    /**
     * The comma-separated elements of a list body.
     *
     * @param  list<\PhpToken> $tokens
     * @return list<non-empty-list<\PhpToken>>
     */
    private function elements(array $tokens): array
    {
        $elements = [];
        $current = [];
        $depth = 0;
        foreach ($tokens as $token) {
            if ($depth === 0 && $token->text === ',') {
                $elements[] = $current;
                $current = [];
                continue;
            }
            $depth += $token->is(self::OPENERS) ? 1 : ($token->is([']', ')', '}']) ? -1 : 0);
            $current[] = $token;
        }
        $elements[] = $current;

        return array_values(array_filter($elements, static fn (array $element): bool => $element !== []));
    }

    /**
     * The tokens inside the bracket that opens at $open; none when it never closes.
     *
     * @param  list<\PhpToken> $tokens
     * @return list<\PhpToken>
     */
    private function group(array $tokens, int $open): array
    {
        $depth = 0;
        for ($i = $open, $count = count($tokens); $i < $count; $i++) {
            $depth += $tokens[$i]->is(self::OPENERS) ? 1 : ($tokens[$i]->is([']', ')', '}']) ? -1 : 0);
            if ($depth === 0) {
                return array_slice($tokens, $open + 1, $i - $open - 1);
            }
        }

        return [];
    }
}
