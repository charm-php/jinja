<?php
namespace Charm\Jinja;

/** @internal renders a tree */
final class Runtime
{
    /** @var array<string, mixed> the context: the variables of the render, the globals, the top-level sets */
    public array $c = [];
    public string $head = '';   // what a child template printed before its {% extends %}
    public ?Template $parent = null; // set by {% extends %}
    /** @var array<string, list<\Closure>> the bodies of each block, the most derived template's first */
    public array $blocks = [];

    /** autoescape is on: set from the environment, and by {% autoescape %} */
    public bool $esc;

    public function __construct(public readonly Environment $env) { $this->esc = $env->autoescape; }

    /** a PHP value as a template value: arrays that are not lists (and objects) become dicts, recursively */
    public static function import(mixed $v): mixed
    {
        if (!is_array($v)) {
            if ($v === null || is_scalar($v) || $v instanceof JDict || $v instanceof JNamespace || $v instanceof Undefined || $v instanceof JCallable || $v instanceof Markup) return $v;
            if ($v instanceof \Closure) return new JCallable(fn(...$a) => self::import($v(...self::export($a))));
            if ($v instanceof \JsonSerializable) $v = $v->jsonSerialize();
            if (is_object($v)) $v = get_object_vars($v) ?: new JDict();
            if (!is_array($v)) return $v;
        }
        if (array_is_list($v)) {
            foreach ($v as $k => $x) {   // (a list of scalars is used as it is)
                if ($x === null || is_scalar($x)) continue;
                $y = self::import($x);
                if ($y !== $x) $v[$k] = $y;
            }
            return $v;
        }
        $d = [];
        foreach ($v as $k => $x) $d[(string)$k] = $x === null || is_scalar($x) ? $x : self::import($x);
        return new JDict($d);
    }

    /** a template value as a plain PHP value: dicts become associative arrays, an undefined value null */
    public static function export(mixed $v): mixed
    {
        if ($v instanceof JDict || $v instanceof JNamespace) return array_map([self::class, 'export'], $v->items);
        if ($v instanceof Undefined) return null;
        if (is_array($v)) return array_map([self::class, 'export'], $v);
        return $v;
    }

    /** the context: the render's variables, then the environment's globals, then the builtin functions */
    public function start(array $context): void
    {
        $this->c = array_map([self::class, 'import'], $context) + $this->env->globals + (self::$builtins ??= self::builtins());
    }

    /** @var array<string, JCallable> */
    private static ?array $builtins = null;

    /** range(), dict(), namespace(), cycler(), joiner(), lipsum(): the globals every template has (made once) */
    private static function builtins(): array
    {
        return [
            'namespace' => new JCallable(fn(mixed $d = null, ...$kw) => new JNamespace(($d instanceof JDict ? $d->items : []) + array_filter($kw, 'is_string', ARRAY_FILTER_USE_KEY))),
            'cycler' => new JCallable(function (...$items) {
                $pos = 0;
                $c = new JDict(['items' => $items, 'current' => $items[0] ?? null]);
                $c->items['next'] = new JCallable(function () use (&$pos, $items, $c) { $r = $items[$pos]; $pos = ($pos + 1) % count($items); $c->items['current'] = $items[$pos]; return $r; });
                $c->items['reset'] = new JCallable(function () use (&$pos, $items, $c) { $pos = 0; $c->items['current'] = $items[0] ?? null; return null; });
                return $c;
            }),
            'joiner' => new JCallable(function ($sep = ', ') { $first = true; return new JCallable(function () use (&$first, $sep) { if ($first) { $first = false; return ''; } return $sep; }); }),
            'lipsum' => new JCallable(function ($n = 5, $html = true, $min = 20, $max = 100) { $r = Text::lipsum((int)$n, (bool)$html, (int)$min, (int)$max); return $html ? new Markup($r) : $r; }),
            'range' => new JCallable(function ($a, $b = null, $c = 1) { if ($b === null) [$a, $b] = [0, $a]; if ($c == 0) throw new TemplateError('range() arg 3 must not be zero'); if (abs(($b - $a) / $c) > 100000) throw new SecurityError('Range too big. The sandbox blocks ranges larger than MAX_RANGE (100000).'); $r = []; for ($i = $a; $c > 0 ? $i < $b : $i > $b; $i += $c) $r[] = $i; return $r; }),
            'dict' => new JCallable(fn(...$kw) => new JDict(array_filter($kw, 'is_string', ARRAY_FILTER_USE_KEY))),
        ];
    }

    /** the context plus the locals of a generated function that are assigned: the context of an included template */
    public function ctx(array $locals, Unassigned $u): array
    {
        return array_filter($locals, fn($v) => $v !== $u) + $this->c;
    }

    /** a name not in the context: undefined, or none if it is there as none */
    public function miss(array $c, string $name): mixed
    {
        return array_key_exists($name, $c) ? null : new ($this->env->undefined)($name);
    }

    /** **mapping in a call: its items as named arguments */
    public static function dictItems(mixed $v): array
    {
        return $v instanceof JDict ? $v->items : throw new TemplateError('argument after ** must be a mapping, not ' . self::typeName($v));
    }

    public static function unpack(mixed $v, int $n): array
    {
        $vals = self::iterable($v);
        if (count($vals) !== $n) throw new TemplateError('Cannot unpack ' . count($vals) . " values into $n");
        return array_values($vals);
    }

    public static function setAttr(mixed $ns, string $obj, string $attr, mixed $v): void
    {
        if (!$ns instanceof JNamespace) throw new TemplateRuntimeError('cannot assign attribute on non-namespace object');
        $ns->items[$attr] = $v;
    }

    /** a name of an imported module; undefined (an error when used) if it does not export it */
    public function imported(JDict $module, string $what): mixed
    {
        return array_key_exists($what, $module->items) ? $module->items[$what] : new ($this->env->undefined)($what);
    }

    public static function neg(mixed $v): mixed
    {
        self::num($v, '-');
        return -$v;
    }

    /** a call of a template value with positional and named arguments */
    public function call(mixed $f, array $args, string $what): mixed
    {
        if ($f instanceof JDict && $f->call !== null) return ($f->call)(...$args);
        if (!$f instanceof JCallable) throw $f instanceof Undefined && $f->unsafe !== null ? new SecurityError($f->unsafe) : new UndefinedError("$what is " . ($f instanceof Undefined ? 'undefined' : 'not callable'));
        return ($f->fn)(...$args);
    }

    /** {% block %}: renders where the parent places it; a child template's own blocks are rendered by the parent */
    public function renderBlock(string $name, ?array $locals = null): string
    {
        return $this->parent !== null ? '' : $this->callBlock($name, 0, $locals);
    }

    /** a block of the chain: $level 0 is the most derived; $locals (a scoped block) are visible to it */
    public function callBlock(string $name, int $level, ?array $locals = null): string
    {
        $chain = $this->blocks[$name] ?? throw new TemplateRuntimeError("Block '$name' not found");
        $saved = $this->c;
        if ($locals !== null) $this->c = $locals + $this->c;
        $this->c['super'] = new JCallable(function () use ($name, $level, $chain) {
            $r = $level + 1 < count($chain) ? $this->callBlock($name, $level + 1) : throw new UndefinedError("there is no parent block called '$name'.");
            return $this->esc ? new Markup($r) : $r;
        });
        try {
            return $chain[$level]($this);
        } finally {
            if ($locals !== null) $this->c = $saved;
            elseif (array_key_exists('super', $saved)) $this->c['super'] = $saved['super'];
            else unset($this->c['super']);
        }
    }

