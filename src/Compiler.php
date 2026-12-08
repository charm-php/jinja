<?php
namespace Charm\Jinja;

/**
 * @internal Turns the syntax tree of Parser into PHP source: a template is `return ['body' => static function (Runtime $r): string {...}, 'blocks' => [...]]`.
 * Statements and expressions are inlined as PHP; loops are foreach; the variables of loops and macros are PHP locals, those of the top level
 * live in the context array ($c, as in jinja2's context). The file is included, so opcache holds the executable form.
 */
final class Compiler
{
    private const H = 'static function (\\Charm\\Jinja\\Runtime $r): string {';
    /** @var list<array{vars: array<string, array{0: string, 1: bool}>, top: bool, inits: list<string>}> compile-time scopes: name => [php local, may be unassigned] */
    private array $scopes = [];
    private int $n = 0;
    private int $loops = 0;   // loops open in the PHP function being generated
    /** @var array<string, string> */
    private array $blocks = [];

    /** @return string PHP source of the compiled template */
    public function generate(array $nodes): string
    {
        $this->scopes = [['vars' => [], 'top' => true, 'inits' => []]];
        $body = $this->function($nodes);
        $blocks = [];
        foreach ($this->blocks as $name => $code) $blocks[] = var_export($name, true) . " => $code";
        return "<?php\nreturn ['body' => $body, 'blocks' => [" . implode(",\n", $blocks) . "]];\n";
    }

    /** a PHP function for a list of nodes (the template, a block) */
    private function function(array $nodes): string
    {
        $saved = [$this->scopes, $this->loops];
        $this->scopes = [$this->scopes[0]];
        $this->loops = 0;
        $code = $this->body($nodes);
        [$this->scopes, $this->loops] = $saved;
        return self::H . "\n" . self::prologue() . "try {\n$code} catch (\\Charm\\Jinja\\TemplateError \$e) { \$e->templateLine ??= \$ln; throw \$e; }\nreturn \$o;\n}";
    }

    private static function prologue(): string
    {
        return "\$c = &\$r->c; \$o = ''; \$U = \\Charm\\Jinja\\Unassigned::U; \$ln = 0;\n";
    }

    private static function s(mixed $v): string
    {
        return var_export($v, true);
    }

    private function tmp(): string
    {
        return '$t' . ++$this->n;
    }

    // --- scopes

    private function push(bool $top = false): void
    {
        $this->scopes[] = ['vars' => [], 'top' => $top, 'inits' => []];
    }

    /** @return string the initialisations the scope's locals need, and pops it */
    private function pop(): string
    {
        $s = array_pop($this->scopes);
        return implode('', $s['inits']);
    }

    private function declare(string $name, bool $maybeUnset): string
    {
        $i = count($this->scopes) - 1;
        if (isset($this->scopes[$i]['vars'][$name])) return $this->scopes[$i]['vars'][$name][0];
        $v = '$v' . ++$this->n;
        $this->scopes[$i]['vars'][$name] = [$v, $maybeUnset];
        if ($maybeUnset) $this->scopes[$i]['inits'][] = "$v = \$U;\n";
        return $v;
    }

    private function read(string $name, ?int $from = null): string
    {
        for ($i = $from ?? count($this->scopes) - 1; $i >= 0; $i--) {
            if ($this->scopes[$i]['top']) break;
            if (isset($this->scopes[$i]['vars'][$name])) {
                [$v, $maybe] = $this->scopes[$i]['vars'][$name];
                return $maybe ? "($v === \$U ? " . $this->read($name, $i - 1) . " : $v)" : $v;
            }
        }
        return '(' . '$c[' . self::s($name) . "] ?? \\Charm\\Jinja\\Runtime::miss(\$c, " . self::s($name) . '))';
    }

    /** the code that stores a value in a name */
    private function store(string $name, string $value): string
    {
        $top = $this->scopes[count($this->scopes) - 1]['top'];
        if ($top) return '$c[' . self::s($name) . "] = $value;\n";
        return $this->declare($name, true) . " = $value;\n";
    }

