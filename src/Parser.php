<?php
namespace Charm\Jinja;

/** @internal the template's tokens and syntax tree */
final class Parser
{
    private array $toks = [];   // [type, value, line]: text, var (expression source), stmt (statement source)
    private int $at = 0;
    private int $line = 1;      // the line of the token being parsed, for errors

    public function __construct(private readonly string $src, private readonly bool $trimBlocks = false, private readonly bool $lstripBlocks = false) {}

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
        $s = str_replace(["\r\n", "\r"], "\n", $this->src);   // (as jinja2: newlines are \n, and the one after the last tag or text is dropped)
        if (str_ends_with($s, "\n")) $s = substr($s, 0, -1);
        $n = strlen($s);
        $i = 0;
        $raw = [];   // [type, value, stripLeft ('-', '+', ''), stripRight]
        while ($i < $n) {
            $j = $i;
            $found = false;
            while (($j = strpos($s, '{', $j)) !== false && $j + 1 < $n) {
                $c = $s[$j + 1];
                if ($c === '{' || $c === '%' || $c === '#') { $found = true; break; }
                $j++;
            }
            if (!$found) { $raw[] = ['text', substr($s, $i), '', '', $i]; break; }
            if ($j > $i) $raw[] = ['text', substr($s, $i, $j - $i), '', '', $i];
            $kind = $s[$j + 1];
            $close = $kind === '{' ? '}}' : ($kind === '%' ? '%}' : '#}');
            $k = $j + 2;
            $left = ($k < $n && ($s[$k] === '-' || $s[$k] === '+')) ? $s[$k++] : '';
            if ($kind === '#') {
                $e = strpos($s, '#}', $k);
                if ($e === false) throw new TemplateSyntaxError('Unclosed comment');
                $right = $s[$e - 1] === '-' ? '-' : '';
                $raw[] = ['comment', '', $left, $right, $j];
                $i = $e + 2;
                continue;
            }
            // the end of the tag, outside string literals
            $q = null;
            $depth = 0;   // (braces of dict literals: {{ {'a': 1} }})
            for ($e = $k; $e < $n; $e++) {
                $c = $s[$e];
                if ($q !== null) { if ($c === '\\') $e++; elseif ($c === $q) $q = null; continue; }
                if ($c === '"' || $c === "'") { $q = $c; continue; }
                if ($c === '{') { $depth++; continue; }
                if ($c === '}' && $depth > 0) { $depth--; continue; }
                if (substr_compare($s, $close, $e, 2) === 0) break;
                if (($c === '-' || $c === '+') && $e + 2 < $n && substr_compare($s, $close, $e + 1, 2) === 0) break;
            }
            if ($e >= $n) throw new TemplateSyntaxError("Unclosed tag at byte $j");
            $right = '';
            if ($s[$e] === '-' || $s[$e] === '+') { $right = $s[$e]; $inner = substr($s, $k, $e - $k); $e++; }
            else $inner = substr($s, $k, $e - $k);
            $raw[] = [$kind === '{' ? 'var' : 'stmt', trim($inner), $left, $right, $j];
            $i = $e + 2;
            if ($kind === '%' && trim($inner, " \t\n\r-+") === 'raw') {   // {% raw %}...{% endraw %}: the text between is not parsed
                if (!preg_match('/\{%[-+]?\s*endraw\s*[-+]?%\}/', $s, $m, PREG_OFFSET_CAPTURE, $i)) throw new TemplateSyntaxError('Missing {% endraw %}');
                if ($m[0][1] > $i) $raw[] = ['text', substr($s, $i, $m[0][1] - $i), '', '', $i];
                $i = $m[0][1];
            }
        }
        // whitespace: '-' strips all whitespace on that side; lstrip_blocks the spaces before a block tag or comment on its own line (not with '+');
        // trim_blocks the first newline after one
        $m = count($raw);
        for ($t = 1; $t < $m && $this->lstripBlocks; $t++) {   // lstrip_blocks first, on the source's text (the spaces between a line's start and the tag)
            [$type, , $left] = $raw[$t] + [2 => ''];
            if ($type === 'text' || $type === 'var' || $left !== '' || $raw[$t - 1][0] !== 'text') continue;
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
                elseif ($this->trimBlocks && $type !== 'var' && $right !== '+') {
                    if (str_starts_with($q, "\r\n")) $q = substr($q, 2); elseif (str_starts_with($q, "\n")) $q = substr($q, 1);
                }
                unset($q);
            }
        }
        foreach ($raw as $r) if ($r[0] !== 'comment' && !($r[0] === 'text' && $r[1] === '')) $this->toks[] = [$r[0], $r[1], 1 + substr_count($s, "\n", 0, $r[4])];
    }

    /** (a, b=1): the parameters of a macro or call block */
    private function params(string $src): array
    {
        $params = [];
        if (trim($src) !== '') {
            $e = new Expr($src);
            do {
                $p = $e->need('name')[1];
                $params[] = [$p, $e->accept('op', '=') ? $e->expr() : null];
            } while ($e->accept('op', ','));
            $e->end();
        }
        return $params;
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
                    if (!preg_match('/^(.+?)\s+in\s+(.+)$/s', $rest, $m)) throw new TemplateSyntaxError("Bad {% for $rest %}");
                    $targets = array_map('trim', explode(',', trim($m[1], '() ')));
                    foreach ($targets as $t) if (!preg_match('/^\w+$/', $t)) throw new TemplateSyntaxError("Unsupported loop target '$t' (nested unpacking)");
                    $e = new Expr($m[2]);
                    $iter = $e->expr(false);
                    $cond = $e->accept('name', 'if') ? $e->expr() : null;
                    $e->end();
                    $body = $this->block(['else', 'endfor']);
                    $else = [];
                    if (str_starts_with($this->toks[$this->at][1] ?? '', 'else')) { $this->at++; $else = $this->block(['endfor']); }
                    $this->at++;
                    $out[] = ['for', $targets, $iter, $cond, $body, $else];
                    break;
                case 'set':
                    if (preg_match('/^([A-Za-z_][\w.]*(?:\s*,\s*[A-Za-z_]\w*)*)\s*=(?!=)(.*)$/s', $rest, $m)) {
                        $out[] = ['set', array_map('trim', explode(',', $m[1])), (new Expr($m[2]))->whole()];
                    } else {   // a block set
                        $name = trim($rest);
                        if (!preg_match('/^\w+$/', $name)) throw new TemplateSyntaxError("Bad {% set $rest %}");
                        $body = $this->block(['endset']);
                        $this->at++;
                        $out[] = ['setblock', $name, $body];
                    }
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
                    if (!preg_match('/^(\w+)$/', $rest, $m)) throw new TemplateSyntaxError("Unsupported {% block $rest %} (scoped blocks are not supported)");
                    $body = $this->block(['endblock']);
                    $this->at++;
                    $out[] = ['block', $m[1], $body];
                    break;
                case 'extends':
                    $out[] = ['extends', (new Expr($rest))->whole()];
                    break;
                case 'include':
                    $ignore = (bool)preg_match('/\s+ignore\s+missing(?=\s|$)/', $rest);
                    $rest = trim(preg_replace(['/\s+ignore\s+missing(?=\s|$)/', '/\s+with\s+context\s*$/'], '', $rest));
                    if (preg_match('/\s+without\s+context\s*$/', $rest)) throw new TemplateSyntaxError('{% include ... without context %} is not supported');
                    $out[] = ['include', (new Expr($rest))->whole(), $ignore];
                    break;
                case 'import':
                    if (!preg_match('/^(.+?)\s+as\s+(\w+)(?:\s+with(?:out)?\s+context)?$/s', $rest, $m)) throw new TemplateSyntaxError("Bad {% import $rest %}");
                    $out[] = ['import', (new Expr($m[1]))->whole(), $m[2]];
                    break;
                case 'from':
                    if (!preg_match('/^(.+?)\s+import\s+(.+?)(?:\s+with(?:out)?\s+context)?$/s', $rest, $m)) throw new TemplateSyntaxError("Bad {% from $rest %}");
                    $pairs = [];
                    foreach (explode(',', $m[2]) as $item) {
                        if (!preg_match('/^\s*(\w+)(?:\s+as\s+(\w+))?\s*$/', $item, $q)) throw new TemplateSyntaxError("Bad {% from $rest %}");
                        $pairs[] = [$q[1], $q[2] ?? $q[1]];
                    }
                    $out[] = ['from', (new Expr($m[1]))->whole(), $pairs];
                    break;
                case 'raw': case 'endraw':   // (the lexer kept the text between them as it is)
                    break;
                case 'generation':   // (transformers' assistant mask marker: its content as it is)
                    $out[] = ['group', $this->block(['endgeneration'])];
                    $this->at++;
                    break;
                case 'break': case 'continue':
                    $out[] = [$kw];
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