    /** {% extends %}: the parent's blocks join the chain now, so self.name() sees them */
    public function extend(Template $parent): void
    {
        if ($this->parent !== null) throw new TemplateRuntimeError('extended multiple times');
        $this->parent = $parent;
        foreach ($parent->blocks() as $name => $block) $this->blocks[$name][] = $block;
    }

    /** self: its attributes are the template's blocks, callable */
    public function self(): JDict
    {
        $d = [];
        foreach ($this->blocks as $name => $_) $d[$name] = new JCallable(function () use ($name) { $r = $this->callBlock($name, 0); return $this->esc ? new Markup($r) : $r; });
        return new JDict($d);
    }

    /** {% include %}: a name, or a list of names of which the first that exists is used */
    public function include(mixed $names, bool $ignoreMissing, ?array $ctx): string
    {
        foreach (is_array($names) ? $names : [$names] as $name) {
            $t = $this->env->load(self::str($name), true);
            if ($t !== null) return $t->render($ctx ?? []);
        }
        if ($ignoreMissing) return '';
        throw new TemplateNotFound(is_array($names) ? 'none of the templates exist: ' . implode(', ', array_map([self::class, 'str'], $names)) : "Template '" . self::str($names) . "' not found");
    }

    /** the items a loop goes over: a list's, a dict's keys, a string's characters */
    public static function iterable(mixed $v, bool $undefinedEmpty = false): array
    {
        if (is_array($v)) return $v;
        if ($v instanceof Group) return [$v->grouper, $v->list];
        if ($v instanceof Markup) return array_map(fn($c) => new Markup($c), mb_str_split($v->text));
        if ($v instanceof JDict) return array_map('strval', array_keys($v->items));
        if (is_string($v)) return mb_str_split($v);
        if ($v instanceof Undefined && $undefinedEmpty) { $v->check(); return []; }
        if ($v === null && $undefinedEmpty) throw new TemplateError("'NoneType' object is not iterable");
        throw new TemplateError(self::typeName($v) . ' is not iterable');
    }

    public static function key(mixed $k): string
    {
        if (is_string($k)) return $k;
        if (is_int($k) || is_float($k) || is_bool($k) || $k === null) return self::str($k);
        throw new TemplateError('Unhashable key ' . self::typeName($k));
    }

    /** the sandbox: methods that would change a list or a dict, and dunder names, are not reachable */
    /** a dict's attributes that are not its keys: 1 methods, 2 mutators (refused) */
    private const SPECIAL = ['get' => 1, 'items' => 1, 'keys' => 1, 'values' => 1, 'copy' => 1, 'append' => 2, 'clear' => 2, 'extend' => 2, 'insert' => 2, 'pop' => 2, 'remove' => 2, 'reverse' => 2, 'sort' => 2, 'popitem' => 2, 'setdefault' => 2, 'update' => 2];
    private const MUTATORS = ['append' => 1, 'clear' => 1, 'extend' => 1, 'insert' => 1, 'pop' => 1, 'remove' => 1, 'reverse' => 1, 'sort' => 1, 'popitem' => 1, 'setdefault' => 1, 'update' => 1];

    private static function unsafe(mixed $o, string $name): Undefined
    {
        return new Undefined($name, "access to attribute '$name' of '" . self::typeName($o) . "' object is unsafe.");
    }

    private function undef(string $name, mixed $of = null): Undefined
    {
        return new ($this->env->undefined)($name, null, $of === null ? null : self::typeName($of));
    }

    public function attr(mixed $o, string $name): mixed
    {
        if ($o instanceof JDict) {   // (as in Python, a dict's methods win over its keys: d.items is the method, d['items'] the key)
            if (isset(self::SPECIAL[$name])) return self::SPECIAL[$name] === 1 ? $this->method($o, $name) : self::unsafe($o, $name);
            if (array_key_exists($name, $o->items)) return $o->items[$name];
            return $name[0] === '_' && str_starts_with($name, '__') && str_ends_with($name, '__') ? self::unsafe($o, $name) : $this->undef($name, $o);
        }
        if ($name[0] === '_' && str_starts_with($name, '__') && str_ends_with($name, '__')) return self::unsafe($o, $name);
        if (isset(self::MUTATORS[$name]) && is_array($o)) return self::unsafe($o, $name);
        if ($o instanceof Undefined) return $name === '_undefined_name' ? $o->name : $o->attr($name);
        if ($o instanceof JNamespace) return array_key_exists($name, $o->items) ? $o->items[$name] : $this->undef($name, $o);
        if ($o instanceof Group) return match ($name) { 'grouper', '0' => $o->grouper, 'list', '1' => $o->list, default => $this->undef($name, $o) };
        if (is_array($o) && preg_match('/^\d+$/', $name)) return $o[(int)$name] ?? $this->undef($name, $o);
        return $this->method($o, $name) ?? $this->undef($name, $o);
    }

    public function item(mixed $o, mixed $k): mixed
    {
        if ($o instanceof Group) $o = [$o->grouper, $o->list];
        if ($o instanceof Undefined) return $o->attr(self::repr($k));
        if ($o instanceof JDict) {
            $key = is_string($k) ? $k : self::key($k);
            return array_key_exists($key, $o->items) ? $o->items[$key] : $this->undef(is_string($k) ? $k : '', $o);
        }
        if ($o instanceof JNamespace) return $o->items[(string)$k] ?? $this->undef((string)$k, $o);
        if (is_array($o) || is_string($o)) {
            if (is_string($k)) return $this->attr($o, $k);
            if (!is_int($k) && !is_bool($k)) throw new TemplateError('Indices must be integers, not ' . self::typeName($k));
            $n = is_array($o) ? count($o) : mb_strlen($o);
            $i = $k < 0 ? $n + $k : (int)$k;
            if ($i < 0 || $i >= $n) return $this->undef('', $o);
            return is_array($o) ? $o[$i] : mb_substr($o, $i, 1);
        }
        return $this->undef(is_string($k) ? $k : '', $o);
    }

    /** Python's slicing of a list or string */
    public static function slice(mixed $o, mixed $a, mixed $b, mixed $step): mixed
    {
        $isStr = is_string($o);
        $items = $isStr ? mb_str_split($o) : (is_array($o) ? $o : throw new TemplateError('Cannot slice ' . self::typeName($o)));
        $n = count($items);
        $step = $step ?? 1;
        if ($step == 0) throw new TemplateError('slice step cannot be zero');
        $norm = function ($v, $def) use ($n, $step) {
            if ($v === null) return $def;
            $v = (int)$v;
            if ($v < 0) $v += $n;
            return $step > 0 ? max(0, min($n, $v)) : max(-1, min($n - 1, $v));
        };
        $start = $norm($a, $step > 0 ? 0 : $n - 1);
        $stop = $norm($b, $step > 0 ? $n : -1);
        $r = [];
        for ($i = $start; $step > 0 ? $i < $stop : $i > $stop; $i += $step) $r[] = $items[$i];
        return $isStr ? implode('', $r) : $r;
    }

