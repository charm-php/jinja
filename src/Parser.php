<?php
namespace Charm\Jinja;

/** @internal the template's tokens and syntax tree */
final class Parser
{
    private array $toks = [];   // [type, value, line]: text, var (expression source), stmt (statement source)
    private int $at = 0;
    private int $line = 1;      // the line of the token being parsed, for errors

    private readonly bool $trimBlocks;
    private readonly bool $lstripBlocks;
    private readonly ?string $re;   // the next marker: a tag or comment start, or a line statement or line comment (null without line statements: see $markers)
    /** @var list<array{string, string}> the tag and comment starts, longest first */
    private readonly array $markers;
    private readonly string $first;   // their first characters

    public function __construct(private readonly string $src, private readonly Environment $env)
    {
        $this->trimBlocks = $env->trimBlocks;
        $this->lstripBlocks = $env->lstripBlocks;
        $q = fn(string $d) => preg_quote($d, '~');
        $starts = [['v', $env->variableStart], ['b', $env->blockStart], ['c', $env->commentStart]];
        usort($starts, fn($x, $y) => strlen($y[1]) <=> strlen($x[1]));
        $this->markers = $starts;
        $this->first = implode('', array_unique(array_map(fn($x) => $x[1][0], $starts)));
        if ($env->lineStatementPrefix !== null) $starts[] = ['ls', $env->lineStatementPrefix];
        if ($env->lineCommentPrefix !== null) $starts[] = ['lc', $env->lineCommentPrefix];
        usort($starts, fn($x, $y) => strlen($y[1]) <=> strlen($x[1]));   // (the longest first: ## is a comment where # starts a statement)
        $alt = [];
        foreach ($starts as [$k, $d]) $alt[] = ($k === 'ls' ? '^[ \t]*' : ($k === 'lc' ? '(?:^|(?<=\S))[ \t]*' : '')) . $q($d) . "(*MARK:$k)";
        $this->re = $env->lineStatementPrefix !== null || $env->lineCommentPrefix !== null ? '~' . implode('|', $alt) . '~m' : null;
    }

    /** true if the template has an {% autoescape %} block */
    public bool $usesAutoescape = false;

    public function parse(): array
    {
        try {
            $this->lex();
            $nodes = $this->block([]);
            if ($this->at < count($this->toks)) throw new TemplateSyntaxError('Unexpected {% ' . $this->toks[$this->at][1] . ' %}');
            return $nodes;
        } catch (TemplateError $e) {
            $e->templateLine ??= $this->line;
            throw $e;
        }
    }