    private function visibleLocals(): string
    {
        $out = [];
        foreach ($this->scopes as $s) foreach ($s['vars'] as $name => [$v]) $out[$name] = self::s($name) . " => $v";
        return '[' . implode(', ', $out) . ']';
    }

    // --- statements

    private function body(array $nodes): string
    {
        $out = '';
        $text = '';
        foreach ($nodes as $n) {
            if ($n[0] === 'text') { $text .= $n[1]; continue; }
            if ($text !== '') { $out .= '$o .= ' . self::s($text) . ";\n"; $text = ''; }
            if (isset($n['line'])) $out .= "\$ln = {$n['line']};\n";
            $out .= $this->stmt($n);
        }
        if ($text !== '') $out .= '$o .= ' . self::s($text) . ";\n";
        return $out;
    }

    /** the code that runs $nodes with their output captured in $into */
    private function capture(array $nodes, string $into): string
    {
        $save = $this->tmp();
        return "$save = \$o; \$o = '';\n" . $this->body($nodes) . "$into = \$o; \$o = $save;\n";
    }

    private function stmt(array $n): string
    {
        switch ($n[0]) {
            case 'print':
                [$e, $t] = $this->expr($n[1]);
                return '$o .= ' . ($t === 's' ? $e : "\\Charm\\Jinja\\Runtime::str($e)") . ";\n";
            case 'group':
                return $this->body($n[1]);
            case 'if':
                $out = '';
                foreach ($n[1] as $i => [$cond, $nodes]) {
                    [$c, $t] = $this->expr($cond);
                    $out .= ($i ? ' elseif (' : 'if (') . ($t === 'b' ? $c : "\\Charm\\Jinja\\Runtime::truthy($c)") . ") {\n" . $this->body($nodes) . '}';
                }
                if ($n[2]) $out .= " else {\n" . $this->body($n[2]) . '}';
                return $out . "\n";
            case 'for': return $this->loop($n);
            case 'set':
                [, $names, $valueNode] = $n;
                [$v] = $this->expr($valueNode);
                if (count($names) > 1) {
                    $t = $this->tmp();
                    $out = "$t = \\Charm\\Jinja\\Runtime::unpack($v, " . count($names) . ");\n";
                    foreach ($names as $k => $name) $out .= $this->store($name, "{$t}[$k]");
                    return $out;
                }
                if (str_contains($names[0], '.')) {
                    [$obj, $attr] = explode('.', $names[0], 2);
                    return '\\Charm\\Jinja\\Runtime::setAttr(' . $this->read($obj) . ', ' . self::s($obj) . ', ' . self::s($attr) . ", $v);\n";
                }
                return $this->store($names[0], $v);
            case 'setblock':
                $t = $this->tmp();
                return $this->capture($n[2], $t) . $this->store($n[1], $t);
            case 'macro':
                return $this->store($n[1], $this->macro($n[2], $n[3]));
            case 'break': case 'continue':
                return $this->loops > 0 ? "$n[0];\n" : "throw new \\Charm\\Jinja\\TemplateError('{% $n[0] %} outside of a loop');\n";
            case 'do':
                return $this->expr($n[1])[0] . ";\n";
            case 'callblock':   // {% call(params) f(args) %}body{% endcall %}: f gets the body as its caller()
                [, $params, $call, $nodes] = $n;
                [$f] = $this->expr($call[1]);
                $what = $call[1][0] === 'var' ? "'{$call[1][1]}'" : 'the value';
                $args = [];
                foreach ($call[2] as $a) $args[] = $this->expr($a)[0];
                foreach ($call[3] as $k => $a) $args[] = self::s($k) . ' => ' . $this->expr($a)[0];
                $args[] = "'caller' => " . $this->macro($params, $nodes);
                return '$o .= \\Charm\\Jinja\\Runtime::str($r->call(' . $f . ', [' . implode(', ', $args) . "], " . self::s($what) . "));\n";
            case 'filterblock':   // {% filter name %}body{% endfilter %}
                [, $chain, $var, $nodes] = $n;
                $t = $this->tmp();
                $out = $this->capture($nodes, $t);
                $this->push();
                $this->scopes[count($this->scopes) - 1]['vars'][$var] = [$t, false];
                [$e] = $this->expr($chain);
                $this->pop();
                return $out . "\$o .= \\Charm\\Jinja\\Runtime::str($e);\n";
            case 'block':
                [, $name, $nodes] = $n;
                $this->blocks[$name] = $this->function($nodes);
                return '$o .= $r->renderBlock(' . self::s($name) . ");\n";
            case 'extends':
                return '$r->parent = $r->env->load(\\Charm\\Jinja\\Runtime::str(' . $this->expr($n[1])[0] . "));\n";
            case 'include':
                [, $nameNode, $ignore] = $n;
                $t = $this->tmp();
                return "$t = \$r->env->load(\\Charm\\Jinja\\Runtime::str(" . $this->expr($nameNode)[0] . '), ' . ($ignore ? 'true' : 'false') . ");\n"
                    . "if ($t !== null) \$o .= {$t}->render(\$r->ctx(" . $this->visibleLocals() . ", \$U));\n";
            case 'import':
                return $this->store($n[2], '$r->env->load(\\Charm\\Jinja\\Runtime::str(' . $this->expr($n[1])[0] . '))->module()');
            case 'from':
                $t = $this->tmp();
                $out = "$t = \$r->env->load(\\Charm\\Jinja\\Runtime::str(" . $this->expr($n[1])[0] . "))->module();\n";
                foreach ($n[2] as [$what, $as]) $out .= $this->store($as, "\\Charm\\Jinja\\Runtime::imported($t, " . self::s($what) . ')');
                return $out;
        }
        throw new TemplateError('Unknown node ' . $n[0]);
    }