    /** Markup's methods: those of its text, with the text arguments escaped and a text result Markup again */
    private function markupMethod(Markup $o, string $name): ?JCallable
    {
        $m = $this->method($o->text, $name);
        if ($m === null) return null;
        $one = fn($y) => $y instanceof Markup ? $y->text : (is_string($y) ? Markup::escape($y)->text : $y);
        $esc = fn($x) => $x instanceof JDict ? new JDict(array_map($one, $x->items)) : (is_array($x) ? array_map($one, $x) : $one($x));
        $wrap = fn($r) => is_string($r) ? new Markup($r) : (is_array($r) ? array_map(fn($y) => is_string($y) ? new Markup($y) : $y, $r) : $r);
        return new JCallable(fn(...$a) => $wrap(($m->fn)(...array_map($esc, $a))));
    }

    /** the bound methods of strings, dicts and lists that templates call */
    public function method(mixed $o, string $name): ?JCallable
    {
        if ($o instanceof Markup) return $this->markupMethod($o, $name);
        if (is_string($o)) {
            return match ($name) {
                'startswith' => new JCallable(fn($p) => self::anyOf($p, fn($x) => str_starts_with($o, (string)$x))),
                'endswith' => new JCallable(fn($p) => self::anyOf($p, fn($x) => str_ends_with($o, (string)$x))),
                'strip' => new JCallable(fn($c = null) => self::strip($o, $c, 3)),
                'lstrip' => new JCallable(fn($c = null) => self::strip($o, $c, 1)),
                'rstrip' => new JCallable(fn($c = null) => self::strip($o, $c, 2)),
                'split' => new JCallable(fn($sep = null, $max = -1) => self::split($o, $sep, (int)$max)),
                'rsplit' => new JCallable(fn($sep = null, $max = -1) => self::rsplit($o, $sep, (int)$max)),
                'splitlines' => new JCallable(fn() => preg_split('/\r\n|\r|\n/', rtrim($o, "\r\n")) ?: []),
                'upper' => new JCallable(fn() => mb_strtoupper($o)),
                'lower' => new JCallable(fn() => mb_strtolower($o)),
                'title' => new JCallable(fn() => mb_convert_case($o, MB_CASE_TITLE)),
                'capitalize' => new JCallable(fn() => mb_strtoupper(mb_substr($o, 0, 1)) . mb_strtolower(mb_substr($o, 1))),
                'replace' => new JCallable(fn($a, $b, $count = -1) => $count < 0 ? str_replace((string)$a, (string)$b, $o) : self::replaceN($o, (string)$a, (string)$b, (int)$count)),
                'find' => new JCallable(fn($s) => ($p = mb_strpos($o, (string)$s)) === false ? -1 : $p),
                'count' => new JCallable(fn($s) => substr_count($o, (string)$s)),
                'join' => new JCallable(fn($items) => implode($o, array_map([self::class, 'str'], self::iterable($items)))),
                'format' => new JCallable(fn(...$a) => $this->pyformat($o, $a)),
                'format_map' => new JCallable(fn($d) => $this->pyformat($o, $d instanceof JDict ? $d->items : throw new TemplateError('format_map needs a mapping'))),
                'isdigit' => new JCallable(fn() => preg_match('/^\d+$/', $o) === 1),
                default => null,
            };
        }
        if ($o instanceof JDict) {
            return match ($name) {
                'get' => new JCallable(fn($k, $d = null) => array_key_exists(self::key($k), $o->items) ? $o->items[self::key($k)] : $d),
                'items' => new JCallable(fn() => array_map(null, array_map('strval', array_keys($o->items)), array_values($o->items))),
                'keys' => new JCallable(fn() => array_map('strval', array_keys($o->items))),
                'values' => new JCallable(fn() => array_values($o->items)),
                'copy' => new JCallable(fn() => new JDict($o->items)),
                default => null,
            };
        }
        if (is_array($o)) {
            return match ($name) {
                'index' => new JCallable(function ($x) use ($o) { foreach ($o as $i => $v) if (self::eq($v, $x)) return $i; throw new TemplateError('not in list'); }),
                'count' => new JCallable(fn($x) => count(array_filter($o, fn($v) => self::eq($v, $x)))),
                default => null,
            };
        }
        return null;
    }

    /** Python's str.center(): the extra padding goes on the left when the text's length and the width are both odd */
    public static function center(string $s, int $width): string
    {
        $pad = $width - mb_strlen($s);
        if ($pad <= 0) return $s;
        $left = intdiv($pad, 2) + ($pad & $width & 1);
        return str_repeat(' ', $left) . $s . str_repeat(' ', $pad - $left);
    }

    public static function anyOf(mixed $p, \Closure $f): bool
    {
        foreach (is_array($p) ? $p : [$p] as $x) if ($f($x)) return true;
        return false;
    }

    public static function strip(string $s, ?string $chars, int $sides): string
    {
        if ($chars === null) {
            $ws = '\s\x{85}\x{a0}\x{1680}\x{2000}-\x{200a}\x{2028}\x{2029}\x{202f}\x{205f}\x{3000}';
            if ($sides & 1) $s = preg_replace("/^[$ws]+/u", '', $s);
            if ($sides & 2) $s = preg_replace("/[$ws]+\$/u", '', $s);
            return $s;
        }
        $cs = preg_quote($chars, '/');
        if ($sides & 1) $s = preg_replace("/^[$cs]+/u", '', $s);
        if ($sides & 2) $s = preg_replace("/[$cs]+\$/u", '', $s);
        return $s;
    }

    public static function split(string $s, ?string $sep, int $max): array
    {
        if ($sep === null) {
            $s = self::strip($s, null, 1);
            if ($s === '') return [];
            return $max < 0 ? preg_split('/\s+/u', self::strip($s, null, 2)) : preg_split('/\s+/u', $s, $max + 1);
        }
        if ($sep === '') throw new TemplateError('empty separator');
        return $max < 0 ? explode($sep, $s) : explode($sep, $s, $max + 1);
    }

    public static function rsplit(string $s, ?string $sep, int $max): array
    {
        if ($max < 0 || $sep === null) return self::split($s, $sep, $max);
        $parts = explode($sep, $s);
        if (count($parts) <= $max + 1) return $parts;
        $head = implode($sep, array_slice($parts, 0, count($parts) - $max));
        return [$head, ...array_slice($parts, count($parts) - $max)];
    }

    public static function replaceN(string $s, string $a, string $b, int $n): string
    {
        if ($a === '') return $s;
        $out = '';
        while ($n-- > 0 && ($p = strpos($s, $a)) !== false) { $out .= substr($s, 0, $p) . $b; $s = substr($s, $p + strlen($a)); }
        return $out . $s;
    }

    /** str.format(): {}, {0}, {name}, with .attr and [key] lookups (through attr()/item(), so the sandbox applies), !r !s and a format spec */
    public function pyformat(string $f, array $a): string
    {
        $i = 0;
        return preg_replace_callback('/\{\{|\}\}|\{([^{}!:.\[]*)((?:\.\w+|\[[^\]]*\])*)(?:!([rsa]))?(?::([^{}]*))?\}/', function ($m) use ($a, &$i) {
            if ($m[0] === '{{') return '{';
            if ($m[0] === '}}') return '}';
            $k = $m[1] === '' ? $i++ : (ctype_digit($m[1]) ? (int)$m[1] : $m[1]);
            if (!array_key_exists($k, $a)) throw new TemplateError(is_int($k) ? 'Replacement index ' . $k . ' out of range for positional args tuple' : "KeyError: '$k'");
            $v = $a[$k];
            preg_match_all('/\.(\w+)|\[([^\]]*)\]/', $m[2], $parts, PREG_SET_ORDER);
            foreach ($parts as $p) $v = isset($p[2]) ? $this->item($v, ctype_digit($p[2]) ? (int)$p[2] : $p[2]) : $this->attr($v, $p[1]);
            $s = ($m[3] ?? '') === 'r' ? self::repr($v) : self::str($v);
            return isset($m[4]) && $m[4] !== '' ? self::formatSpec($v, $s, $m[4]) : $s;
        }, $f);
    }

