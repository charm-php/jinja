<?php
namespace Charm\Jinja\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * jinja2 3.1.6's own tests, replayed: tests/data/jinja2-suite.json (research/record.py). A case that is expected to fail
 * is listed in jinja2-suite-xfail.json (research/suite-report.php regenerates it); a listed case that passes fails the suite,
 * so the list only ever shrinks.
 */
final class Jinja2SuiteTest extends TestCase
{
    public static function cases(): iterable
    {
        foreach (Jinja2Suite::cases() as $id => $rec) {
            if (!$rec->unportable) yield $id => [$id, $rec];
        }
    }

    #[DataProvider('cases')]
    public function testCase(string $id, object $rec): void
    {
        if (isset(Jinja2Suite::pythonSemantics()[$id])) $this->markTestSkipped('Python semantics: ' . Jinja2Suite::pythonSemantics()[$id]);
        $why = Jinja2Suite::run($rec);
        $xfail = Jinja2Suite::expectedFailures();
        if (isset($xfail[$id])) {
            $this->assertNotNull($why, "$id passes now: remove it from tests/data/jinja2-suite-xfail.json");
            $this->addToAssertionCount(1);
            return;
        }
        $this->assertNull($why, $rec->source ?? $rec->name);
    }
}
