<?php
// Renders the Skein chat-template corpus (templates x conversations, expected outputs recorded from transformers) with charm/jinja.
// usage: php research/chat-corpus.php <templates dir> <conversations.json> <cases.json> [-v]
require __DIR__ . '/../vendor/autoload.php';
require __DIR__ . '/../tests/Jinja2Suite.php';
use Charm\Jinja\{Environment, TemplateError};
use Charm\Jinja\Tests\Jinja2Suite;

[, $tdir, $convPath, $casePath] = $argv;
$verbose = in_array('-v', $argv, true);
$convs = [];
foreach (json_decode(file_get_contents($convPath)) as $c) $convs[$c->id] = $c;
$cases = json_decode(file_get_contents($casePath))->cases;
$env = Environment::huggingFace(new DateTimeImmutable('2026-12-05 12:00:00'));
$ok = $bad = $errOk = 0; $fails = [];
foreach ($cases as $c) {
    $v = $convs[$c->conversation];
    $ctx = ['messages' => Jinja2Suite::decode($v->messages), 'tools' => isset($v->tools) ? Jinja2Suite::decode($v->tools) : null,
            'add_generation_prompt' => $v->add_generation_prompt ?? true, 'bos_token' => '<s>', 'eos_token' => '</s>'];
    foreach ((array)($v->kwargs ?? []) as $k => $x) $ctx[$k] = Jinja2Suite::decode($x);
    try {
        $got = ['output' => $env->fromString(file_get_contents("$tdir/{$c->template}"))->render($ctx)];
    } catch (TemplateError $e) { $got = ['error' => $e::class . ': ' . $e->getMessage()]; }
    $same = isset($c->error) ? isset($got['error']) : (($got['output'] ?? null) === $c->output);
    if ($same) { $ok++; if (isset($c->error)) $errOk++; continue; }
    $bad++;
    $fails[] = "{$c->template} / {$c->conversation}";
    if ($verbose) {
        echo "== {$c->template} / {$c->conversation}\n";
        if (isset($got['error']) || isset($c->error)) { echo "want: ", $c->error ?? 'output', "\ngot:  ", $got['error'] ?? 'output', "\n"; continue; }
        $w = $c->output; $g = $got['output']; $i = 0; $n = min(strlen($w), strlen($g)); while ($i < $n && $w[$i] === $g[$i]) $i++;
        echo "first difference at byte $i\nwant: ", json_encode(substr($w, max(0, $i - 60), 140)), "\ngot:  ", json_encode(substr($g, max(0, $i - 60), 140)), "\n";
    }
}
echo "$ok equal ($errOk of them errors in both), $bad differ\n";
if (!$verbose) foreach ($fails as $f) echo "  $f\n";
