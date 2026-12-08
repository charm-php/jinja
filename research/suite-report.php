<?php
// php research/suite-report.php [--write]: runs the jinja2 suite replay; --write regenerates tests/data/jinja2-suite-xfail.json
// (only ever to record new gaps knowingly, or to drop cases that pass) and prints the README ledger table.
require __DIR__ . '/../vendor/autoload.php';
require __DIR__ . '/../tests/Jinja2Suite.php';
use Charm\Jinja\Tests\Jinja2Suite;

$stats = []; $xfail = []; $pysem = Jinja2Suite::pythonSemantics();
foreach (Jinja2Suite::cases() as $id => $rec) {
    $file = explode('::', $id)[0];
    $stats[$file] ??= ['portable' => 0, 'pass' => 0, 'fail' => 0, 'pysem' => 0, 'unportable' => 0];
    if ($rec->unportable) { $stats[$file]['unportable']++; continue; }
    $stats[$file]['portable']++;
    if (isset($pysem[$id])) { $stats[$file]['pysem']++; continue; }
    $why = Jinja2Suite::run($rec);
    if ($why === null) $stats[$file]['pass']++; else { $stats[$file]['fail']++; $xfail[$id] = substr(strtok($why, "\n"), 0, 160); }
}
if (in_array('--new', $argv)) { $old = Jinja2Suite::expectedFailures(); foreach ($xfail as $id => $why) if (!isset($old[$id])) echo "NEW FAIL $id: $why\n"; foreach ($old as $id => $why) if (!isset($xfail[$id]) && !isset($old[$id]['x'])) echo "NOW PASSES $id\n"; }
if (in_array('--write', $argv)) file_put_contents(__DIR__ . '/../tests/data/jinja2-suite-xfail.json', json_encode($xfail, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n");
echo "| jinja2 test file | cases | portable | passing | Python semantics | expected to fail | unportable |\n|---|---:|---:|---:|---:|---:|---:|\n";
$t = array_fill_keys(['portable', 'pass', 'fail', 'pysem', 'unportable'], 0);
foreach ($stats as $f => $s) {
    echo "| $f | " . ($s['portable'] + $s['unportable']) . " | {$s['portable']} | {$s['pass']} | {$s['pysem']} | {$s['fail']} | {$s['unportable']} |\n";
    foreach ($t as $k => $_) $t[$k] += $s[$k];
}
echo "| **total** | " . ($t['portable'] + $t['unportable']) . " | {$t['portable']} | {$t['pass']} | {$t['pysem']} | {$t['fail']} | {$t['unportable']} |\n";
