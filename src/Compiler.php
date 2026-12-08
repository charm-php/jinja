<?php
namespace Charm\Jinja;

/**
 * @internal Turns a syntax tree into closures, once per template: a block is fn(Runtime): string, an expression is fn(Runtime): mixed.
 * Rendering then only calls closures; nothing looks at the tree again.
 */
final class Compiler
{
    /** @var array<string, \Closure> the blocks of the template being compiled */
    private array $blocks = [];

    /** @return array{0: \Closure, 1: array<string, \Closure>} the body and the blocks (name => body) of a template */
    public function template(array $nodes): array
    {
        $this->blocks = [];
        $body = $this->body($nodes);
        return [$body, $this->blocks];
    }

    /** a list of nodes as one closure: text is kept as strings and appended without a call */
    private function body(array $nodes): \Closure
    {
        $parts = [];
        $lines = [];
        foreach ($nodes as $n) {
            if ($n[0] === 'text') {
                if ($parts && is_string($parts[count($parts) - 1])) $parts[count($parts) - 1] .= $n[1]; else $parts[] = $n[1];
                continue;
            }
            $lines[count($parts)] = $n['line'] ?? null;
            $parts[] = $this->stmt($n);
        }
        if (count($parts) === 1 && is_string($parts[0])) { $text = $parts[0]; return static fn() => $text; }
        return static function (Runtime $r) use ($parts, $lines): string {
            $out = '';
            foreach ($parts as $i => $p) {
                if (is_string($p)) { $out .= $p; continue; }
                try {
                    $out .= $p($r);
                } catch (TemplateError $e) {
                    $e->templateLine ??= $lines[$i];
                    throw $e;
                }
                if ($r->ctl !== null) break;
            }
            return $out;
        };
    }

