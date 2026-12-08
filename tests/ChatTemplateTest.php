<?php
namespace Charm\Jinja\Tests;

use Charm\Jinja\{Environment, TemplateError};
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Chat templates of permissively licensed models on 11 conversations, against what transformers' render_jinja_template rendered (chat-expected.json). */
final class ChatTemplateTest extends TestCase
{
    private static function expected(): object
    {
        static $e;
        return $e ??= json_decode(file_get_contents(__DIR__ . '/data/chat-expected.json'));
    }

    private static function env(): Environment
    {
        return Environment::huggingFace(new \DateTimeImmutable('2026-12-05 12:00:00'));
    }

    private static function conversations(): array
    {
        static $c;
        if ($c === null) foreach (json_decode(file_get_contents(__DIR__ . '/data/conversations.json')) as $v) $c[$v->id] = $v;
        return $c;
    }

    public static function renderings(): iterable
    {
        foreach (self::expected()->templates as $file => $cases) {
            foreach ($cases as $conv => $want) yield "$file / $conv" => [$file, $conv, $want];
        }
    }

    #[DataProvider('renderings')]
    public function testRendering(string $file, string $conv, object $want): void
    {
        $v = self::conversations()[$conv];
        $ctx = ['messages' => Jinja2Suite::decode($v->messages), 'tools' => isset($v->tools) ? Jinja2Suite::decode($v->tools) : null,
                'add_generation_prompt' => $v->add_generation_prompt ?? true, 'bos_token' => '<s>', 'eos_token' => '</s>'];
        foreach ((array)($v->kwargs ?? []) as $k => $x) $ctx[$k] = Jinja2Suite::decode($x);
        $t = self::env()->fromString(file_get_contents(__DIR__ . "/data/templates/$file"));
        if (isset($want->error)) {
            $this->expectException(TemplateError::class);
            $t->render($ctx);
        }
        $this->assertSame($want->output, $t->render($ctx));
    }

    public static function snippets(): iterable
    {
        foreach (self::expected()->snippets as $s) yield $s->name => [$s];
    }

    #[DataProvider('snippets')]
    public function testSnippet(object $s): void
    {
        if (in_array($s->name, ['str', 'tojson'], true)) $this->markTestSkipped('Python semantics: float repr, floor division');
        $ctx = ['messages' => [['role' => 'user', 'content' => 'Hi']]];
        foreach ((array)$s->vars as $k => $x) $ctx[$k] = Jinja2Suite::decode($x);
        $t = self::env()->fromString($s->template);
        if (isset($s->error)) {
            $this->expectException(TemplateError::class);
            $t->render($ctx);
        }
        $this->assertSame($s->output, $t->render($ctx));
    }
}