    /** the common cases of Python's format specification mini-language: [[fill]align][sign][0][width][.precision][type] */
    private static function formatSpec(mixed $v, string $s, string $spec): string
    {
        if (!preg_match('/^(?:(.)?([<>^=]))?([+ -])?(0)?(\d+)?(?:\.(\d+))?([sdfxXobeEgG%])?$/su', $spec, $m)) throw new TemplateError("Invalid format specifier '$spec'");
        [, $fill, $align, $sign, $zero, $width, $prec, $type] = $m + array_fill(0, 8, '');
        if ($type === 'f' || $type === '%') { $s = number_format((float)$v * ($type === '%' ? 100 : 1), $prec === '' ? 6 : (int)$prec, '.', '') . ($type === '%' ? '%' : ''); }
        elseif ($type === 'd') $s = (string)(int)$v;
        elseif ($type === 'x' || $type === 'X' || $type === 'o' || $type === 'b') $s = $type === 'b' ? decbin((int)$v) : sprintf('%' . $type, (int)$v);
        elseif ($prec !== '' && $type === '' && is_string($v)) $s = mb_substr($s, 0, (int)$prec);
        if ($sign === '+' && is_numeric($v) && $v >= 0) $s = '+' . $s;
        if ($width === '' || mb_strlen($s) >= (int)$width) return $s;
        $pad = (int)$width - mb_strlen($s);
        if ($zero !== '' && $align === '') [$fill, $align] = ['0', '='];
        $fill = $fill === '' ? ' ' : $fill;
        $align = $align === '' ? (is_string($v) ? '<' : '>') : $align;
        return match ($align) {
            '<' => $s . str_repeat($fill, $pad),
            '^' => str_repeat($fill, intdiv($pad, 2)) . $s . str_repeat($fill, $pad - intdiv($pad, 2)),
            '=' => (($s[0] ?? '') === '-' || ($s[0] ?? '') === '+' ? $s[0] . str_repeat($fill, $pad) . substr($s, 1) : str_repeat($fill, $pad) . $s),
            default => str_repeat($fill, $pad) . $s,
        };
    }

    public static function truthy(mixed $v): bool
    {
        if ($v instanceof Undefined) { $v->check(); return false; }
        if ($v instanceof JDict) return $v->items !== [];
        if ($v instanceof JNamespace || $v instanceof JCallable) return true;
        if (is_array($v)) return $v !== [];
        if (is_string($v)) return $v !== '';
        if ($v instanceof Markup) return $v->text !== '';
        if (is_float($v)) return $v != 0.0;
        return (bool)$v;
    }

    public static function num(mixed $v, string $op): void
    {
        if (!is_int($v) && !is_float($v) && !is_bool($v)) throw $v instanceof Undefined ? new UndefinedError($v->message()) : new TemplateError("Unsupported operand type for $op: " . self::typeName($v));
    }

    public static function binary(string $op, mixed $a, mixed $b): mixed
    {
        if ((is_int($a) || is_float($a)) && (is_int($b) || is_float($b)) && $op !== '~') return match ($op) {
            '+' => $a + $b, '-' => $a - $b, '*' => $a * $b,
            '/' => $a / $b,
            '//' => is_int($a) && is_int($b) ? intdiv($a, $b) : (int)floor($a / $b),
            '%' => is_int($a) && is_int($b) ? $a % $b : fmod($a, $b),
            '**' => $a ** $b,
        };
        if ($a instanceof Markup || $b instanceof Markup) return self::markupBinary($op, $a, $b);
        if ($op === '~') return self::str($a) . self::str($b);
        if ($op === '+') {
            if (is_string($a) && is_string($b)) return $a . $b;
            if (is_array($a) && is_array($b)) return [...$a, ...$b];
            if ($a instanceof Undefined || $b instanceof Undefined) throw new UndefinedError('An undefined value in +');
            if (is_string($a) || is_string($b)) throw new TemplateError('can only concatenate str (not "' . self::typeName(is_string($a) ? $b : $a) . '") to str');
        }
        if ($op === '*' && (is_string($a) || is_array($a)) && is_int($b)) return is_string($a) ? str_repeat($a, max(0, $b)) : array_merge(...array_fill(0, max(0, $b), $a) ?: [[]]);
        if ($op === '%' && is_string($a)) return self::percent($a, is_array($b) ? $b : [$b]);
        self::num($a, $op); self::num($b, $op);
        return match ($op) {
            '+' => $a + $b, '-' => $a - $b, '*' => $a * $b,
            '/' => $a / $b,
            '//' => is_int($a) && is_int($b) ? intdiv($a, $b) : (int)floor($a / $b),
            '%' => is_int($a) && is_int($b) ? $a % $b : fmod($a, $b),
            '**' => $a ** $b,
        };
    }

    /** Markup + text escapes the text; Markup * n and Markup % args stay Markup */
    private static function markupBinary(string $op, mixed $a, mixed $b): mixed
    {
        if ($op === '+' || $op === '~') {
            if (($a instanceof Markup || is_string($a)) && ($b instanceof Markup || is_string($b)) || $op === '~') return new Markup(Markup::escape($a)->text . Markup::escape($b)->text);
            throw new TemplateError('can only concatenate str (not "' . self::typeName($a instanceof Markup ? $b : $a) . '") to str');
        }
        if ($op === '*' && $a instanceof Markup && is_int($b)) return new Markup(str_repeat($a->text, max(0, $b)));
        if ($op === '%' && $a instanceof Markup) return new Markup(self::percent($a->text, array_map([Markup::class, 'escape'], is_array($b) ? $b : [$b])));
        throw new TemplateError("Unsupported operand type for $op: Markup");
    }

    /** what {{ x }} prints when autoescape may be on */
    public function out(mixed $v): string
    {
        return $this->esc ? self::escape($v) : self::str($v);
    }

    /** a ~ b when autoescape may be on */
    public function cat(mixed $a, mixed $b): mixed
    {
        return $this->esc ? self::mjoin($a, $b) : self::str($a) . self::str($b);
    }

    /** {{ }} under autoescape */
    public static function escape(mixed $v): string
    {
        return $v instanceof Markup ? $v->text : (is_string($v) ? strtr($v, ['&' => '&amp;', '<' => '&lt;', '>' => '&gt;', "'" => '&#39;', '"' => '&#34;']) : Markup::escape($v)->text);
    }

    /** a ~ b under autoescape: Markup if either is, with the other escaped */
    public static function mjoin(mixed $a, mixed $b): mixed
    {
        return $a instanceof Markup || $b instanceof Markup ? new Markup(Markup::escape($a)->text . Markup::escape($b)->text) : self::str($a) . self::str($b);
    }

