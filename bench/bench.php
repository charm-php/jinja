<?php
// php bench/bench.php   (render a chat template of 20 messages with tools, and a loop-heavy template; renders per second)
require __DIR__ . '/../vendor/autoload.php';
use Charm\Jinja\Environment;

$env = Environment::huggingFace(new DateTimeImmutable('2026-12-05'));
$chat = $env->fromString(file_get_contents(__DIR__ . '/../tests/data/templates/qwen2_5.jinja'));
$loop = $env->fromString(file_get_contents(__DIR__ . '/loop.jinja'));
$messages = [['role' => 'system', 'content' => 'You are a helpful assistant.']];
for ($i = 0; $i < 9; $i++) {
    $messages[] = ['role' => 'user', 'content' => "Question $i: what is the weather in Oslo today, and should I bring an umbrella?"];
    $messages[] = ['role' => 'assistant', 'content' => '', 'tool_calls' => [['function' => ['name' => 'get_weather', 'arguments' => ['city' => 'Oslo', 'day' => $i]]]]];
    $messages[] = ['role' => 'tool', 'content' => '{"temp": 4, "rain": true}'];
}
$messages[] = ['role' => 'user', 'content' => 'Thanks!'];
$tools = array_map(fn($n) => ['type' => 'function', 'function' => ['name' => "tool_$n", 'description' => 'Does thing ' . $n, 'parameters' => ['type' => 'object', 'properties' => ['city' => ['type' => 'string'], 'day' => ['type' => 'integer']], 'required' => ['city']]]], range(1, 5));
$rows = array_map(fn($i) => ['n' => $i, 'name' => "row$i", 'tags' => ['a', 'b', "t$i"]], range(1, 500));

if (getenv('DUMP')) {   // write the outputs, to compare with research/bench.py
    file_put_contents(getenv('DUMP') . '.chat', $chat->render(['messages' => $messages, 'tools' => $tools, 'add_generation_prompt' => true]));
    file_put_contents(getenv('DUMP') . '.loop', $loop->render(['rows' => $rows]));
    exit;
}

function bench(string $name, Closure $f): void
{
    $f();
    $n = 0;
    $t = hrtime(true);
    while (hrtime(true) - $t < 2e9) { $f(); $n++; }
    printf("%-34s %9.1f renders/s\n", $name, $n / ((hrtime(true) - $t) / 1e9));
}
echo 'PHP ', PHP_VERSION, ' opcache.enable_cli=', ini_get('opcache.enable_cli') ?: '0', ' jit=', ini_get('opcache.jit') ?: 'off', "\n";
echo 'messages: ', count($messages), ', output bytes: ', strlen($chat->render(['messages' => $messages, 'tools' => $tools, 'add_generation_prompt' => true])), "\n";
bench('chat (20+ messages, 5 tools)', fn() => $chat->render(['messages' => $messages, 'tools' => $tools, 'add_generation_prompt' => true]));
bench('loop-heavy (500 rows)', fn() => $loop->render(['rows' => $rows]));
bench('compile chat template (no cache)', fn() => (new Environment(true, true, true, cache: false))->fromString(file_get_contents(__DIR__ . '/../tests/data/templates/qwen2_5.jinja')));
