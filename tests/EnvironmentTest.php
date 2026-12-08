<?php
namespace Charm\Jinja\Tests;

use Charm\Jinja\{ArrayLoader, DirectoryLoader, Environment, TemplateError};
use PHPUnit\Framework\TestCase;

final class EnvironmentTest extends TestCase
{
    private function env(): Environment
    {
        return new Environment(cache: false);
    }

    public function testFiltersTestsAndGlobals(): void
    {
        $env = $this->env()
            ->addFilter('shout', fn(string $s, string $end = '!') => strtoupper($s) . $end)
            ->addFilter('total', fn(array $a) => array_sum($a))
            ->addTest('short', fn(string $s, int $n = 3) => strlen($s) <= $n)
            ->addGlobal('greet', fn(string $who, string $greeting = 'Hello') => "$greeting, $who")
            ->addGlobal('site', ['name' => 'x', 'tags' => ['a']]);
        $t = $env->fromString("{{ 'hi' | shout }}{{ 'hi' | shout(end='?') }}{{ [1, 2] | total }}{{ 'ab' is short }}{{ 'abcdef' is short(2) }}|{{ greet('Frode') }}{{ greet('Frode', greeting='Hi') }}|{{ site.name }}{{ site.tags[0] }}");
        $this->assertSame('HI!HI?3TrueFalse|Hello, FrodeHi, Frode|xa', $t->render());
    }

    public function testCustomFunctionsReceiveAndReturnPlainValues(): void
    {
        $seen = null;
        $env = $this->env()->addGlobal('probe', function ($v) use (&$seen) { $seen = $v; return ['k' => [1, 2]]; });
        $out = $env->fromString("{{ probe({'a': [1, {'b': 2}]}) | tojson }}")->render();
        $this->assertSame(['a' => [1, ['b' => 2]]], $seen);
        $this->assertSame('{"k": [1, 2]}', $out);
    }

    public function testContextObjectsAndEmptyArrays(): void
    {
        $o = new \stdClass();
        $o->name = 'n';
        $o->list = [1, 2];
        $t = $this->env()->fromString("{{ o.name }}{{ o.list | length }}{{ [] | length }}");
        $this->assertSame('n20', $t->render(['o' => $o]));
    }

    public function testHuggingFaceEnvironment(): void
    {
        $env = Environment::huggingFace(new \DateTimeImmutable('2026-12-05 12:00:00'));
        $this->assertSame("a\nb\n2026-12-05", $env->fromString("{% if true %}\na\n{% endif %}\n  {% if true %}\nb\n  {% endif %}\n{{ strftime_now('%Y-%m-%d') }}")->render());
        try {
            $env->fromString("{{ raise_exception('no system role') }}")->render();
            $this->fail('no exception');
        } catch (TemplateError $e) {
            $this->assertSame('no system role', $e->getMessage());
        }
    }

    public function testErrorLines(): void
    {
        $cases = [
            ["a\nb\n{{ nothing.attr }}", 3],
            ["{% for x in [1] %}\n\n  {{ x.y.z }}\n{% endfor %}", 3],
            ["a\n{% if true %}\nb", 2],
            ["a\n\n{% frobnicate %}", 3],
            ["x\n{{ 1 + }}", 2],
            ["{% macro m() %}\n{{ nope() }}\n{% endmacro %}\n{{ m() }}", 2],
        ];
        foreach ($cases as [$src, $line]) {
            try {
                $this->env()->fromString($src)->render();
                $this->fail("no error: $src");
            } catch (TemplateError $e) {
                $this->assertSame($line, $e->getTemplateLine(), $src . ' => ' . $e->getMessage());
            }
        }
    }

    public function testLoaderTemplates(): void
    {
        $env = new Environment(loader: new ArrayLoader(['a' => '{% extends "b" %}{% block x %}A{{ super() }}{% endblock %}', 'b' => '[{% block x %}B{% endblock %}]']), cache: false);
        $this->assertSame('[AB]', $env->load('a')->render());
        $this->expectException(TemplateError::class);
        $env->load('missing');
    }

    public function testDirectoryLoaderRefusesEscapes(): void
    {
        $l = new DirectoryLoader(__DIR__);
        $this->assertNull($l->source('../composer.json'));
        $this->assertNull($l->source('/etc/passwd'));
        $this->assertNotNull($l->source('data/conversations.json'));
    }

    public function testLoggerHearsAboutCompilesAndCacheFailures(): void
    {
        if (!interface_exists(\Psr\Log\LoggerInterface::class)) $this->markTestSkipped('psr/log is not installed');
        $log = new class extends \Psr\Log\AbstractLogger {
            public array $lines = [];
            public function log($level, string|\Stringable $message, array $context = []): void { $this->lines[] = "$level: $message"; }
        };
        $file = sys_get_temp_dir() . '/charm-jinja-log-' . getmypid();
        file_put_contents($file, 'x');
        try {
            $env = new Environment(cache: "$file/sub", logger: $log);
            $env->fromString('a');
            $env->fromString('a');
        } finally { unlink($file); }
        $this->assertCount(2, $log->lines);
        $this->assertStringStartsWith('debug: ', $log->lines[0]);
        $this->assertStringStartsWith('warning: ', $log->lines[1]);
    }

    public function testRunsWithoutAnyPsrPackage(): void
    {
        // the default path (filesystem cache, no logger) never touches a Psr interface; this runs the same code as everywhere else
        $env = new Environment(cache: false);
        $this->assertSame('3', $env->fromString('{{ 1 + 2 }}')->render());
    }
}