    /** "%s" % x (the %s and %d forms) */
    public static function percent(string $f, array $a): string
    {
        $i = 0;
        return preg_replace_callback('/%([sdr%])/', function ($m) use ($a, &$i) { return $m[1] === '%' ? '%' : ($m[1] === 'r' ? self::repr($a[$i++] ?? '') : self::str($a[$i++] ?? '')); }, $f);
    }

    public static function eq(mixed $a, mixed $b): bool
    {
        if (is_string($a) && is_string($b)) return $a === $b;
        if ($a instanceof Markup) $a = $a->text;
        if ($b instanceof Markup) $b = $b->text;
        if (is_string($a) && is_string($b)) return $a === $b;
        if ($a instanceof Undefined || $b instanceof Undefined) return $a instanceof Undefined && $b instanceof Undefined;
        $na = is_int($a) || is_float($a) || is_bool($a);
        $nb = is_int($b) || is_float($b) || is_bool($b);
        if ($na && $nb) return $a == $b;
        if ($a instanceof JDict && $b instanceof JDict) {
            if (count($a->items) !== count($b->items)) return false;
            foreach ($a->items as $k => $v) if (!array_key_exists($k, $b->items) || !self::eq($v, $b->items[$k])) return false;
            return true;
        }
        if (is_array($a) && is_array($b)) {
            if (count($a) !== count($b)) return false;
            foreach ($a as $k => $v) if (!self::eq($v, $b[$k])) return false;
            return true;
        }
        return $a === $b;
    }

    public static function compare(string $op, mixed $a, mixed $b): bool
    {
        if ($op === '==') return self::eq($a, $b);
        if ($op === '!=') return !self::eq($a, $b);
        if ($a instanceof Markup) $a = $a->text;
        if ($b instanceof Markup) $b = $b->text;
        $ok = ((is_int($a) || is_float($a) || is_bool($a)) && (is_int($b) || is_float($b) || is_bool($b))) || (is_string($a) && is_string($b)) || (is_array($a) && is_array($b));
        if (!$ok) throw new TemplateError("'$op' not supported between " . self::typeName($a) . ' and ' . self::typeName($b));
        $c = is_string($a) ? strcmp($a, $b) : ($a <=> $b);
        return match ($op) { '<' => $c < 0, '>' => $c > 0, '<=' => $c <= 0, '>=' => $c >= 0 };
    }

    public static function contains(mixed $hay, mixed $needle): bool
    {
        if (is_string($hay) && is_string($needle)) return str_contains($hay, $needle);
        if ($hay instanceof Markup) $hay = $hay->text;
        if ($needle instanceof Markup) $needle = $needle->text;
        if (is_string($hay)) {
            if (!is_string($needle)) throw new TemplateError("'in <string>' requires string as left operand, not " . self::typeName($needle));
            return str_contains($hay, $needle);
        }
        if ($hay instanceof JDict) return is_string($needle) || is_int($needle) ? array_key_exists((string)$needle, $hay->items) : false;
        if ($hay instanceof JNamespace) return is_string($needle) && array_key_exists($needle, $hay->items);
        if (is_array($hay)) { foreach ($hay as $v) if (self::eq($v, $needle)) return true; return false; }
        if ($hay instanceof Undefined) { $hay->check(); return false; }   // (jinja2's Undefined iterates as empty)
        throw new TemplateError("argument of type '" . self::typeName($hay) . "' is not iterable");
    }

    public static function typeName(mixed $v): string
    {
        return match (true) {
            $v === null => 'NoneType', is_bool($v) => 'bool', is_int($v) => 'int', is_float($v) => 'float', is_string($v) => 'str',
            $v instanceof Markup => 'Markup', is_array($v) => 'list', $v instanceof JDict => 'dict', $v instanceof Undefined => 'Undefined', $v instanceof JNamespace => 'Namespace', default => 'function',
        };
    }

    /** Python's str() */
    public static function str(mixed $v): string
    {
        if (is_string($v)) return $v;
        if ($v instanceof Undefined) return $v->print();
        if ($v instanceof Markup) return $v->text;
        return self::repr($v);
    }

    /** Python's repr() (str() for the items of lists and dicts) */
    public static function repr(mixed $v): string
    {
        if ($v instanceof Group) $v = [$v->grouper, $v->list];
        if ($v === null) return 'None';
        if ($v === true) return 'True';
        if ($v === false) return 'False';
        if (is_int($v)) return (string)$v;
        if (is_float($v)) return self::float($v);
        if (is_string($v)) {
            $q = str_contains($v, "'") && !str_contains($v, '"') ? '"' : "'";
            $e = strtr($v, ['\\' => '\\\\', "\n" => '\\n', "\r" => '\\r', "\t" => '\\t']);
            return $q . ($q === "'" ? str_replace("'", "\\'", $e) : $e) . $q;
        }
        if (is_array($v)) return '[' . implode(', ', array_map([self::class, 'repr'], $v)) . ']';
        if ($v instanceof JDict) {
            $p = [];
            foreach ($v->items as $k => $x) $p[] = self::repr((string)$k) . ': ' . self::repr($x);
            return '{' . implode(', ', $p) . '}';
        }
        if ($v instanceof JNamespace) return '<Namespace ' . substr(self::repr(new JDict($v->items)), 1, -1) . '>';
        if ($v instanceof Undefined) return $v->print();
        return '<function>';
    }

    /** a float as PHP prints it */
    public static function float(float $v): string
    {
        return (string)$v;
    }

    /** json.dumps (ensure_ascii=$ascii) with Python's separators (', ', ': '; ',' and ': ' with an indent) */
    public static function json(mixed $v, ?int $indent = null, ?array $sep = null, bool $sortKeys = false, bool $ascii = false, int $level = 0): string
    {
        [$item, $kv] = $sep ?? ($indent === null ? [', ', ': '] : [',', ': ']);
        $nl = $indent === null ? '' : "\n" . str_repeat(' ', $indent * ($level + 1));
        $end = $indent === null ? '' : "\n" . str_repeat(' ', $indent * $level);
        if ($v instanceof Undefined) throw new UndefinedError('Object of type Undefined is not JSON serializable');
        if ($v === null) return 'null';
        if ($v === true) return 'true';
        if ($v === false) return 'false';
        if (is_int($v)) return (string)$v;
        if (is_float($v)) return is_nan($v) ? 'NaN' : (is_infinite($v) ? ($v > 0 ? 'Infinity' : '-Infinity') : json_encode($v, JSON_PRESERVE_ZERO_FRACTION));
        if (is_string($v)) {
            $q = json_encode($v, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_LINE_TERMINATORS | ($ascii ? 0 : JSON_UNESCAPED_UNICODE) | JSON_INVALID_UTF8_SUBSTITUTE);
            if ($q === false) throw new TemplateError('Cannot encode a string as JSON');
            return $q;
        }
        if (is_array($v)) {
            if ($v === []) return '[]';
            return '[' . $nl . implode($item . $nl, array_map(fn($x) => self::json($x, $indent, $sep, $sortKeys, $ascii, $level + 1), $v)) . $end . ']';
        }
        if ($v instanceof JDict || $v instanceof JNamespace) {
            $items = $v->items;
            if ($items === []) return '{}';
            if ($sortKeys) ksort($items, SORT_STRING);
            $p = [];
            foreach ($items as $k => $x) $p[] = self::json((string)$k, null, null, false, $ascii) . $kv . self::json($x, $indent, $sep, $sortKeys, $ascii, $level + 1);
            return '{' . $nl . implode($item . $nl, $p) . $end . '}';
        }
        throw new TemplateError('Object of type ' . self::typeName($v) . ' is not JSON serializable');
    }