    /** the PHP expression of a JCallable macro bound to the variables visible now */
    private function macro(array $params, array $nodes): string
    {
        $use = ['$r'];
        foreach ($this->scopes as $s) foreach ($s['vars'] as [$v]) $use[] = $v;
        $savedLoops = $this->loops;
        $this->loops = 0;
        $this->push();
        $pre = $params ? "\$pos = array_values(array_filter(\$args, 'is_int', ARRAY_FILTER_USE_KEY));\n" : '';
        foreach ($params as $k => [$name, $default]) {   // (a default may use the parameters before it)
            $d = $default === null ? 'new \\Charm\\Jinja\\JUndefined(' . self::s($name) . ')' : $this->expr($default)[0];
            $v = $this->declare($name, false);
            $pre .= "$v = array_key_exists($k, \$pos) ? \$pos[$k] : (array_key_exists(" . self::s($name) . ", \$args) ? \$args[" . self::s($name) . "] : $d);\n";
        }
        $caller = $this->declare('caller', true);
        $pre .= "$caller = \$args['caller'] ?? \$U;\n";
        $code = $this->body($nodes);
        $inits = $this->pop();
        $this->loops = $savedLoops;
        return 'new \\Charm\\Jinja\\JCallable(function (...$args) use (' . implode(', ', $use) . "): string {\n" . self::prologue() . $inits
            . "try {\n$pre$code} catch (\\Charm\\Jinja\\TemplateError \$e) { \$e->templateLine ??= \$ln; throw \$e; }\nreturn \$o;\n})";
    }

