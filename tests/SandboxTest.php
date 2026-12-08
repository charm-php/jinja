<?php
namespace Charm\Jinja\Tests;

use Charm\Jinja\{Environment, SecurityError, TemplateError};
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class Danger
{
    public static bool $called = false;
    public string $name = 'visible';
    public array $tags = ['a', 'b'];
    protected string $prot = 'protected';
    private string $priv = 'private';
    public function boom(): string { self::$called = true; return 'BOOM'; }
    public function getName(): string { self::$called = true; return 'method'; }
    public function __toString(): string { self::$called = true; return 'TOSTRING'; }
    public static function stat(): string { self::$called = true; return 'STATIC'; }
}

/** A template reaches what it is given: public properties of context objects and registered callables, nothing else. */
final class SandboxTest extends TestCase
{
    private function render(string $tpl, array $ctx = [], ?Environment $env = null): string
    {
        return ($env ?? new Environment())->fromString($tpl)->render($ctx);
    }

    protected function setUp(): void
    {
        Danger::$called = false;
    }

    public function testPublicPropertiesOnly(): void
    {
        $o = new Danger();
        $this->assertSame('visible|a,b|', $this->render('{{ o.name }}|{{ o.tags|join(",") }}|{{ o.prot }}{{ o.priv }}', ['o' => $o]));
    }

    #[DataProvider('unreachable')]
    public function testMethodsAndPhpAreNotReachable(string $tpl): void
    {
        try {
            $out = $this->render($tpl, ['o' => new Danger(), 's' => 'system', 'f' => 'strlen', 'arr' => ['Charm\Jinja\Tests\Danger', 'stat'], 'cls' => 'Charm\Jinja\Tests\Danger']);
        } catch (TemplateError) {
            $out = '';
        }
        $this->assertFalse(Danger::$called, "$tpl ran PHP code");
        $this->assertStringNotContainsString('BOOM', $out);
        $this->assertStringNotContainsString('TOSTRING', $out);
        $this->assertStringNotContainsString('STATIC', $out);
    }

    public static function unreachable(): iterable
    {
        foreach ([
            '{{ o.boom() }}', '{{ o.getName() }}', '{{ o.getName }}', '{{ o["boom"]() }}', '{{ o.__toString() }}', '{{ o|string }}', '{{ o ~ "" }}', '{{ o.stat() }}',
            '{{ s("id") }}', '{{ f("x") }}', '{{ arr() }}', '{{ cls.stat() }}', '{{ system("id") }}', '{{ strlen("x") }}', '{{ exec("id") }}', '{{ phpinfo() }}',
            '{{ o|attr("boom")() }}', '{{ o.__class__ }}', '{{ o.__class__.stat() }}', '{{ o|map("boom")|list }}', '{{ [1]|map("system")|list }}', '{{ [1]|select("system")|list }}',
            '{{ "x"|attr("__class__") }}', '{{ x.__construct() }}', '{{ o.name.__class__ }}', '{{ "{0.boom}".format(o) }}', '{{ "{0.__toString}".format(o) }}',
            '{% for k, v in o.items() %}{{ v }}{% endfor %}', '{{ o|tojson }}', '{{ o|list }}', '{{ o|length }}', '{{ namespace.__class__ }}', '{{ range.__call__ }}',
        ] as $t) yield $t => [$t];
    }

    public function testRegisteredCallablesWork(): void
    {
        $env = new Environment();
        $env->addGlobal('greet', fn(string $w) => "Hello, $w");
        $env->addFilter('shout', fn(string $s) => strtoupper($s));
        $this->assertSame('Hello, x|ABC|ctx', $this->render('{{ greet("x") }}|{{ "abc"|shout }}|{{ f() }}', ['f' => fn() => 'ctx'], $env));
    }

    public function testStringsAndArraysAreNotCallable(): void
    {
        foreach (['s', 'arr'] as $v) {
            $this->expectException(TemplateError::class);
            $this->render("{{ $v() }}", ['s' => 'phpinfo', 'arr' => ['Charm\Jinja\Tests\Danger', 'stat']]);
        }
    }

    #[DataProvider('mutators')]
    public function testListsAndDictsAreImmutable(string $tpl): void
    {
        $ctx = ['l' => [3, 1, 2], 'd' => ['a' => 1]];
        $before = $ctx;
        try {
            $this->render($tpl, $ctx);
            $this->fail("$tpl was allowed");
        } catch (SecurityError) {
        }
        $this->assertSame($before, $ctx);
    }

    public static function mutators(): iterable
    {
        foreach ([
            '{{ l.append(1) }}', '{{ l.pop() }}', '{{ l.clear() }}', '{{ l.extend([1]) }}', '{{ l.insert(0, 1) }}', '{{ l.remove(1) }}', '{{ l.reverse() }}', '{{ l.sort() }}',
            '{{ d.update({"b": 2}) }}', '{{ d.pop("a") }}', '{{ d.clear() }}', '{{ d.popitem() }}', '{{ d.setdefault("z", 1) }}', '{% do l.append(1) %}', '{% set _ = d.update({}) %}',
            '{{ l|attr("append")(1) }}',
        ] as $t) yield $t => [$t];
    }

    public function testDunderAttributesAreEmptyAndNotUsable(): void
    {
        $this->assertSame('', $this->render('{{ x.__class__ }}', ['x' => 42]));
        $this->expectException(SecurityError::class);
        $this->render('{{ x.__class__.__subclasses__() }}', ['x' => 42]);
    }

    public function testRangeIsBounded(): void
    {
        $this->expectException(TemplateError::class);
        $this->render('{% for i in range(10000000000) %}{% endfor %}');
    }

    public function testTemplatesCannotLeaveTheLoader(): void
    {
        $env = new Environment(loader: new \Charm\Jinja\DirectoryLoader(__DIR__ . '/data/templates'));
        $this->expectException(TemplateError::class);
        $this->render('{% include "../../composer.json" %}', [], $env);
    }
}