    public static function length(mixed $v): int
    {
        if (is_string($v)) return mb_strlen($v);
        if (is_array($v)) return count($v);
        if ($v instanceof Markup) return mb_strlen($v->text);
        if ($v instanceof JDict) return count($v->items);
        if ($v instanceof Undefined) { $v->check(); return 0; }
        throw new TemplateError("object of type '" . self::typeName($v) . "' has no len()");
    }

    /** the sort key of a value for sort, unique, min, max, groupby: strings lower-cased unless $cs, attributes (a,b) followed */
    private function ordering(bool $cs, mixed $attribute): \Closure
    {
        $attrs = $attribute === null ? [] : (is_int($attribute) ? [$attribute] : explode(',', (string)$attribute));
        $fix = fn($v) => !$cs && ($v instanceof Markup || is_string($v)) ? mb_strtolower((string)$v) : $v;
        return function ($x) use ($attrs, $fix) {
            if (!$attrs) return $fix($x);
            $k = array_map(fn($p) => $fix($this->attrPath($x, trim((string)$p))), $attrs);
            return count($k) === 1 ? $k[0] : $k;
        };
    }

    /** attribute access for filters' attribute= (a.b.c, or an index) */
    public function attrPath(mixed $v, string $path): mixed
    {
        foreach (explode('.', $path) as $p) $v = preg_match('/^\d+$/', $p) && is_array($v) ? ($v[(int)$p] ?? new Undefined($p)) : $this->attr($v, $p);
        return $v;
    }

    /** @internal the names of the builtin filters and tests (the compiler refuses a template that uses another, unless it is registered) */
    public const FILTERS = ['abs', 'attr', 'batch', 'capitalize', 'center', 'count', 'd', 'default', 'dictsort', 'e', 'escape', 'filesizeformat', 'first', 'float', 'forceescape', 'format', 'groupby', 'indent', 'int', 'items', 'join', 'last', 'length', 'list', 'lower', 'map', 'max', 'min', 'pprint', 'random', 'reject', 'rejectattr', 'replace', 'reverse', 'round', 'safe', 'select', 'selectattr', 'slice', 'sort', 'string', 'striptags', 'sum', 'title', 'tojson', 'trim', 'truncate', 'unique', 'upper', 'urlencode', 'urlize', 'wordcount', 'wordwrap', 'xmlattr'];
    public const TESTS = ['callable', 'defined', 'divisibleby', 'eq', 'equalto', 'escaped', 'even', 'false', 'float', 'ge', 'gt', 'greaterthan', 'in', 'integer', 'iterable', 'le', 'lower', 'lt', 'lessthan', 'mapping', 'ne', 'none', 'number', 'odd', 'sameas', 'sequence', 'string', 'true', 'undefined', 'upper', 'boolean', 'startingwith'];

    private const MARKUP_TEXT = ['upper' => 1, 'lower' => 1, 'capitalize' => 1, 'title' => 1, 'trim' => 1, 'center' => 1, 'indent' => 1, 'truncate' => 1, 'wordwrap' => 1, 'reverse' => 1];