    private function loop(array $n): string
    {
        [, $targets, $iterNode, $condNode, $bodyNodes, $elseNodes] = $n;
        [$iter] = $this->expr($iterNode);
        $items = $this->tmp();
        $out = "$items = \\Charm\\Jinja\\Runtime::iterable($iter, true);\n";
        $this->push();
        $locals = [];
        foreach ($targets as $t) $locals[$t] = $this->declare($t, false);
        $bind = function (string $it) use ($targets, $locals) {
            if (count($targets) === 1) return "{$locals[$targets[0]]} = $it;\n";
            $u = '$u' . ++$this->n;
            $o = "$u = \\Charm\\Jinja\\Runtime::iterable($it);\n";
            foreach ($targets as $k => $t) $o .= "{$locals[$t]} = $u" . "[$k] ?? new \\Charm\\Jinja\\JUndefined(" . self::s($t) . ");\n";
            return $o;
        };
        $it = '$it' . ++$this->n;
        if ($condNode !== null) {   // the loop filter: loop.* counts the items it keeps
            [$cond, $ct] = $this->expr($condNode);
            $kept = $this->tmp();
            $out .= "$kept = [];\nforeach ($items as $it) {\n" . $bind($it) . 'if (' . ($ct === 'b' ? $cond : "\\Charm\\Jinja\\Runtime::truthy($cond)") . ") {$kept}[] = $it;\n}\n$items = $kept;\n";
        }
        $usesLoop = str_contains(var_export([$bodyNodes, $condNode], true), "'loop'");
        $loopVar = '$loop' . ++$this->n;
        $k = '$k' . $this->n;
        $len = '$len' . $this->n;
        if ($usesLoop) $locals['loop'] = $this->declare('loop', false);
        $this->loops++;
        $body = $this->body($bodyNodes);
        $this->loops--;
        $inits = $this->pop();
        $loopCode = '';
        if ($usesLoop) {
            $l = $loopVar . '->items';
            $loopCode = "{$l}['index0'] = $k; {$l}['index'] = $k + 1; {$l}['revindex'] = $len - $k; {$l}['revindex0'] = $len - $k - 1; {$l}['first'] = $k === 0; {$l}['last'] = $k === $len - 1;\n"
                . "{$l}['previtem'] = $k > 0 ? {$items}[$k - 1] : new \\Charm\\Jinja\\JUndefined('previtem'); {$l}['nextitem'] = $k < $len - 1 ? {$items}[$k + 1] : new \\Charm\\Jinja\\JUndefined('nextitem');\n{$locals['loop']} = $loopVar;\n";
        }
        $else = $this->body($elseNodes);
        $setup = '';
        if ($usesLoop) $setup = "$loopVar = new \\Charm\\Jinja\\JDict(['index0' => 0, 'index' => 1, 'revindex' => $len, 'revindex0' => $len - 1, 'first' => true, 'last' => false, 'length' => $len, 'depth' => 1, 'depth0' => 0, 'previtem' => null, 'nextitem' => null, "
            . "'cycle' => new \\Charm\\Jinja\\JCallable(function (...\$a) use (&$k) { return \$a[$k % count(\$a)]; })]);\n$k = 0;\n";
        return $out . "$len = count($items);\nif ($len === 0) {\n$else} else {\n$items = array_values($items);\n$setup"
            . "foreach ($items as $k => $it) {\n$inits" . $bind($it) . $loopCode . $body . "}\n}\n";
    }

    // --- expressions: [php code, type] with type b (bool) s (string) or ? (any)

