<?php
namespace Charm\Jinja\Tests;

use Charm\Jinja\{ArrayLoader, Environment, TemplateError};
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The compatibility corpus: tests/data/corpus.json holds what jinja2 renders for each case
 * (regenerate with research/make_corpus.py; see there for how the environments are built).
 */
final class CorpusTest extends TestCase
{
    private static function corpus(): array
    {
        // (decoded as objects, so that an empty {} in a context stays a dict; imported by the engine as such)
        $corpus = json_decode(file_get_contents(__DIR__ . '/data/corpus.json'));
        foreach (['cases', 'unsupported'] as $k) {
            foreach ($corpus->$k as &$c) { $c = (array)$c; $c['vars'] = (array)$c['vars']; }
        }
        foreach ($corpus->templates as &$cases) $cases = (array)$cases;
        return (array)$corpus;
    }

    private static function env(string $kind): Environment
    {
        return $kind === 'hf' ? Environment::huggingFace(new \DateTimeImmutable('2026-12-05 12:00:00')) : new Environment(loader: new ArrayLoader(['inc' => 'INC[{{ x }}]', 'base' => 'A{% block b %}base{% endblock %}Z', 'mac' => '{% macro m() %}M{% endmacro %}']));
    }

    public static function cases(): iterable
    {
        foreach (self::corpus()['cases'] as $c) yield $c['name'] => [$c];
    }

    #[DataProvider('cases')]
    public function testCase(array $c): void
    {
        if (isset($c['pysem'])) $this->markTestSkipped('Python semantics: ' . $c['pysem']);
        try {
            $got = self::env($c['env'])->fromString($c['template'])->render($c['vars']);
        } catch (\Throwable $e) {   // (a TemplateError, or PHP's own error where PHP raises it)
            $this->assertArrayHasKey('error', $c, "jinja2 rendered " . json_encode($c['output'] ?? null) . ", got error: {$e->getMessage()}");
            return;
        }
        $this->assertArrayHasKey('output', $c, 'jinja2 raises ' . ($c['error'] ?? '') . ', rendered ' . json_encode($got));
        $this->assertSame($c['output'], $got);
    }

    public static function unsupported(): iterable
    {
        foreach (self::corpus()['unsupported'] as $c) yield $c['name'] => [$c];
        yield 'nothing' => [null];   // (the list is empty when everything the corpus knows is supported)
    }

    /** jinja2 renders these; charm/jinja says so instead of rendering something else */
    #[DataProvider('unsupported')]
    public function testUnsupportedIsRefused(?array $c): void
    {
        if ($c === null) { $this->addToAssertionCount(1); return; }
        $this->expectException(TemplateError::class);
        self::env($c['env'])->fromString($c['template'])->render($c['vars']);
    }

    public static function chatTemplates(): iterable
    {
        $convs = array_column(array_map(fn($c) => (array)$c, json_decode(file_get_contents(__DIR__ . '/data/conversations.json'))), null, 'id');
        foreach (self::corpus()['templates'] as $file => $cases) {
            foreach ($cases as $id => $want) yield "$file / $id" => [$file, $convs[$id], $want];
        }
    }

    #[DataProvider('chatTemplates')]
    public function testChatTemplate(string $file, array $conv, object $want): void
    {
        $want = (array)$want;
        $env = self::env('hf');
        $vars = (array)($conv['kwargs'] ?? []) + [
            'bos_token' => '<s>', 'eos_token' => '</s>', 'messages' => $conv['messages'], 'tools' => $conv['tools'] ?? null,
            'documents' => null, 'add_generation_prompt' => $conv['add_generation_prompt'] ?? true,
        ];
        try {
            $got = $env->fromString(file_get_contents(__DIR__ . "/data/templates/$file"))->render($vars);
        } catch (TemplateError $e) {
            $this->assertArrayHasKey('error', $want, "jinja2 rendered, got error: {$e->getMessage()}");
            return;
        }
        $this->assertArrayHasKey('output', $want, 'jinja2 raises ' . ($want['error'] ?? '') . ', rendered');
        $this->assertSame($want['output'], $got);
    }
}