    public function filter(string $name, mixed $v, array $a, array $kw): mixed
    {
        if ($v instanceof Markup && isset(self::MARKUP_TEXT[$name])) { $r = $this->filter($name, $v->text, $a, $kw); return is_string($r) ? new Markup($r) : $r; }
        if (isset($this->env->filters[$name])) return self::import(($this->env->filters[$name])(self::export($v), ...self::export($a), ...self::export($kw)));
        switch ($name) {
            case 'trim': return self::strip(self::str($v), $a[0] ?? $kw['chars'] ?? null, 3);
            case 'tojson':
                $plain = $this->env->plainJson;
                $indent = isset($a[0]) || isset($kw['indent']) ? (int)($a[0] ?? $kw['indent']) : null;
                $json = self::json($v, $indent, $kw['separators'] ?? null, (bool)($kw['sort_keys'] ?? !$plain), !$plain);
                return $plain ? $json : new Markup(strtr($json, ['<' => '\\u003c', '>' => '\\u003e', '&' => '\\u0026', "'" => '\\u0027']));
            case 'length': case 'count': return self::length($v);
            case 'string': return $v instanceof Markup ? $v : self::str($v);
            case 'safe': return $v instanceof Markup ? $v : new Markup(self::str($v));
            case 'e': case 'escape': return Markup::escape($v);
            case 'forceescape': return Markup::escape(self::str($v));
            case 'default': case 'd':
                $bool = (bool)($a[1] ?? $kw['boolean'] ?? false);
                return ($v instanceof Undefined || ($bool && !self::truthy($v))) ? (array_key_exists(0, $a) ? $a[0] : (array_key_exists('default_value', $kw) ? $kw['default_value'] : '')) : $v;
            case 'items':
                if ($v instanceof Undefined) return [];
                if (!$v instanceof JDict) throw new TemplateError('items: not a mapping');
                return array_map(null, array_map('strval', array_keys($v->items)), array_values($v->items)) ?: [];
            case 'dictsort':
                $items = $v instanceof JDict ? $v->items : [];
                $by = $a[1] ?? $kw['by'] ?? 'key';
                $cs = (bool)($a[0] ?? $kw['case_sensitive'] ?? false);
                $pairs = array_map(null, array_map('strval', array_keys($items)), array_values($items)) ?: [];
                usort($pairs, function ($x, $y) use ($by, $cs) { $p = $x[$by === 'value' ? 1 : 0]; $q = $y[$by === 'value' ? 1 : 0]; if (!$cs && is_string($p) && is_string($q)) { $p = mb_strtolower($p); $q = mb_strtolower($q); } return is_string($p) ? strcmp($p, $q) : $p <=> $q; });
                if ($a[2] ?? $kw['reverse'] ?? false) $pairs = array_reverse($pairs);
                return $pairs;
            case 'replace':
                if ($this->esc || $v instanceof Markup) {   // (the text is escaped unless it is Markup; so are the arguments of a Markup's replace)
                    $htmlish = $v instanceof Markup || $a[0] instanceof Markup || $a[1] instanceof Markup;
                    $c = $a[2] ?? $kw['count'] ?? null;
                    if ($htmlish) { $t = Markup::escape($v)->text; $x = Markup::escape($a[0])->text; $y = Markup::escape($a[1])->text; }
                    else { $t = self::str($v); $x = self::str($a[0]); $y = self::str($a[1]); }
                    $r = $c === null ? str_replace($x, $y, $t) : self::replaceN($t, $x, $y, (int)$c);
                    return $htmlish ? new Markup($r) : $r;
                }
                return ($c = $a[2] ?? $kw['count'] ?? null) === null ? str_replace(self::str($a[0]), self::str($a[1]), self::str($v)) : self::replaceN(self::str($v), self::str($a[0]), self::str($a[1]), (int)$c);
            case 'upper': return mb_strtoupper(self::str($v));
            case 'lower': return mb_strtolower(self::str($v));
            case 'capitalize': $s = self::str($v); return mb_strtoupper(mb_substr($s, 0, 1)) . mb_strtolower(mb_substr($s, 1));
            case 'title': return mb_convert_case(self::str($v), MB_CASE_TITLE);
            case 'first': $l = self::iterable($v); return $l ? $l[0] : new Undefined('first');
            case 'last': $l = self::iterable($v); return $l ? $l[count($l) - 1] : new Undefined('last');
            case 'list': return self::iterable($v, true);
            case 'reverse': return is_string($v) ? implode('', array_reverse(mb_str_split($v))) : array_reverse(self::iterable($v));
            case 'join':
                $items = self::iterable($v, true);
                if (isset($a[1]) || isset($kw['attribute'])) $items = array_map(fn($x) => $this->attrPath($x, (string)($a[1] ?? $kw['attribute'])), $items);
                $d = $a[0] ?? $kw['d'] ?? '';
                if ($this->esc) {   // (as jinja2: if any item or the separator is Markup, the others are escaped and the result is Markup)
                    $html = $d instanceof Markup || array_filter($items, fn($x) => $x instanceof Markup);
                    if ($html) return new Markup(implode(Markup::escape($d)->text, array_map(fn($x) => Markup::escape($x)->text, $items)));
                }
                return implode(self::str($d), array_map([self::class, 'str'], $items));
            case 'map':
                if (!self::truthy($v)) return [];
                $items = self::iterable($v, true);
                if (isset($kw['attribute'])) return array_map(fn($x) => ($r = $this->attrPath($x, (string)$kw['attribute'])) instanceof Undefined && isset($kw['default']) ? $kw['default'] : $r, $items);
                $f = array_shift($a);
                return array_map(fn($x) => $this->filter((string)$f, $x, $a, $kw), $items);
            case 'select': case 'reject':
                if (!self::truthy($v)) return [];
                $items = self::iterable($v, true);
                $t = array_shift($a);
                return array_values(array_filter($items, fn($x) => ($t === null ? self::truthy($x) : $this->test((string)$t, $x, $a)) === ($name === 'select')));
            case 'selectattr': case 'rejectattr':
                if (!self::truthy($v)) return [];
                $items = self::iterable($v, true);
                $attr = (string)array_shift($a);
                $t = array_shift($a);
                return array_values(array_filter($items, fn($x) => ($t === null ? self::truthy($this->attrPath($x, $attr)) : $this->test((string)$t, $this->attrPath($x, $attr), $a)) === ($name === 'selectattr')));
            case 'unique':
                $key = $this->ordering((bool)($a[0] ?? $kw['case_sensitive'] ?? false), $a[1] ?? $kw['attribute'] ?? null);
                $out = [];
                $seen = [];
                foreach (self::iterable($v) as $x) { $k = serialize($key($x)); if (isset($seen[$k])) continue; $seen[$k] = true; $out[] = $x; }
                return $out;
            case 'sort':
                $items = self::iterable($v);
                $key = $this->ordering((bool)($a[1] ?? $kw['case_sensitive'] ?? false), $a[2] ?? $kw['attribute'] ?? null);
                usort($items, fn($x, $y) => $key($x) <=> $key($y));
                return ($a[0] ?? $kw['reverse'] ?? false) ? array_reverse($items) : $items;
            case 'sum':
                $attr = $a[0] ?? $kw['attribute'] ?? null;
                $sum = $a[1] ?? $kw['start'] ?? 0;
                foreach (self::iterable($v) as $x) $sum = self::binary('+', $sum, $attr !== null ? $this->attrPath($x, (string)$attr) : $x);
                return $sum;
            case 'min': case 'max':
                $l = self::iterable($v);
                if (!$l) return new Undefined($name);
                $key = $this->ordering((bool)($a[0] ?? $kw['case_sensitive'] ?? false), $a[1] ?? $kw['attribute'] ?? null);
                $best = $l[0];
                foreach ($l as $x) if (($name === 'min' ? $key($x) <=> $key($best) : $key($best) <=> $key($x)) < 0) $best = $x;
                return $best;
            case 'groupby':
                $key = $this->ordering((bool)($a[2] ?? $kw['case_sensitive'] ?? false), null);
                $attr = (string)($a[0] ?? $kw['attribute']);
                $hasDefault = array_key_exists(1, $a) || array_key_exists('default', $kw);
                $default = $a[1] ?? $kw['default'] ?? null;
                $get = function ($x) use ($attr, $hasDefault, $default) { $r = $this->attrPath($x, $attr); return $r instanceof Undefined && $hasDefault ? $default : $r; };
                $items = self::iterable($v);
                $keyed = array_map(fn($x) => [$key($g = $get($x)), $g, $x], $items);
                usort($keyed, fn($p, $q) => $p[0] <=> $q[0]);
                $groups = [];
                foreach ($keyed as [$k, $g, $x]) {
                    if ($groups && $groups[count($groups) - 1][2] === $k) $groups[count($groups) - 1][1][] = $x;
                    else $groups[] = [$g, [$x], $k];   // (the grouper is the first member's own value)
                }
                return array_map(fn($g) => new Group($g[0], $g[1]), $groups);
            case 'slice':
                $items = self::iterable($v);
                $n = (int)($a[0] ?? $kw['slices']);
                $fill = $a[1] ?? $kw['fill_with'] ?? null;
                $per = intdiv(count($items), $n); $extra = count($items) % $n; $off = 0; $out = [];
                for ($i = 0; $i < $n; $i++) {
                    $start = $off + $i * $per;
                    if ($i < $extra) $off++;
                    $tmp = array_slice($items, $start, $off + ($i + 1) * $per - $start);
                    if ($fill !== null && $i >= $extra) $tmp[] = $fill;
                    $out[] = $tmp;
                }
                return $out;
            case 'xmlattr':
                $parts = [];
                foreach ($v instanceof JDict ? $v->items : throw new TemplateError('xmlattr needs a mapping') as $k => $x) {
                    if ($x === null || $x instanceof Undefined) continue;
                    if (preg_match('/[\s\/>=]/', (string)$k)) throw new TemplateError('Invalid character in attribute name: ' . self::repr((string)$k));
                    $parts[] = Markup::escape((string)$k)->text . '="' . Markup::escape($x)->text . '"';
                }
                $r = implode(' ', $parts);
                $r = ($a[0] ?? $kw['autospace'] ?? true) && $r !== '' ? " $r" : $r;
                return $this->esc ? new Markup($r) : $r;
            case 'wordwrap':
                return Text::wordwrap(self::str($v), (int)($a[0] ?? $kw['width'] ?? 79), (bool)($a[1] ?? $kw['break_long_words'] ?? true), (string)($a[2] ?? $kw['wrapstring'] ?? "\n"), (bool)($a[3] ?? $kw['break_on_hyphens'] ?? true));
            case 'filesizeformat': return Text::fileSize((float)$v, (bool)($a[0] ?? $kw['binary'] ?? false));
            case 'urlize':
                $rel = array_filter(explode(' ', (string)($kw['rel'] ?? $a[2] ?? '')));
                if ($kw['nofollow'] ?? $a[1] ?? false) $rel[] = 'nofollow';
                $rel[] = 'noopener';
                $rel = array_unique($rel); sort($rel);
                $r = Text::urlize(self::str($v), isset($a[0]) || isset($kw['trim_url_limit']) ? (int)($a[0] ?? $kw['trim_url_limit']) : null, implode(' ', $rel), $a[3] ?? $kw['target'] ?? null, (array)($a[4] ?? $kw['extra_schemes'] ?? []));
                return $this->esc ? new Markup($r) : $r;
            case 'pprint': return self::repr($v);
            case 'random':
                $l = self::iterable($v);
                return $l ? $l[array_rand($l)] : new Undefined('random');
            case 'int':
                $base = (int)($a[1] ?? $kw['base'] ?? 10);
                if ($base !== 10 && is_string($v)) {
                    $digits = strtolower(preg_replace('/^[-+]?(?:0[xob])?/i', '', trim($v)));
                    foreach (str_split($digits) as $ch) if (!ctype_alnum($ch) || base_convert($ch, 36, 10) >= $base) return (int)($a[0] ?? $kw['default'] ?? 0);
                    return $digits === '' ? (int)($a[0] ?? $kw['default'] ?? 0) : intval(trim($v), $base);
                }
                return is_numeric($v) ? (int)$v : (int)($a[0] ?? $kw['default'] ?? 0);
            case 'float': return is_numeric($v) ? (float)$v : (float)($a[0] ?? $kw['default'] ?? 0.0);
            case 'abs': self::num($v, 'abs'); return abs($v);
            case 'round':
                self::num($v, 'round');
                $p = (int)($a[0] ?? $kw['precision'] ?? 0);
                return match ($a[1] ?? $kw['method'] ?? 'common') {
                    'ceil' => ceil($v * 10 ** $p) / 10 ** $p,
                    'floor' => floor($v * 10 ** $p) / 10 ** $p,
                    default => round((float)$v, $p, PHP_ROUND_HALF_EVEN),
                };
            case 'attr': return $v instanceof JDict && !str_starts_with((string)$a[0], '__') ? ($this->method($v, (string)$a[0]) ?? new Undefined((string)$a[0])) : $this->attr($v, (string)$a[0]);
            case 'truncate':
                $s = self::str($v);
                [$len, $killwords, $end, $leeway] = [(int)($a[0] ?? $kw['length'] ?? 255), (bool)($a[1] ?? $kw['killwords'] ?? false), (string)($a[2] ?? $kw['end'] ?? '...'), (int)($a[3] ?? $kw['leeway'] ?? 5)];
                if (mb_strlen($s) <= $len + $leeway) return $s;
                $cut = mb_substr($s, 0, $len - mb_strlen($end));
                return ($killwords ? $cut : (preg_replace('/\s+\S*$/u', '', $cut) ?? $cut)) . $end;
            case 'center': return self::center(self::str($v), (int)($a[0] ?? $kw['width'] ?? 80));
            case 'striptags': return html_entity_decode(trim(preg_replace('/\s+/u', ' ', preg_replace('/<!--.*?-->|<[^>]*>/s', '', self::str($v)))), ENT_QUOTES | ENT_HTML5);
            case 'urlencode':
                if ($v instanceof JDict || (is_array($v))) {
                    $pairs = $v instanceof JDict ? array_map(null, array_keys($v->items), array_values($v->items)) : $v;
                    return implode('&', array_map(fn($p) => str_replace('%20', '+', rawurlencode(self::str($p[0]))) . '=' . str_replace('%20', '+', rawurlencode(self::str($p[1]))), $pairs));
                }
                return str_replace('%2F', '/', rawurlencode(self::str($v)));
            case 'wordcount': return count(preg_split('/\s+/u', trim(self::str($v)), -1, PREG_SPLIT_NO_EMPTY));
            case 'indent':
                $w = $a[0] ?? $kw['width'] ?? 4; $pad = is_string($w) ? $w : str_repeat(' ', (int)$w);
                $first = (bool)($a[1] ?? $kw['first'] ?? false); $blank = (bool)($a[2] ?? $kw['blank'] ?? false);
                $lines = explode("\n", self::str($v));
                foreach ($lines as $i => $l) if ($i > 0 ? ($blank || trim($l) !== '') : $first) $lines[$i] = $pad . $l;
                return implode("\n", $lines);
            case 'format': return $v instanceof Markup ? self::markupBinary('%', $v, $kw ?: $a) : self::percent(self::str($v), $a);
            case 'batch':
                $chunks = array_chunk(self::iterable($v), (int)$a[0]);
                if (isset($a[1]) && $chunks) while (count($chunks[count($chunks) - 1]) < (int)$a[0]) $chunks[count($chunks) - 1][] = $a[1];
                return $chunks;
        }
        throw new TemplateRuntimeError("No filter named '$name'.");
    }

