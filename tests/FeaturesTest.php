<?php
namespace Charm\Jinja\Tests;

use Charm\Jinja\{DebugUndefined, Environment, Markup, Runtime, StrictUndefined, TemplateError, UndefinedError};
use PHPUnit\Framework\TestCase;

/** The options and values of this library's own API (jinja2's behaviour is covered by the jinja2 suite and the corpus). */
final class FeaturesTest extends TestCase
{
    public function testBuiltinNamesAreTheOnesTheSwitchesHave(): void
    {
        $src = file_get_contents(__DIR__ . '/../src/Runtime.php');
        preg_match('/public function filter\(.*?public function test\(/s', $src, $f);
        preg_match('/public function test\(.*?public static function strftime/s', $src, $t);
        preg_match_all("/case '(\w+)'/", $f[0], $fm);
        preg_match_all("/(?:^|[,\s])'(\w+)'(?=[^=\n]*=>)/m", $t[0], $tm);
        $this->assertSame([], array_diff(array_unique($fm[1]), Runtime::FILTERS), 'a filter the compiler does not know');
        $this->assertSame([], array_diff(Runtime::FILTERS, array_unique($fm[1])), 'a filter that is not implemented');
        $this->assertSame([], array_diff(array_unique($tm[1]), Runtime::TESTS), 'a test the compiler does not know');
    }

    public function testMarkupInTheContextIsNotEscaped(): void
    {
        $env = new Environment(autoescape: true);
        $this->assertSame('<b>&lt;i&gt;', $env->fromString('{{ a }}{{ b }}')->render(['a' => new Markup('<b>'), 'b' => '<i>']));
        $this->assertSame('&lt;a&gt;|<a>', $env->fromString('{{ x }}|{{ x|safe }}')->render(['x' => '<a>']));
        $this->assertSame('<p>&lt;x&gt;</p>', (string)$env->fromString('{% macro p(t) %}<p>{{ t }}</p>{% endmacro %}{{ p("<x>") }}')->render([]));
    }

    public function testAutoescapeBlockAndOption(): void
    {
        $this->assertSame('<|&lt;|<', (new Environment())->fromString('{{ "<" }}|{% autoescape true %}{{ "<" }}{% endautoescape %}|{{ "<" }}')->render([]));
        $this->assertSame('&lt;|<|&lt;', (new Environment(autoescape: true))->fromString('{{ "<" }}|{% autoescape false %}{{ "<" }}{% endautoescape %}|{{ "<" }}')->render([]));
    }

    public function testUndefinedClasses(): void
    {
        $this->assertSame('{{ missing }}', (new Environment(undefined: DebugUndefined::class))->fromString('{{ missing }}')->render([]));
        $this->expectException(UndefinedError::class);
        (new Environment(undefined: StrictUndefined::class))->fromString('{{ missing }}')->render([]);
    }

    public function testDelimitersAndLineStatements(): void
    {
        $env = new Environment(blockStart: '<%', blockEnd: '%>', variableStart: '${', variableEnd: '}', commentStart: '<#', commentEnd: '#>', lineStatementPrefix: '%', lineCommentPrefix: '##');
        $this->assertSame("1-2-\n\n", $env->fromString("<% for i in [1, 2] %>\${i}-<% endfor %>\n% if true\n<# c #>\n% endif\n## gone\n")->render([]));
    }

    public function testMutationIsRefusedEverywhere(): void
    {
        $this->expectException(TemplateError::class);
        (new Environment())->fromString('{% set l = [1] %}{{ l.append(2) }}')->render([]);
    }

    public function testNamespaceIsTheWayToKeepState(): void
    {
        $this->assertSame('6', (new Environment())->fromString('{% set ns = namespace(n=0) %}{% for i in [1, 2, 3] %}{% set ns.n = ns.n + i %}{% endfor %}{{ ns.n }}')->render([]));
    }
}
