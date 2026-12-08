<?php
namespace Charm\Jinja\Tests;

use Charm\Jinja\{Markup, ChainableUndefined, DebugUndefined, StrictUndefined, Undefined, ArrayLoader, Environment, JDict, SecurityError, TemplateError, TemplateNotFound, TemplateRuntimeError, TemplateSyntaxError, UndefinedError};

/**
 * Replays tests/data/jinja2-suite.json: every template render that jinja2 3.1.6's own test suite makes, recorded by
 * research/record.py (jinja2 is BSD-3-Clause, (c) Pallets; see tests/data/LICENSE-jinja2.txt).
 */
final class Jinja2Suite
{
    public static function load(): object
    {
        static $d;
        return $d ??= json_decode(file_get_contents(__DIR__ . '/data/jinja2-suite.json'), false, 512, JSON_THROW_ON_ERROR);
    }

    /** @return array<string, string> case id => reason; the cases that are expected to fail */
    public static function expectedFailures(): array
    {
        return json_decode(file_get_contents(__DIR__ . '/data/jinja2-suite-xfail.json'), true, 512, JSON_THROW_ON_ERROR);
    }

    /** @return array<string, string> case id => why its expected output depends on Python's value semantics (not asserted) */
    public static function pythonSemantics(): array
    {
        return json_decode(file_get_contents(__DIR__ . '/data/jinja2-suite-pysem.json'), true, 512, JSON_THROW_ON_ERROR);
    }

    /** @return iterable<string, object> id (file::test#n) => case */
    public static function cases(): iterable
    {
        foreach (self::load()->files as $file => $tests) {
            foreach ($tests as $test => $recs) {
                foreach ($recs as $i => $rec) yield "$file::$test#$i" => $rec;
            }
        }
    }

    /** a recorded value as a template-side PHP value */
    public static function decode(mixed $v): mixed
    {
        if (is_array($v)) return array_map([self::class, 'decode'], $v);
        if (!is_object($v)) return $v;
        $a = (array)$v;
        if (count($a) === 1) {
            $k = array_key_first($a);
            switch ($k) {
                case '$tuple': case '$set': return array_map([self::class, 'decode'], $a[$k]);
                case '$markup': return new Markup($a[$k]);
                case '$float': return (float)$a[$k];
                case '$range': return $a[$k][2] > 0 ? range($a[$k][0], $a[$k][1] - 1, $a[$k][2]) : ($a[$k][0] > $a[$k][1] ? range($a[$k][0], $a[$k][1] + 1, -$a[$k][2]) : []);
                case '$dict': $d = []; foreach ($a[$k] as [$kk, $vv]) $d[(string)self::decode($kk)] = self::decode($vv); return new JDict($d);
                case '$object': $a = (array)$a[$k]; break;
            }
        }
        return new JDict(array_map([self::class, 'decode'], $a));
    }

    /** @throws \RuntimeException when the case uses something this library has no counterpart for */
    public static function environment(object $rec): Environment
    {
        $o = (array)($rec->env ?? []);
        $args = ['trimBlocks' => false, 'lstripBlocks' => false];
        $unsupported = [];
        $known = ['jinja2.ext.ExprStmtExtension', 'jinja2.ext.LoopControlExtension', 'jinja2.ext.WithExtension', 'jinja2.ext.AutoEscapeExtension'];
        foreach ($o as $k => $v) {
            switch ($k) {
                case 'trim_blocks': $args['trimBlocks'] = $v; break;
                case 'lstrip_blocks': $args['lstripBlocks'] = $v; break;
                case 'sandbox': case 'optimized': case 'globals': break;
                case 'autoescape': $args['autoescape'] = $v === true ? true : throw new \RuntimeException('unsupported environment option: callable autoescape'); break;
                case 'keep_trailing_newline': $args['keepTrailingNewline'] = $v; break;
                case 'newline_sequence': $args['newlineSequence'] = $v; break;
                case 'line_statement_prefix': $args['lineStatementPrefix'] = $v; break;
                case 'line_comment_prefix': $args['lineCommentPrefix'] = $v; break;
                case 'block_start_string': $args['blockStart'] = $v; break;
                case 'block_end_string': $args['blockEnd'] = $v; break;
                case 'variable_start_string': $args['variableStart'] = $v; break;
                case 'variable_end_string': $args['variableEnd'] = $v; break;
                case 'comment_start_string': $args['commentStart'] = $v; break;
                case 'comment_end_string': $args['commentEnd'] = $v; break;
                case 'undefined':
                    $args['undefined'] = ['Undefined' => Undefined::class, 'LoggingUndefined' => Undefined::class, 'StrictUndefined' => StrictUndefined::class,
                        'ChainableUndefined' => ChainableUndefined::class, 'DebugUndefined' => DebugUndefined::class][$v] ?? $unsupported[] = "undefined $v";
                    break;
                case 'extensions': foreach ($v as $e) if (!in_array($e, $known, true)) $unsupported[] = "extension $e"; break;
                default: $unsupported[] = $k;
            }
        }
        if ($unsupported) throw new \RuntimeException('unsupported environment option: ' . implode(', ', $unsupported));
        $env = new Environment(...$args, loader: new ArrayLoader((array)($rec->templates ?? [])));
        foreach ((array)($o['globals'] ?? []) as $n => $v) $env->addGlobal($n, self::decode($v));
        foreach ((array)($rec->template_globals ?? []) as $n => $v) $env->addGlobal($n, self::decode($v));
        return $env;
    }

    private static function kind(string $class): string
    {
        return match ($class) {
            'TemplateSyntaxError', 'TemplateAssertionError' => TemplateSyntaxError::class,
            'UndefinedError' => UndefinedError::class,
            'SecurityError' => SecurityError::class,
            'TemplateNotFound', 'TemplatesNotFound' => TemplateNotFound::class,
            'TemplateRuntimeError' => TemplateRuntimeError::class,
            default => TemplateError::class,
        };
    }

    /** @return ?string null if this library does what jinja2 did, else why not */
    public static function run(object $rec): ?string
    {
        try {
            $env = self::environment($rec);
        } catch (\RuntimeException $e) {
            return $e->getMessage();
        }
        $ctx = [];
        foreach ((array)$rec->context as $k => $v) $ctx[$k] = self::decode($v);
        try {
            $t = isset($rec->name) ? $env->load($rec->name) : $env->fromString($rec->source);
            $got = $t->render($ctx);
        } catch (TemplateError $e) {
            if (!isset($rec->error)) return 'jinja2 rendered ' . json_encode($rec->output) . ', got ' . $e::class . ': ' . $e->getMessage();
            $want = self::kind($rec->error->class);
            return $e instanceof $want ? null : "jinja2 raised {$rec->error->class}: {$rec->error->message}; got " . $e::class . ': ' . $e->getMessage();
        } catch (\Throwable $e) {
            if (isset($rec->error) && self::kind($rec->error->class) === TemplateError::class) return null;   // (PHP's own error where PHP raises one)
            return 'not a TemplateError: ' . $e::class . ': ' . $e->getMessage();
        }
        if (isset($rec->error)) return "jinja2 raised {$rec->error->class}: {$rec->error->message}; rendered " . json_encode($got);
        return $got === $rec->output ? null : 'expected ' . json_encode($rec->output) . ', got ' . json_encode($got);
    }
}
