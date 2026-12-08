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
    private array $filters = [];
    private array $tests = [];
    private int $soft = 0;   // inside the branches of an if or an inline if: an unknown filter or test is an error only when it runs
    private bool $dyn = false;   // autoescape may be on at runtime (the environment's option, or an {% autoescape %} block): prints go through $r->out()
    private int $loops = 0;   // loops open in the PHP function being generated
    /** @var array<string, string> */
    private array $blocks = [];

    /** @return string PHP source of the compiled template */
    public function generate(array $nodes, bool $autoescape = false, array $filters = [], array $tests = []): string
    {
        $this->filters = array_flip([...Runtime::FILTERS, ...$filters]);
        $this->tests = array_flip([...Runtime::TESTS, ...$tests]);
        $this->dyn = $autoescape || str_contains(var_export($nodes, true), "'autoescape'");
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

    private function bound(string $name): bool
    {
        foreach ($this->scopes as $sc) if (isset($sc['vars'][$name])) return true;
        return false;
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
        return '(' . '$c[' . self::s($name) . "] ?? \$r->miss(\$c, " . self::s($name) . '))';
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

    /** the code that assigns the value in $v (PHP code) to a target: a name, a namespace attribute, or a tuple of targets */
    private function assign(array $t, string $v): string
    {
        if ($t[0] === 'name') return $this->store($t[1], $v);
        if ($t[0] === 'attr') return '$r->setAttr(' . $this->read($t[1]) . ', ' . self::s($t[1]) . ', ' . self::s($t[2]) . ", $v);\n";
        $u = $this->tmp();
        $out = "$u = \\Charm\\Jinja\\Runtime::unpack($v, " . count($t[1]) . ");\n";
        foreach ($t[1] as $k => $x) $out .= $this->assign($x, "{$u}[$k]");
        return $out;
    }

    /** the names a target binds */
    private static function names(array $t): array
    {
        return $t[0] === 'name' ? [$t[1]] : ($t[0] === 'attr' ? [] : array_merge(...array_map([self::class, 'names'], $t[1])));
    }

    /** @return list<string> the PHP array items of a call's arguments: a, ...splat, 'name' => b, ...kwsplat */
    private function callArgs(array $pos, array $kw): array
    {
        $args = [];
        foreach ($pos as $a) $args[] = $a[0] === 'splat' ? '...\\Charm\\Jinja\\Runtime::iterable(' . $this->expr($a[1])[0] . ')' : $this->expr($a)[0];
        foreach ($kw as $k => $a) $args[] = str_starts_with((string)$k, '**') ? '...\\Charm\\Jinja\\Runtime::dictItems(' . $this->expr($a)[0] . ')' : self::s($k) . ' => ' . $this->expr($a)[0];
        return $args;
    }

    /** under autoescape, captured output is Markup (so printing it does not escape it again) */
    private function wrap(string $var): string
    {
        return $this->dyn ? "if (\$r->esc) $var = new \\Charm\\Jinja\\Markup($var);\n" : '';
    }

    private function stmt(array $n): string
    {
        switch ($n[0]) {
            case 'print':
                [$e, $t] = $this->expr($n[1]);
                return '$o .= ' . ($this->dyn ? "\$r->out($e)" : ($t === 's' ? $e : "\\Charm\\Jinja\\Runtime::str($e)")) . ";\n";
            case 'autoescape':
                $sv = $this->tmp();
                $flag = $this->expr($n[1])[0];
                $this->push();   // (what the block sets is not seen outside it)
                $body = $this->body($n[2]);
                $inits = $this->pop();
                return "$sv = \$r->esc; \$r->esc = \\Charm\\Jinja\\Runtime::truthy($flag);\ntry {\n$inits$body} finally { \$r->esc = $sv; }\n";
            case 'group':
                return $this->body($n[1]);
            case 'if':
                $out = '';
                foreach ($n[1] as $i => [$cond, $nodes]) {
                    [$c, $t] = $this->expr($cond);
                    $this->soft++;
                    $out .= ($i ? ' elseif (' : 'if (') . ($t === 'b' ? $c : "\\Charm\\Jinja\\Runtime::truthy($c)") . ") {\n" . $this->body($nodes) . '}';
                    $this->soft--;
                }
                $this->soft++;
                if ($n[2]) $out .= " else {\n" . $this->body($n[2]) . '}';
                $this->soft--;
                return $out . "\n";
            case 'for': return $this->loop($n);
            case 'set':
                [$v] = $this->expr($n[2]);
                return $this->assign($n[1], $v);
            case 'with':   // the values are those outside; the names exist inside only
                $out = '';
                $temps = [];
                foreach ($n[1] as [$name, $valueNode]) { $t = $this->tmp(); $temps[$name] = $t; $out .= "$t = " . $this->expr($valueNode)[0] . ";\n"; }
                $this->push();
                foreach ($temps as $name => $t) $this->scopes[count($this->scopes) - 1]['vars'][$name] = [$t, false];
                $body = $this->body($n[2]);
                $inits = $this->pop();
                return $out . "{\n$inits$body}\n";
            case 'setblock':
                $t = $this->tmp();
                $out = $this->capture($n[3], $t) . $this->wrap($t);
                if ($n[2] !== null) {
                    $this->push();
                    $this->scopes[count($this->scopes) - 1]['vars']['__filtered__'] = [$t, false];
                    [$e] = $this->expr($n[2]);
                    $this->pop();
                    $out .= "$t = $e;\n";
                }
                return $out . $this->assign($n[1], $t);
            case 'macro':
                if ($this->scopes[count($this->scopes) - 1]['top']) return $this->store($n[1], $this->macro($n[2], $n[3], null, $n[1]));
                $v = $this->declare($n[1], true);
                return "$v = " . $this->macro($n[2], $n[3], $v, $n[1]) . ";\n";
            case 'break': case 'continue':
                return $this->loops > 0 ? "$n[0];\n" : "throw new \\Charm\\Jinja\\TemplateError('{% $n[0] %} outside of a loop');\n";
            case 'do':
                return $this->expr($n[1])[0] . ";\n";
            case 'callblock':   // {% call(params) f(args) %}body{% endcall %}: f gets the body as its caller()
                [, $params, $call, $nodes] = $n;
                [$f] = $this->expr($call[1]);
                $what = $call[1][0] === 'var' ? "'{$call[1][1]}'" : 'the value';
                $args = $this->callArgs($call[2], $call[3]);
                $args[] = "'caller' => " . $this->macro($params, $nodes);
                return '$o .= ' . ($this->dyn ? '$r->out(' : '\\Charm\\Jinja\\Runtime::str(') . '$r->call(' . $f . ', [' . implode(', ', $args) . "], " . self::s($what) . "));\n";
            case 'filterblock':   // {% filter name %}body{% endfilter %}
                [, $chain, $var, $nodes] = $n;
                $t = $this->tmp();
                $out = $this->capture($nodes, $t) . $this->wrap($t);
                $this->push();
                $this->scopes[count($this->scopes) - 1]['vars'][$var] = [$t, false];
                [$e] = $this->expr($chain);
                $this->pop();
                return $out . '$o .= ' . ($this->dyn ? "\$r->out($e)" : "\\Charm\\Jinja\\Runtime::str($e)") . ";\n";
            case 'block':
                [, $name, $nodes, $scoped, $required] = $n;
                $this->blocks[$name] = $required ? self::H . "\nthrow new \\Charm\\Jinja\\TemplateRuntimeError(" . self::s("Required block '$name' not found") . ");\n}" : $this->function($nodes);
                return '$o .= $r->renderBlock(' . self::s($name) . ($scoped ? ', ' . $this->visibleLocals() : '') . ");\n";
            case 'extends':
                return '$r->head = $o; $r->extend($r->env->load(\\Charm\\Jinja\\Runtime::str(' . $this->expr($n[1])[0] . ")));\n";
            case 'include':
                [, $nameNode, $ignore, $ctx] = $n;
                return '$o .= $r->include(' . $this->expr($nameNode)[0] . ', ' . ($ignore ? 'true' : 'false') . ', ' . ($ctx ? '$r->ctx(' . $this->visibleLocals() . ', $U)' : '[]') . ");\n";
            case 'import':
                return $this->store($n[2], '$r->env->load(\\Charm\\Jinja\\Runtime::str(' . $this->expr($n[1])[0] . '))->module(' . ($n[3] ? '$r->ctx(' . $this->visibleLocals() . ', $U)' : '') . ')');
            case 'from':
                $t = $this->tmp();
                $out = "$t = \$r->env->load(\\Charm\\Jinja\\Runtime::str(" . $this->expr($n[1])[0] . '))->module(' . ($n[3] ? '$r->ctx(' . $this->visibleLocals() . ', $U)' : '') . ");\n";
                foreach ($n[2] as [$what, $as]) $out .= $this->store($as, "\$r->imported($t, " . self::s($what) . ')');
                return $out;
        }
        throw new TemplateError('Unknown node ' . $n[0]);
    }

    /** the PHP expression of a JCallable macro bound to the variables visible now ($selfVar: the local the macro is stored in, which it sees by reference: it can call itself) */
    private function macro(array $params, array $nodes, ?string $selfVar = null, string $name = 'macro'): string
    {
        $use = ['$r'];
        foreach ($this->scopes as $s) foreach ($s['vars'] as [$v]) $use[] = $v === $selfVar ? "&$v" : $v;
        $savedLoops = $this->loops;
        $this->loops = 0;
        $this->push();
        $tree = var_export($nodes, true);
        $pre = "\$pos = array_values(array_filter(\$args, 'is_int', ARRAY_FILTER_USE_KEY));\n";
        $hasCaller = false;
        foreach ($params as $k => [$pname, $default]) {   // (a default may use the parameters before it)
            $d = $default === null ? 'new ($r->env->undefined)(' . self::s($pname) . ')' : $this->expr($default)[0];
            $v = $this->declare($pname, false);
            $hasCaller = $hasCaller || $pname === 'caller';
            $pre .= "$v = array_key_exists($k, \$pos) ? \$pos[$k] : (array_key_exists(" . self::s($pname) . ", \$args) ? \$args[" . self::s($pname) . "] : $d);\n";
        }
        if (!$hasCaller) $pre .= $this->declare('caller', false) . " = \$args['caller'] ?? new (\$r->env->undefined)('caller');\n";
        $names = array_map(fn($p) => self::s($p[0]), $params);
        $extra = '';
        if (str_contains($tree, "'varargs'")) $extra .= $this->declare('varargs', false) . ' = array_slice($pos, ' . count($params) . ");\n";
        else $pre .= 'if (count($pos) > ' . count($params) . ') throw new \\Charm\\Jinja\\TemplateError(' . self::s("macro '$name' takes no more than " . count($params) . ' argument(s)') . ");\n";
        $known = '[' . implode(', ', [...$names, "'caller'"]) . ']';
        if (str_contains($tree, "'kwargs'")) $extra .= $this->declare('kwargs', false) . " = new \\Charm\\Jinja\\JDict(array_diff_key(array_filter(\$args, 'is_string', ARRAY_FILTER_USE_KEY), array_flip($known)));\n";
        else $pre .= "if (array_diff_key(array_filter(\$args, 'is_string', ARRAY_FILTER_USE_KEY), array_flip($known))) throw new \\Charm\\Jinja\\TemplateError(" . self::s("macro '$name' was called with an unexpected keyword argument") . ");\n";
        $code = $this->body($nodes);
        $inits = $this->pop();
        $this->loops = $savedLoops;
        return 'new \\Charm\\Jinja\\JCallable(function (...$args) use (' . implode(', ', $use) . ')' . ($this->dyn ? '' : ': string') . " {\n" . self::prologue() . $inits
            . "try {\n$pre$extra$code} catch (\\Charm\\Jinja\\TemplateError \$e) { \$e->templateLine ??= \$ln; throw \$e; }\nreturn " . ($this->dyn ? '$r->esc ? new \\Charm\\Jinja\\Markup($o) : $o' : '$o') . ";\n})";
    }

    private function loop(array $n): string
    {
        [, $target, $iterNode, $condNode, $bodyNodes, $elseNodes, $recursive] = $n;
        [$iter] = $this->expr($iterNode);
        $items = $this->tmp();
        $f = '$f' . $this->n;
        $in = '$in' . $this->n;
        $depth = '$dp' . $this->n;
        if ($recursive) {   // the loop's code becomes a function that loop(children) calls again
            $use = ['$r'];
            foreach ($this->scopes as $sc) foreach ($sc['vars'] as [$v]) $use[] = $v;
            $savedLoops = $this->loops;
            $this->loops = 0;
        }
        $out = $recursive ? "$items = $in;\n" : "$items = \\Charm\\Jinja\\Runtime::iterable($iter, true);\n";
        $this->push();
        $locals = [];
        foreach (self::names($target) as $name) $locals[$name] = $this->declare($name, false);
        $it = '$it' . ++$this->n;
        $bind = $target[0] === 'name' ? "{$locals[$target[1]]} = $it;\n" : $this->assign($target, $it);
        if ($condNode !== null) {   // the loop filter: loop.* counts the items it keeps
            [$cond, $ct] = $this->expr($condNode);
            $kept = $this->tmp();
            $out .= "$kept = [];\nforeach ($items as $it) {\n$bind" . 'if (' . ($ct === 'b' ? $cond : "\\Charm\\Jinja\\Runtime::truthy($cond)") . ") {$kept}[] = $it;\n}\n$items = $kept;\n";
        }
        $tree = var_export([$bodyNodes, $condNode], true);
        $usesLoop = str_contains($tree, "'loop'");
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
                . "{$l}['previtem'] = $k > 0 ? {$items}[$k - 1] : new (\$r->env->undefined)('previtem'); {$l}['nextitem'] = $k < $len - 1 ? {$items}[$k + 1] : new (\$r->env->undefined)('nextitem');\n{$locals['loop']} = $loopVar;\n";
        }
        $else = $this->body($elseNodes);
        $setup = '';
        if ($usesLoop) {
            $d = $recursive ? $depth : '1';
            $extra = '';
            $chg = '$chg' . $this->n;
            if (str_contains($tree, "'changed'")) $extra .= ", 'changed' => new \\Charm\\Jinja\\JCallable(function (...\$a) use (&$chg) { \$r = $chg !== \$a; $chg = \$a; return \$r; })";
            $setup = ($extra !== '' ? "$chg = null;\n" : '') . "$loopVar = new \\Charm\\Jinja\\JDict(['index0' => 0, 'index' => 1, 'revindex' => $len, 'revindex0' => $len - 1, 'first' => true, 'last' => false, 'length' => $len, 'depth' => $d, 'depth0' => $d - 1, 'previtem' => null, 'nextitem' => null, "
                . "'cycle' => new \\Charm\\Jinja\\JCallable(function (...\$a) use (&$k) { return \$a[$k % count(\$a)]; })$extra]);\n$k = 0;\n";
            if ($recursive) $setup .= "{$loopVar}->call = function (\$x) use (\$r, &$f, $depth) { \$res = $f(\\Charm\\Jinja\\Runtime::iterable(\$x, true), $depth + 1); return \$r->esc ? new \\Charm\\Jinja\\Markup(\$res) : \$res; };\n";
        }
        $out .= "$len = count($items);\nif ($len === 0) {\n$else} else {\n$items = array_values($items);\n$setup"
            . "foreach ($items as $k => $it) {\n$inits$bind$loopCode$body}\n}\n";
        if (!$recursive) return $out;
        $this->loops = $savedLoops;
        return "$f = null;\n$f = function (array $in, int $depth) use (" . implode(', ', $use) . ", &$f): string {\n" . self::prologue()
            . "try {\n$out} catch (\\Charm\\Jinja\\TemplateError \$e) { \$e->templateLine ??= \$ln; throw \$e; }\nreturn \$o;\n};\n"
            . "\$o .= $f(\\Charm\\Jinja\\Runtime::iterable($iter, true), 1);\n";
    }

    // --- expressions: [php code, type] with type b (bool) s (string) or ? (any)

    private function expr(array $e): array
    {
        $R = '\\Charm\\Jinja\\Runtime::';
        switch ($e[0]) {
            case 'lit': return [is_string($e[1]) ? self::s($e[1]) : ($e[1] === null ? 'null' : (is_float($e[1]) && !is_finite($e[1]) ? ($e[1] > 0 ? 'INF' : '-INF') : var_export($e[1], true))), is_string($e[1]) ? 's' : (is_bool($e[1]) ? 'b' : '?')];
            case 'undef': return ['new \\Charm\\Jinja\\Undefined(' . self::s($e[1]) . ')', '?'];
            case 'var': return [$e[1] === 'self' && !$this->bound('self') ? '$r->self()' : $this->read($e[1]), '?'];
            case 'list': return ['[' . implode(', ', array_map(fn($x) => $this->expr($x)[0], $e[1])) . ']', '?'];
            case 'dict':
                $p = [];
                foreach ($e[1] as [$k, $v]) $p[] = ($k[0] === 'lit' && is_string($k[1]) ? self::s($k[1]) : $R . 'key(' . $this->expr($k)[0] . ')') . ' => ' . $this->expr($v)[0];
                return ['new \\Charm\\Jinja\\JDict([' . implode(', ', $p) . '])', '?'];
            case 'cond':
                [$c, $ct] = $this->expr($e[1]);
                $this->soft++;
                $r = ['(' . ($ct === 'b' ? $c : $R . "truthy($c)") . ' ? ' . $this->expr($e[2])[0] . ' : ' . $this->expr($e[3])[0] . ')', '?'];
                $this->soft--;
                return $r;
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
                if ($e[1] === '~' && $this->dyn) return ['$r->cat(' . $a . ', ' . $b . ')', '?'];
                if ($e[1] === '~') return [($at === 's' ? $a : $R . "str($a)") . ' . ' . ($bt === 's' ? $b : $R . "str($b)"), 's'];
                return [$R . 'binary(' . self::s($e[1]) . ", $a, $b)", '?'];
            case 'attr': return ['$r->attr(' . $this->expr($e[1])[0] . ', ' . self::s($e[2]) . ')', '?'];
            case 'item': return ['$r->item(' . $this->expr($e[1])[0] . ', ' . $this->expr($e[2])[0] . ')', '?'];
            case 'slice':
                $part = fn($x) => $x ? $this->expr($x)[0] : 'null';
                return [$R . 'slice(' . $this->expr($e[1])[0] . ', ' . $part($e[2]) . ', ' . $part($e[3]) . ', ' . $part($e[4]) . ')', '?'];
            case 'call':
                $what = $e[1][0] === 'var' ? "'{$e[1][1]}'" : 'the value';
                $args = $this->callArgs($e[2], $e[3]);
                return ['$r->call(' . $this->expr($e[1])[0] . ', [' . implode(', ', $args) . '], ' . self::s($what) . ')', '?'];
            case 'filter':
                if (!isset($this->filters[$e[1]])) { if (!$this->soft) throw new TemplateSyntaxError("No filter named '{$e[1]}'."); }
                $args = implode(', ', array_map(fn($x) => $this->expr($x)[0], $e[3]));
                $kw = [];
                foreach ($e[4] as $k => $a) $kw[] = self::s($k) . ' => ' . $this->expr($a)[0];
                return ['$r->filter(' . self::s($e[1]) . ', ' . $this->expr($e[2])[0] . ", [$args], [" . implode(', ', $kw) . '])', '?'];
            case 'test':
                if (!isset($this->tests[$e[1]])) { if (!$this->soft) throw new TemplateSyntaxError("No test named '{$e[1]}'."); }
                $args = implode(', ', array_map(fn($x) => $this->expr($x)[0], $e[3]));
                return [($e[4] ? '!' : '') . '$r->test(' . self::s($e[1]) . ', ' . $this->expr($e[2])[0] . ", [$args])", 'b'];
        }
        throw new TemplateError('Unknown expression ' . $e[0]);
    }
}