    /** the template cut into text and tags, with jinja2's whitespace rules (trim_blocks, lstrip_blocks, - and +) applied */
    private function lex(): void
    {
        $env = $this->env;
        $s = str_replace(["\r\n", "\r"], "\n", $this->src);   // (as jinja2: newlines are \n; the one after the last tag or text is dropped unless keep_trailing_newline)
        if (!$env->keepTrailingNewline && str_ends_with($s, "\n")) $s = substr($s, 0, -1);
        $n = strlen($s);
        $i = 0;
        $raw = [];   // [type, value, stripLeft ('-', '+', ''), stripRight, offset]
        $ends = ['v' => $env->variableEnd, 'b' => $env->blockEnd, 'c' => $env->commentEnd];
        $rawRe = '~' . preg_quote($env->blockStart, '~') . '([-+]?)\s*endraw\s*([-+]?)' . preg_quote($env->blockEnd, '~') . '~A';
        while ($i < $n) {
            if ($this->re === null) {   // (no line statements: look for the first character of a tag or comment start)
                $kind = null;
                for ($j = $i; ($j += strcspn($s, $this->first, $j)) < $n; $j++) {
                    foreach ($this->markers as [$mk, $md]) if (substr_compare($s, $md, $j, strlen($md)) === 0) { $kind = $mk; $m = [[$md]]; break 2; }
                }
            } elseif (preg_match($this->re, $s, $m, PREG_OFFSET_CAPTURE, $i)) {
                $kind = $m['MARK'];
                $j = $m[0][1];
            } else {
                $kind = null;
            }
            if ($kind === null) { $raw[] = ['text', substr($s, $i), '', '', $i]; break; }
            if ($j > $i) $raw[] = ['text', substr($s, $i, $j - $i), '', '', $i];
            $k = $j + strlen($m[0][0]);
            if ($kind === 'ls' || $kind === 'lc') {
                $e = strpos($s, "\n", $k);
                if ($e === false) $e = $n;
                if ($kind === 'ls') {   // (a line statement takes the whitespace after it up to the last newline, or to the end)
                    $raw[] = ['stmt', preg_replace('/\s*:$/', '', trim(substr($s, $k, $e - $k))), '', '', $j];
                    preg_match('/\s*(?:\n|\z)/A', $s, $mm, 0, $e);
                    $i = $e + strlen($mm[0]);
                }
                else { $i = $e; }
                continue;
            }
            $left = ($k < $n && ($s[$k] === '-' || $s[$k] === '+')) ? $s[$k++] : '';
            $close = $ends[$kind];
            $cl = strlen($close);
            if ($kind === 'c') {
                $e = strpos($s, $close, $k);
                if ($e === false) throw new TemplateSyntaxError('Missing end of comment tag');
                $right = $e > $k && ($s[$e - 1] === '-' || $s[$e - 1] === '+') ? $s[$e - 1] : '';
                $raw[] = ['comment', '', $left, $right, $j];
                $i = $e + $cl;
                continue;
            }
            // the end of the tag, outside string literals and brackets
            $q = null;
            $depth = 0;
            $stop = '"\'\\{([)]}-+' . $close[0];
            for ($e = $k; ($e += strcspn($s, $stop, $e)) < $n; $e++) {
                $c = $s[$e];
                if ($q !== null) { if ($c === '\\') $e++; elseif ($c === $q) $q = null; continue; }
                if ($c === '"' || $c === "'") { $q = $c; continue; }
                if ($c === '{' || $c === '(' || $c === '[') { $depth++; continue; }
                if ($depth > 0) { if ($c === '}' || $c === ')' || $c === ']') $depth--; continue; }
                if (substr_compare($s, $close, $e, $cl) === 0) break;
                if (($c === '-' || $c === '+') && substr_compare($s, $close, $e + 1, $cl) === 0) break;
            }
            if ($e >= $n) throw new TemplateSyntaxError($kind === 'v' ? 'Missing end of variable tag' : 'Missing end of block tag');
            $right = '';
            if (substr_compare($s, $close, $e, $cl) !== 0) { $right = $s[$e]; $inner = substr($s, $k, $e - $k); $e++; }   // (a - or + before the closing delimiter)
            else $inner = substr($s, $k, $e - $k);
            $inner = trim($inner);
            $i = $e + $cl;
            if ($kind === 'b' && $inner === 'raw') {   // {% raw %}...{% endraw %}: the text between is not parsed (and trim_blocks does not apply to the opening tag)
                if ($right === '+') throw new TemplateSyntaxError("Encountered unknown tag 'raw'.");
                $raw[] = ['rawb', '', $left, $right === '-' ? '-' : 'R', $j];
                if (!preg_match($rawRe, $s, $mm, PREG_OFFSET_CAPTURE, $i)) {
                    $found = false;
                    for ($p = $i; ($p = strpos($s, $env->blockStart, $p)) !== false; $p++) if (preg_match($rawRe, $s, $mm, PREG_OFFSET_CAPTURE, $p)) { $found = true; break; }
                    if (!$found) throw new TemplateSyntaxError('Missing end of raw directive');
                }
                if ($mm[0][1] > $i) $raw[] = ['text', substr($s, $i, $mm[0][1] - $i), '', '', $i];
                $raw[] = ['rawe', '', $mm[1][0], $mm[2][0], $mm[0][1]];
                $i = $mm[0][1] + strlen($mm[0][0]);
                continue;
            }
            $raw[] = [$kind === 'v' ? 'var' : 'stmt', $kind === 'b' ? preg_replace('/\s*:$/', '', $inner) : $inner, $left, $right, $j];
        }
        // whitespace: '-' strips all whitespace on that side; lstrip_blocks the spaces before a block tag or comment on its own line (not with '+');
        // trim_blocks the first newline after one
        $m = count($raw);
        $isBlock = fn($t) => $t === 'stmt' || $t === 'comment' || $t === 'rawb' || $t === 'rawe';
        for ($t = 1; $t < $m && $this->lstripBlocks; $t++) {   // lstrip_blocks first, on the source's text (the spaces between a line's start and the tag)
            [$type, , $left] = $raw[$t] + [2 => ''];
            if (!$isBlock($type) || $left !== '' || $raw[$t - 1][0] !== 'text') continue;
            $p = $raw[$t - 1][1];
            $nl = strrpos($p, "\n");
            $tail = $nl === false ? $p : substr($p, $nl + 1);
            if (strspn($tail, " \t") === strlen($tail) && ($nl !== false || $t - 1 === 0)) $raw[$t - 1][1] = substr($p, 0, $nl === false ? 0 : $nl + 1);
        }
        for ($t = 0; $t < $m; $t++) {
            if ($raw[$t][0] === 'text') continue;
            [$type, , $left, $right] = $raw[$t];
            if ($left === '-' && $t > 0 && $raw[$t - 1][0] === 'text') $raw[$t - 1][1] = rtrim($raw[$t - 1][1], " \t\n\r\x0B\f");
            if ($t + 1 < $m && $raw[$t + 1][0] === 'text') {
                $q = &$raw[$t + 1][1];
                if ($right === '-') $q = ltrim($q, " \t\n\r\x0B\f");
                elseif ($right === 'N' || ($this->trimBlocks && $type !== 'var' && $type !== 'rawb' && $right !== '+')) {
                    if (str_starts_with($q, "\n")) $q = substr($q, 1);
                }
                unset($q);
            }
        }
        $nl = $env->newlineSequence;
        foreach ($raw as $r) {
            if ($r[0] === 'comment' || $r[0] === 'rawb' || $r[0] === 'rawe' || ($r[0] === 'text' && $r[1] === '')) continue;
            $this->toks[] = [$r[0], $r[0] === 'text' && $nl !== "\n" ? str_replace("\n", $nl, $r[1]) : $r[1], 1 + substr_count($s, "\n", 0, $r[4])];
        }
    }