    private function stmt(array $n): \Closure
    {
        switch ($n[0]) {
            case 'print':
                $e = $this->expr($n[1]);
                return static fn(Runtime $r) => Runtime::str($e($r));
            case 'group':
                return $this->body($n[1]);
            case 'if':
                $branches = array_map(fn($b) => [$this->expr($b[0]), $this->body($b[1])], $n[1]);
                $else = $this->body($n[2]);
                return static function (Runtime $r) use ($branches, $else) {
                    foreach ($branches as [$c, $body]) if (Runtime::truthy($c($r))) return $body($r);
                    return $else($r);
                };
            case 'for': return $this->loop($n);
            case 'set':
                [, $names, $valueNode] = $n;
                $value = $this->expr($valueNode);
                if (count($names) > 1) {
                    return static function (Runtime $r) use ($names, $value) {
                        $vals = Runtime::iterable($value($r));
                        if (count($vals) !== count($names)) throw new TemplateError('Cannot unpack ' . count($vals) . ' values into ' . count($names));
                        foreach ($names as $k => $name) $r->assign($name, $vals[$k]);
                        return '';
                    };
                }
                if (str_contains($names[0], '.')) {
                    [$obj, $attr] = explode('.', $names[0], 2);
                    return static function (Runtime $r) use ($obj, $attr, $value) {
                        $v = $value($r);
                        $ns = $r->lookup($obj);
                        if (!$ns instanceof JNamespace) throw new TemplateError("Cannot set an attribute of $obj (not a namespace())");
                        $ns->items[$attr] = $v;
                        return '';
                    };
                }
                $name = $names[0];
                return static function (Runtime $r) use ($name, $value) { $r->assign($name, $value($r)); return ''; };
            case 'setblock':
                [, $name, $nodes] = $n;
                $body = $this->body($nodes);
                return static function (Runtime $r) use ($name, $body) { $r->assign($name, $body($r)); return ''; };
            case 'macro':
                [, $name, $params, $nodes] = $n;
                $macro = $this->macro($params, $nodes);
                return static function (Runtime $r) use ($name, $macro) { $r->assign($name, $macro($r)); return ''; };
            case 'break': case 'continue':
                $kind = $n[0];
                return static function (Runtime $r) use ($kind) { $r->ctl = $kind; return ''; };
            case 'do':
                $e = $this->expr($n[1]);
                return static function (Runtime $r) use ($e) { $e($r); return ''; };
            case 'callblock':   // {% call(params) f(args) %}body{% endcall %}: f gets the body as its caller()
                [, $params, $call, $nodes] = $n;
                $f = $this->expr($call[1]);
                [$args, $kw] = [array_map([$this, 'expr'], $call[2]), array_map([$this, 'expr'], $call[3])];
                $macro = $this->macro($params, $nodes);
                return static function (Runtime $r) use ($f, $args, $kw, $macro) {
                    $fn = $f($r);
                    if (!$fn instanceof JCallable) throw new TemplateError('the value called is not callable');
                    $a = [];
                    foreach ($args as $x) $a[] = $x($r);
                    foreach ($kw as $k => $x) $a[$k] = $x($r);
                    $a['caller'] = $macro($r);
                    return Runtime::str(($fn->fn)(...$a));
                };
            case 'filterblock':   // {% filter name %}body{% endfilter %}: the filter chain $n[1] applied to the variable $n[2]
                [, $chain, $var, $nodes] = $n;
                $chain = $this->expr($chain);
                $body = $this->body($nodes);
                return static function (Runtime $r) use ($chain, $var, $body) {
                    $r->scopes[] = [$var => $body($r)];
                    try { return Runtime::str($chain($r)); } finally { array_pop($r->scopes); }
                };
            case 'block':   // rendered through the chain of the blocks of that name, the most derived first
                [, $name, $nodes] = $n;
                $this->blocks[$name] = $this->body($nodes);
                return static fn(Runtime $r) => $r->renderBlock($name);
            case 'extends':
                $name = $this->expr($n[1]);
                return static function (Runtime $r) use ($name) { $r->parent = $r->env->load(Runtime::str($name($r))); return ''; };
            case 'include':
                [, $nameNode, $ignoreMissing] = $n;
                $name = $this->expr($nameNode);
                return static function (Runtime $r) use ($name, $ignoreMissing) {
                    $t = $r->env->load(Runtime::str($name($r)), $ignoreMissing);
                    return $t === null ? '' : $t->render($r->flat());
                };
            case 'import':
                [, $nameNode, $as] = $n;
                $name = $this->expr($nameNode);
                return static function (Runtime $r) use ($name, $as) { $r->assign($as, $r->env->load(Runtime::str($name($r)))->module()); return ''; };
            case 'from':
                [, $nameNode, $pairs] = $n;
                $name = $this->expr($nameNode);
                return static function (Runtime $r) use ($name, $pairs) {
                    $module = $r->env->load(Runtime::str($name($r)))->module();
                    foreach ($pairs as [$what, $as]) {
                        if (!array_key_exists($what, $module->items)) throw new TemplateError("The imported template has no '$what'");
                        $r->assign($as, $module->items[$what]);
                    }
                    return '';
                };
        }
        throw new TemplateError('Unknown node ' . $n[0]);
    }

    /** @return \Closure(Runtime): JCallable a macro bound to the runtime that defines it */
    private function macro(array $params, array $nodes): \Closure
    {
        $params = array_map(fn($p) => [$p[0], $p[1] === null ? null : $this->expr($p[1])], $params);
        $body = $this->body($nodes);
        return static function (Runtime $r) use ($params, $body) {
            $defScopes = $r->scopes;   // (a macro sees the scopes where it was defined)
            return new JCallable(function (...$args) use ($r, $params, $body, $defScopes) {
                $pos = array_values(array_filter($args, 'is_int', ARRAY_FILTER_USE_KEY));
                $saved = $r->scopes;
                $local = [];
                $r->scopes = [$r->scopes[0], ...array_slice($defScopes, 1), &$local];   // (the top level as it is now: macros defined later, top-level sets)
                try {
                    foreach ($params as $k => [$name, $default]) {   // (a default may use the parameters before it)
                        if (array_key_exists($k, $pos)) $local[$name] = $pos[$k];
                        elseif (array_key_exists($name, $args)) $local[$name] = $args[$name];
                        else $local[$name] = $default === null ? new JUndefined($name) : $default($r);
                    }
                    if (isset($args['caller'])) $local['caller'] = $args['caller'];
                    return $body($r);
                } finally { $r->scopes = $saved; }
            });
        };
    }