    public function test(string $name, mixed $v, array $a): bool
    {
        if ($v instanceof Markup && $name !== 'escaped') $v = $v->text;
        if (isset($this->env->tests[$name])) return (bool)($this->env->tests[$name])(self::export($v), ...self::export($a));
        return match ($name) {
            'escaped' => $v instanceof Markup,
            'defined' => !$v instanceof Undefined,
            'undefined' => $v instanceof Undefined,
            'none' => $v === null,
            'string' => is_string($v),
            'number' => is_int($v) || is_float($v) || is_bool($v),
            'integer' => is_int($v),
            'float' => is_float($v),
            'boolean' => is_bool($v),
            'true' => $v === true,
            'false' => $v === false,
            'mapping' => $v instanceof JDict,
            'iterable' => is_array($v) || is_string($v) || $v instanceof JDict,
            'sequence' => is_array($v) || is_string($v) || $v instanceof JDict,
            'callable' => $v instanceof JCallable,
            'odd' => is_int($v) && $v % 2 !== 0,
            'even' => is_int($v) && $v % 2 === 0,
            'divisibleby' => is_int($v) && $v % (int)$a[0] === 0,
            'in' => self::contains($a[0], $v),
            'eq', 'equalto', '==' => self::eq($v, $a[0]),
            'ne', '!=' => !self::eq($v, $a[0]),
            'lt', 'lessthan', '<' => self::compare('<', $v, $a[0]),
            'le', '<=' => self::compare('<=', $v, $a[0]),
            'gt', 'greaterthan', '>' => self::compare('>', $v, $a[0]),
            'ge', '>=' => self::compare('>=', $v, $a[0]),
            'sameas' => $v === $a[0],
            'lower' => is_string($v) && mb_strtolower($v) === $v,
            'upper' => is_string($v) && mb_strtoupper($v) === $v,
            'startingwith' => is_string($v) && str_starts_with($v, (string)$a[0]),
            default => throw new TemplateRuntimeError("No test named '$name'."),
        };
    }

    /** strftime() of the formats templates use (%d %b %Y %B %m %y %H %M %S %A %a %j %%) */
    public static function strftime(string $f, \DateTimeImmutable $t): string
    {
        return preg_replace_callback('/%([a-zA-Z%])/', fn($m) => match ($m[1]) {
            'd' => $t->format('d'), 'b' => $t->format('M'), 'B' => $t->format('F'), 'Y' => $t->format('Y'), 'y' => $t->format('y'), 'm' => $t->format('m'),
            'H' => $t->format('H'), 'M' => $t->format('i'), 'S' => $t->format('s'), 'A' => $t->format('l'), 'a' => $t->format('D'), 'j' => sprintf('%03d', (int)$t->format('z') + 1),
            'e' => $t->format('j'), '%' => '%', default => $m[0],
        }, $f);
    }
}