    /** (a, b=1): the parameters of a macro or call block */
    private function params(string $src): array
    {
        $params = [];
        if (trim($src) !== '') {
            $e = new Expr($src);
            $seenDefault = false;
            do {
                if ($e->atEnd()) break;   // (a trailing comma)
                $p = $e->need('name')[1];
                $default = $e->accept('op', '=') ? $e->expr() : null;
                if ($default !== null) $seenDefault = true;
                elseif ($seenDefault) throw new TemplateSyntaxError('non-default argument follows default argument');
                if ($p === 'caller' && $default === null) throw new TemplateSyntaxError('When defining macros or call blocks the special "caller" argument must be omitted or be given a default.');
                $params[] = [$p, $default];
            } while ($e->accept('op', ','));
            $e->end();
        }
        return $params;
    }

    /** "name" or "name as alias" items of {% from %}, and the trailing "with context" / "without context" */
    private function context(string &$rest, bool $default, bool &$explicit = false): bool
    {
        if (preg_match('/\s*(?<![\w])(with|without)\s+context\s*$/', $rest, $m)) { $rest = substr($rest, 0, -strlen($m[0])); $explicit = true; return $m[1] === 'with'; }
        return $default;
    }

    /** nodes until a statement whose keyword is in $ends (left unconsumed) */
    private function block(array $ends): array
    {
        $out = [];
        while ($this->at < count($this->toks)) {
            [$type, $v, $line] = $this->toks[$this->at];
            $this->line = $line;
            $before = count($out);
            if ($type === 'text') { $out[] = ['text', $v]; $this->at++; continue; }
            if ($type === 'var') { $out[] = ['print', (new Expr($v))->whole(), 'line' => $line]; $this->at++; continue; }
            $kw = preg_match('/^([a-z_]+)/', $v, $m) ? $m[1] : '';
            if (in_array($kw, $ends, true)) return $out;
            $this->at++;
            $rest = trim(substr($v, strlen($kw)));
            switch ($kw) {
                case 'if':
                    $branches = [[(new Expr($rest))->whole(), $this->block(['elif', 'else', 'endif'])]];
                    $else = [];
                    while (true) {
                        [, $sv] = $this->toks[$this->at] ?? throw new TemplateSyntaxError('{% if %} without {% endif %}');
                        $this->at++;
                        if (str_starts_with($sv, 'elif')) { $branches[] = [(new Expr(trim(substr($sv, 4))))->whole(), $this->block(['elif', 'else', 'endif'])]; continue; }
                        if (str_starts_with($sv, 'else')) { $else = $this->block(['endif']); $this->at++; }
                        break;
                    }
                    $out[] = ['if', $branches, $else];
                    break;
                case 'for':
                    $e = new Expr($rest);
                    $target = $e->targets();
                    $e->need('name', 'in');
                    $iter = $e->tuple(false);
                    $cond = $e->accept('name', 'if') ? $e->expr() : null;
                    $recursive = (bool)$e->accept('name', 'recursive');
                    $e->end();
                    if (str_contains(json_encode($target), '"loop"')) throw new TemplateSyntaxError("Can't assign to special loop variable in for-loop target");
                    $body = $this->block(['else', 'endfor']);
                    $else = [];
                    if (str_starts_with($this->toks[$this->at][1] ?? '', 'else')) { $this->at++; $else = $this->block(['endfor']); }
                    $this->at++;
                    $out[] = ['for', $target, $iter, $cond, $body, $else, $recursive];
                    break;
                case 'set':
                    $e = new Expr($rest);
                    $target = $e->targets(true);
                    if ($e->accept('op', '=')) {
                        $out[] = ['set', $target, $e->whole()];
                    } else {   // a block set, with optional filters: {% set x | trim %}...{% endset %}
                        if ($target[0] === 'tuple') throw new TemplateSyntaxError("Bad {% set $rest %}");
                        $chain = $e->atEnd() ? null : (new Expr('__filtered__ ' . trim(substr($rest, strpos($rest, '|') ?: strlen($rest)))))->whole();
                        $body = $this->block(['endset']);
                        $this->at++;
                        $out[] = ['setblock', $target, $chain, $body];
                    }
                    break;
                case 'with':
                    $e = new Expr($rest);
                    $pairs = [];
                    while (!$e->atEnd()) {
                        $name = $e->need('name')[1];
                        $e->need('op', '=');
                        $pairs[] = [$name, $e->expr()];
                        if (!$e->accept('op', ',')) break;
                    }
                    $e->end();
                    $body = $this->block(['endwith']);
                    $this->at++;
                    $out[] = ['with', $pairs, $body];
                    break;
                case 'macro':
                    if (!preg_match('/^(\w+)\s*\((.*)\)\s*$/s', $rest, $m)) throw new TemplateSyntaxError("Bad {% macro $rest %}");
                    $params = $this->params($m[2]);
                    $body = $this->block(['endmacro']);
                    $this->at++;
                    $out[] = ['macro', $m[1], $params, $body];
                    break;
                case 'call':
                    if (!preg_match('/^(?:\((.*?)\)\s*)?(\w+\s*\(.*\))$/s', $rest, $m)) throw new TemplateSyntaxError("Bad {% call $rest %}");
                    $call = (new Expr($m[2]))->whole();
                    if ($call[0] !== 'call') throw new TemplateSyntaxError("Bad {% call $rest %}");
                    $params = $this->params($m[1]);
                    $body = $this->block(['endcall']);
                    $this->at++;
                    $out[] = ['callblock', $params, $call, $body];
                    break;
                case 'filter':
                    $body = $this->block(['endfilter']);
                    $this->at++;
                    $out[] = ['filterblock', (new Expr('__filtered__ | ' . $rest))->whole(), '__filtered__', $body];
                    break;
                case 'block':
                    if (!preg_match('/^(\w+)(\s+scoped)?(\s+required)?$/', $rest, $m)) throw new TemplateSyntaxError("expected token 'end of statement block' in {% block $rest %}");
                    $scoped = ($m[2] ?? '') !== '';
                    $required = ($m[3] ?? '') !== '';
                    $body = $this->block(['endblock']);
                    $endName = trim(substr($this->toks[$this->at][1], strlen('endblock')));
                    if ($endName !== '' && $endName !== $m[1]) throw new TemplateSyntaxError("expected token 'end of statement block', got '$endName'");
                    $this->at++;
                    if ($required) foreach ($body as $b) if (!($b[0] === 'text' && trim($b[1]) === '')) throw new TemplateSyntaxError('Required blocks can only contain comments or whitespace');
                    $out[] = ['block', $m[1], $body, $scoped, $required];
                    break;
                case 'extends':
                    $out[] = ['extends', (new Expr($rest))->whole()];
                    break;
                case 'include':
                    $ignore = (bool)preg_match('/\s+ignore\s+missing(?=\s|$)/', $rest);
                    $rest = trim(preg_replace('/\s+ignore\s+missing(?=\s|$)/', '', $rest));
                    $ctx = $this->context($rest, true);
                    $out[] = ['include', (new Expr($rest))->whole(), $ignore, $ctx];
                    break;
                case 'import':
                    $ctx = $this->context($rest, false);
                    if (!preg_match('/^(.+?)\s+as\s+(\w+)$/s', $rest, $m)) throw new TemplateSyntaxError("Bad {% import $rest %}");
                    $out[] = ['import', (new Expr($m[1]))->whole(), $m[2], $ctx];
                    break;
                case 'from':
                    $explicit = false;
                    $ctx = $this->context($rest, false, $explicit);
                    if (!preg_match('/^(.+?)\s+import\s+(.*)$/s', $rest, $m)) throw new TemplateSyntaxError("Bad {% from $rest %}");
                    $pairs = [];
                    $list = explode(',', $m[2]);
                    if ($explicit && trim(end($list)) === '' && count($list) > 1) array_pop($list);   // (a trailing comma is allowed before "with context")
                    foreach ($list as $item) {
                        if (!preg_match('/^\s*(\w+)(?:\s+as\s+(\w+))?\s*$/', $item, $q)) throw new TemplateSyntaxError("Bad {% from $rest %}");
                        $pairs[] = [$q[1], $q[2] ?? $q[1]];
                    }
                    $out[] = ['from', (new Expr($m[1]))->whole(), $pairs, $ctx];
                    break;
                case 'generation':   // (transformers' assistant mask marker: its content as it is)
                    $out[] = ['group', $this->block(['endgeneration'])];
                    $this->at++;
                    break;
                case 'break': case 'continue':
                    $out[] = [$kw];
                    break;
                case 'autoescape':
                    $this->usesAutoescape = true;
                    $expr = (new Expr($rest))->whole();
                    $body = $this->block(['endautoescape']);
                    $this->at++;
                    $out[] = ['autoescape', $expr, $body];
                    break;
                case 'print':
                    $out[] = ['print', (new Expr($rest))->whole()];
                    break;
                case 'do':
                    $out[] = ['do', (new Expr($rest))->whole()];
                    break;
                default:
                    throw new TemplateSyntaxError("Unsupported tag {% $v %}");
            }
            if (count($out) > $before) $out[$before]['line'] = $line;
        }
        if ($ends) throw new TemplateSyntaxError('Missing {% ' . $ends[count($ends) - 1] . ' %}');
        return $out;
    }
}