    private function loop(array $n): \Closure
    {
        [, $targets, $iterNode, $condNode, $bodyNodes, $elseNodes] = $n;
        $iter = $this->expr($iterNode);
        $cond = $condNode === null ? null : $this->expr($condNode);
        $body = $this->body($bodyNodes);
        $else = $this->body($elseNodes);
        $usesLoop = str_contains(var_export([$bodyNodes, $condNode], true), "'loop'");   // (only then the loop variable is made)
        $single = count($targets) === 1 ? $targets[0] : null;
        return static function (Runtime $r) use ($targets, $single, $iter, $cond, $body, $else, $usesLoop) {
            $items = Runtime::iterable($iter($r), true);
            $r->scopes[] = [];
            $top = count($r->scopes) - 1;
            try {
                if ($cond !== null) {   // (the loop filter: loop.* counts the items it keeps)
                    $kept = [];
                    foreach ($items as $it) {
                        $r->bind($targets, $it);
                        if (Runtime::truthy($cond($r))) $kept[] = $it;
                    }
                    $items = $kept;
                }
                $len = count($items);
                if ($len === 0) return $else($r);
                $items = array_values($items);
                if ($usesLoop) {
                    $k = 0;
                    $loop = new JDict(['index0' => 0, 'index' => 1, 'revindex' => $len, 'revindex0' => $len - 1, 'first' => true, 'last' => false, 'length' => $len,
                        'depth' => 1, 'depth0' => 0, 'previtem' => null, 'nextitem' => null,
                        'cycle' => new JCallable(function (...$a) use (&$k) { return $a[$k % count($a)]; })]);
                }
                $out = '';
                foreach ($items as $k => $it) {
                    $r->scopes[$top] = $single !== null ? [$single => $it] : [];
                    if ($single === null) $r->bind($targets, $it);
                    if ($usesLoop) {
                        $l = &$loop->items;
                        $l['index0'] = $k; $l['index'] = $k + 1; $l['revindex'] = $len - $k; $l['revindex0'] = $len - $k - 1; $l['first'] = $k === 0; $l['last'] = $k === $len - 1;
                        $l['previtem'] = $k > 0 ? $items[$k - 1] : new JUndefined('previtem');
                        $l['nextitem'] = $k < $len - 1 ? $items[$k + 1] : new JUndefined('nextitem');
                        unset($l);
                        $r->scopes[$top]['loop'] = $loop;
                    }
                    $out .= $body($r);
                    $c = $r->ctl;
                    $r->ctl = null;
                    if ($c === 'break') break;
                }
                return $out;
            } finally {
                array_pop($r->scopes);
            }
        };
    }