    private function expr(array $e): array
    {
        $R = '\\Charm\\Jinja\\Runtime::';
        switch ($e[0]) {
            case 'lit': return [is_string($e[1]) ? self::s($e[1]) : ($e[1] === null ? 'null' : (is_float($e[1]) && !is_finite($e[1]) ? ($e[1] > 0 ? 'INF' : '-INF') : var_export($e[1], true))), is_string($e[1]) ? 's' : (is_bool($e[1]) ? 'b' : '?')];
            case 'undef': return ['new \\Charm\\Jinja\\JUndefined(' . self::s($e[1]) . ')', '?'];
            case 'var': return [$this->read($e[1]), '?'];
            case 'list': return ['[' . implode(', ', array_map(fn($x) => $this->expr($x)[0], $e[1])) . ']', '?'];
            case 'dict':
                $p = [];
                foreach ($e[1] as [$k, $v]) $p[] = ($k[0] === 'lit' && is_string($k[1]) ? self::s($k[1]) : $R . 'key(' . $this->expr($k)[0] . ')') . ' => ' . $this->expr($v)[0];
                return ['new \\Charm\\Jinja\\JDict([' . implode(', ', $p) . '])', '?'];
            case 'cond':
                [$c, $ct] = $this->expr($e[1]);
                return ['(' . ($ct === 'b' ? $c : $R . "truthy($c)") . ' ? ' . $this->expr($e[2])[0] . ' : ' . $this->expr($e[3])[0] . ')', '?'];
            case 'or': case 'and':
                $t = $this->tmp();
                [$a, $at] = $this->expr($e[1]);
                $test = $at === 'b' ? "($t = $a)" : $R . "truthy($t = $a)";
                $b = $this->expr($e[2])[0];
                return [$e[0] === 'or' ? "($test ? $t : $b)" : "($test ? $b : $t)", '?'];
            case 'not':
                [$a, $at] = $this->expr($e[1]);
                return ['!' . ($at === 'b' ? $a : $R . "truthy($a)"), 'b'];
            case 'neg':
                return [$R . 'neg(' . $this->expr($e[1])[0] . ')', '?'];
            case 'cmp':
                return [$R . 'compare(' . self::s($e[1]) . ', ' . $this->expr($e[2])[0] . ', ' . $this->expr($e[3])[0] . ')', 'b'];
            case 'chain':
                return ['(' . $this->expr($e[1])[0] . ' ? ' . $R . 'compare(' . self::s($e[2]) . ', ' . $this->expr($e[1][3])[0] . ', ' . $this->expr($e[3])[0] . ') : false)', 'b'];
            case 'in':
                return [$R . 'contains(' . $this->expr($e[2])[0] . ', ' . $this->expr($e[1])[0] . ')', 'b'];
            case 'bin':
                [$a, $at] = $this->expr($e[2]);
                [$b, $bt] = $this->expr($e[3]);
                if ($e[1] === '~') return [($at === 's' ? $a : $R . "str($a)") . ' . ' . ($bt === 's' ? $b : $R . "str($b)"), 's'];
                return [$R . 'binary(' . self::s($e[1]) . ", $a, $b)", '?'];
            case 'attr': return ['$r->attr(' . $this->expr($e[1])[0] . ', ' . self::s($e[2]) . ')', '?'];
            case 'item': return ['$r->item(' . $this->expr($e[1])[0] . ', ' . $this->expr($e[2])[0] . ')', '?'];
            case 'slice':
                $part = fn($x) => $x ? $this->expr($x)[0] : 'null';
                return [$R . 'slice(' . $this->expr($e[1])[0] . ', ' . $part($e[2]) . ', ' . $part($e[3]) . ', ' . $part($e[4]) . ')', '?'];
            case 'call':
                $what = $e[1][0] === 'var' ? "'{$e[1][1]}'" : 'the value';
                $args = [];
                foreach ($e[2] as $a) $args[] = $this->expr($a)[0];
                foreach ($e[3] as $k => $a) $args[] = self::s($k) . ' => ' . $this->expr($a)[0];
                return ['$r->call(' . $this->expr($e[1])[0] . ', [' . implode(', ', $args) . '], ' . self::s($what) . ')', '?'];
            case 'filter':
                $args = implode(', ', array_map(fn($x) => $this->expr($x)[0], $e[3]));
                $kw = [];
                foreach ($e[4] as $k => $a) $kw[] = self::s($k) . ' => ' . $this->expr($a)[0];
                return ['$r->filter(' . self::s($e[1]) . ', ' . $this->expr($e[2])[0] . ", [$args], [" . implode(', ', $kw) . '])', '?'];
            case 'test':
                $args = implode(', ', array_map(fn($x) => $this->expr($x)[0], $e[3]));
                return [($e[4] ? '!' : '') . '$r->test(' . self::s($e[1]) . ', ' . $this->expr($e[2])[0] . ", [$args])", 'b'];
        }
        throw new TemplateError('Unknown expression ' . $e[0]);
    }
}