    private function expr(array $e): \Closure
    {
        switch ($e[0]) {
            case 'lit': $v = $e[1]; return static fn() => $v;
            case 'undef': $u = new JUndefined($e[1]); return static fn() => $u;
            case 'var': $name = $e[1]; return static fn(Runtime $r) => $r->lookup($name);
            case 'list':
                $items = array_map([$this, 'expr'], $e[1]);
                return static function (Runtime $r) use ($items) { $o = []; foreach ($items as $i) $o[] = $i($r); return $o; };
            case 'dict':
                $pairs = array_map(fn($p) => [$this->expr($p[0]), $this->expr($p[1])], $e[1]);
                return static function (Runtime $r) use ($pairs) {
                    $d = [];
                    foreach ($pairs as [$k, $v]) $d[Runtime::key($k($r))] = $v($r);
                    return new JDict($d);
                };
            case 'cond':
                [$c, $a, $b] = [$this->expr($e[1]), $this->expr($e[2]), $this->expr($e[3])];
                return static fn(Runtime $r) => Runtime::truthy($c($r)) ? $a($r) : $b($r);
            case 'or':
                [$a, $b] = [$this->expr($e[1]), $this->expr($e[2])];
                return static function (Runtime $r) use ($a, $b) { $v = $a($r); return Runtime::truthy($v) ? $v : $b($r); };
            case 'and':
                [$a, $b] = [$this->expr($e[1]), $this->expr($e[2])];
                return static function (Runtime $r) use ($a, $b) { $v = $a($r); return !Runtime::truthy($v) ? $v : $b($r); };
            case 'not':
                $a = $this->expr($e[1]);
                return static fn(Runtime $r) => !Runtime::truthy($a($r));
            case 'neg':
                $a = $this->expr($e[1]);
                return static function (Runtime $r) use ($a) { $v = $a($r); Runtime::num($v, '-'); return -$v; };
            case 'cmp':
                [$op, $a, $b] = [$e[1], $this->expr($e[2]), $this->expr($e[3])];
                return static fn(Runtime $r) => Runtime::compare($op, $a($r), $b($r));
            case 'chain':   // [chain, left comparison, op, right]: the left one true, and its right operand op the new one
                [$left, $op, $mid, $b] = [$this->expr($e[1]), $e[2], $this->expr($e[1][3]), $this->expr($e[3])];
                return static fn(Runtime $r) => $left($r) ? Runtime::compare($op, $mid($r), $b($r)) : false;
            case 'in':
                [$a, $b] = [$this->expr($e[1]), $this->expr($e[2])];
                return static fn(Runtime $r) => Runtime::contains($b($r), $a($r));
            case 'bin':
                [$op, $a, $b] = [$e[1], $this->expr($e[2]), $this->expr($e[3])];
                return static fn(Runtime $r) => Runtime::binary($op, $a($r), $b($r));
            case 'attr':
                [$o, $name] = [$this->expr($e[1]), $e[2]];
                return static fn(Runtime $r) => $r->attr($o($r), $name);
            case 'item':
                [$o, $k] = [$this->expr($e[1]), $this->expr($e[2])];
                return static fn(Runtime $r) => $r->item($o($r), $k($r));
            case 'slice':
                [$o, $a, $b, $s] = [$this->expr($e[1]), $e[2] ? $this->expr($e[2]) : null, $e[3] ? $this->expr($e[3]) : null, $e[4] ? $this->expr($e[4]) : null];
                return static fn(Runtime $r) => Runtime::slice($o($r), $a ? $a($r) : null, $b ? $b($r) : null, $s ? $s($r) : null);
            case 'call':
                $f = $this->expr($e[1]);
                $what = $e[1][0] === 'var' ? "'{$e[1][1]}'" : 'the value';
                [$args, $kw] = [array_map([$this, 'expr'], $e[2]), array_map([$this, 'expr'], $e[3])];
                return static function (Runtime $r) use ($f, $what, $args, $kw) {
                    $fn = $f($r);
                    if (!$fn instanceof JCallable) throw new TemplateError("$what is " . ($fn instanceof JUndefined ? 'undefined' : 'not callable'));
                    $a = [];
                    foreach ($args as $x) $a[] = $x($r);
                    foreach ($kw as $k => $x) $a[$k] = $x($r);
                    return ($fn->fn)(...$a);
                };
            case 'filter':
                [$name, $v] = [$e[1], $this->expr($e[2])];
                [$args, $kw] = [array_map([$this, 'expr'], $e[3]), array_map([$this, 'expr'], $e[4])];
                if (!$args && !$kw) return static fn(Runtime $r) => $r->filter($name, $v($r), [], []);
                return static function (Runtime $r) use ($name, $v, $args, $kw) {
                    $val = $v($r);
                    $a = [];
                    foreach ($args as $x) $a[] = $x($r);
                    $k = [];
                    foreach ($kw as $key => $x) $k[$key] = $x($r);
                    return $r->filter($name, $val, $a, $k);
                };
            case 'test':
                [$name, $v, $neg] = [$e[1], $this->expr($e[2]), $e[4]];
                $args = array_map([$this, 'expr'], $e[3]);
                return static function (Runtime $r) use ($name, $v, $args, $neg) {
                    $a = [];
                    foreach ($args as $x) $a[] = $x($r);
                    return $r->test($name, $v($r), $a) !== $neg;
                };
        }
        throw new TemplateError('Unknown expression ' . $e[0]);
    }
}
