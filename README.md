# charm/jinja

[Jinja](https://jinja.palletsprojects.com) templates in PHP 8.3+, as Hugging Face chat templates use them: the language of
`ImmutableSandboxedEnvironment(trim_blocks=True, lstrip_blocks=True)` from Python's jinja2, plus template inheritance, include and import
through a `Loader`. No dependencies beyond `ext-mbstring`.

Correctness is measured, not claimed: `tests/data/corpus.json` holds what **jinja2 3.1.6 renders** for 136 templates of this repo's own, six real
chat templates (Qwen2.5, Qwen3, Mistral v0.3, SmolLM2, Phi-3.5, OLMo 2) on eleven conversations, and 11 templates that are *not* supported. Every
rendering is compared byte for byte, and where jinja2 raises, this library must raise a `TemplateError` too. `research/make_corpus.py` regenerates
the corpus (`research/venv` with `pip install jinja2`); sources and licences of the borrowed chat templates are in `tests/data/templates/SOURCES.md`.

```
composer require charm/jinja
```

## Usage

```php
use Charm\Jinja\Environment;

$env = Environment::huggingFace();   // trim_blocks, lstrip_blocks, raise_exception(), strftime_now(), transformers' tojson
$template = $env->fromString($chatTemplate);
echo $template->render(['messages' => $messages, 'tools' => $tools, 'add_generation_prompt' => true, 'bos_token' => '<s>']);

$env = new Environment();            // jinja2's defaults
$env->addFilter('shout', fn(string $s, string $end = '!') => strtoupper($s) . $end);   // {{ x | shout(end='?') }}
$env->addTest('short', fn(string $s) => strlen($s) < 4);                                // {% if x is short %}
$env->addGlobal('greet', fn(string $who) => "Hello, $who");                             // {{ greet('x') }}; or a plain value
```

- `new Environment(trimBlocks, lstripBlocks, plainJson, loader, cache, autoReload, strictReload, logger)`; `Environment::huggingFace(?DateTimeImmutable $now)`.
- `$env->fromString($source): Template`, `$env->load($name): Template` (through the `Loader`), `$template->render(array $context): string`.
- `addFilter()`, `addTest()`, `addGlobal()`. Custom functions, filters and tests get plain PHP values (dicts are associative arrays, an undefined value is
  `null`, keyword arguments arrive as PHP named arguments) and what they return is imported like a context. A closure given to `render()` is callable
  from the template too.
- `TemplateError` (a `RuntimeException`): `getMessage()` is the bare message (`raise_exception('x')` gives exactly `x`), `getTemplateLine()` the 1-based line.
- Context values: scalars, `null`, lists, associative arrays and objects (their public properties, or `JsonSerializable`). An empty array is a list.
- `plainJson`: `tojson` as transformers has it (non-ASCII kept, keys unsorted). Off: jinja2's own (ASCII only, keys sorted, `< > & '` escaped).
- Loaders: `ArrayLoader`, `DirectoryLoader` (refuses `..` and absolute names), or your own `Loader::source(string $name): ?string`.

## Speed

A template is parsed once and turned into closures; rendering calls closures. Text is appended without a call, the `loop` variable is only built for loops
that mention it, and the `Environment` keeps one `Template` per source (calling `fromString()` for every render costs one `sha1`).

`php bench/bench.php` and `research/venv/bin/python research/bench.py` (same templates, same data; outputs are byte-identical) on this machine
(PHP 8.5.12, Python 3.12.3 with jinja2 3.1.6 sandboxed, templates compiled once; renders per second):

| | PHP | PHP opcache + tracing JIT | Python jinja2 |
|---|---:|---:|---:|
| Qwen2.5 chat template, 29 messages with tool calls, 5 tools | 2,030 | 3,180 | 2,470 |
| loop-heavy: 500 rows, namespace counter, filters, `loop.*` | 235 | 346 | 144 |
| compile the chat template | 900 | 1,390 | 97 |

Without the JIT the chat template renders at about 0.8x the speed of jinja2, the loop template at 1.6x. The profile is flat (variable lookup, attribute
access, closure calls); turning the tree into generated PHP code would be the next step if it matters.

### Caching compiled templates

The parsed template (a PHP array literal, `<?php return [...];`) is cached, so a new process skips the parse; closures are built from it on load.
(This is not generated executable code: the closure building at load is cheap, but a PHP source generator would remove it.)

`cache:` is a directory (`FilesystemCache`), `false`, a PSR-16 `Psr\SimpleCache\CacheInterface`, or null for the default. The default directory is the first
writable of `$CHARM_JINJA_CACHE` (`0` disables), `$XDG_CACHE_HOME/charm/jinja`, `~/.cache/charm/jinja`, `sys_get_temp_dir()/charm-jinja-<uid>`; if none is
writable (or writing fails later) templates are kept in memory and `$env->cacheStatus()` says `memory: <why>`; it never throws. Files are written atomically
(temporary file in the same directory, `rename`) with the umask's permissions, so concurrent writers are harmless.

- A template from a string is keyed by a hash of its source (plus library version and options): the source is hashed, never stored.
- A template from a `Loader` that is `Stamped` (`DirectoryLoader`) is keyed by directory, name, mtime and size: a fresh hit is one `stat`, the source is
  not read. Caveat: an edit within the same second that keeps the size is missed. `strictReload: true` hashes the contents instead (reads the file at every
  load); `autoReload: false` never checks (not even a `stat`); the cache is then only emptied by deleting the directory.
- A PSR-16 cache stores the PHP source of the tree under a PSR-16-safe key (`charm_jinja_<sha1>`) and `eval`s it once per process. Use it when there is no
  writable directory shared between processes. The filesystem cache is the default because only a real PHP file is kept by opcache (no parse, no `eval`).
- No dependency on `psr/*`: the interfaces appear only in types and `instanceof` (`psr/simple-cache` and `psr/log` are in `suggest`). An optional
  `logger:` (PSR-3) hears about compiles (debug) and a cache that cannot be written (warning).

## What is supported

The ledger: `yes` = covered by the corpus, `not yet` = refused with a `TemplateError` (the corpus has a case that proves it for the ones marked ✓).

| Feature | Status |
|---|---|
| `{{ }}`, `{% %}`, `{# #}`, `{% raw %}`; line numbers in errors | yes |
| whitespace: `-`, `+`, `trim_blocks`, `lstrip_blocks`, newline normalisation, the final newline dropped | yes |
| literals: numbers, strings (with escapes, adjacent concatenation), lists, tuples (as lists), dicts, `true/false/none` (any case) | yes |
| operators: `+ - * / // % **`, `~`, comparisons (chained), `and or not`, `in`, `not in`, `is [not]`, `if/else` expressions, slices, attribute and item access | yes |
| `{% if/elif/else %}`, `{% for %}` (unpacking, `else`, `if` filter, `loop.index/index0/revindex/revindex0/first/last/length/previtem/nextitem/cycle/depth/depth0`), `{% break %}`/`{% continue %}` | yes |
| `{% set %}` (names, unpacking, `namespace()` attributes, block form), `{% do %}`, `{% generation %}` (transformers) | yes |
| `{% macro %}` with defaults and keyword arguments, `{% call %}` with `caller()` and arguments, `{% filter %}` | yes |
| `{% extends %}`, `{% block %}`, `super()`, `{% include %}` (`ignore missing`), `{% import %}`, `{% from ... import %}` | yes |
| globals `range`, `dict`, `namespace`; with `huggingFace()`: `raise_exception`, `strftime_now` | yes |
| str methods: `split rsplit strip lstrip rstrip startswith endswith upper lower title capitalize replace find count join format splitlines isdigit`, `%` formatting; dict `get items keys values`; list `index count` | yes |
| filters: `abs attr batch capitalize center count default d dictsort e escape first float forceescape format indent int items join last length list lower map max min reject rejectattr replace reverse round safe select selectattr sort string striptags sum title tojson trim truncate unique upper urlencode wordcount` | yes |
| tests: `callable defined divisibleby eq equalto even false float ge gt greaterthan in integer iterable le lt lessthan mapping ne none number odd sameas sequence string true undefined` (and `lower`, `upper`) | yes |
| `{% extends %}` etc. with a `Loader`; `PHP closures` as filters/tests/globals | yes |
| filters `groupby` ✓, `slice`, `random`, `pprint`, `filesizeformat`, `xmlattr`, `urlize`, `wordwrap`, `dictsort` by value tuples, `min/max` with `attribute`/`case_sensitive`, `sort` of several keys | not yet |
| `{% for ... recursive %}`, nested loop-target unpacking `for i, (a, b) in` ✓, `loop.changed()` ✓, `{% with %}` ✓, `{% block ... scoped %}`, `self.name()`, `{% include ... without context %}`, `{% import ... with context %}` | not yet |
| `{% autoescape %}` ✓, the `autoescape` environment option, `Markup` | not yet (only the explicit `e` filter) |
| `{% set x \| filter %}...{% endset %}` ✓, `cycler`, `joiner`, `lipsum` ✓, `{% trans %}`, line statements and line comments, custom delimiters, `{% macro %}` `varargs`/`kwargs` | not yet |
| Strict/chainable undefined modes (the default `Undefined` is implemented: prints empty, errors on attribute access) | not yet |

Known differences from Python that no template of the corpus depends on: tuples are lists (they print as `[1, 2]`, not `(1, 2)`); dict keys are
strings (`{1: 'a'}` prints `{'1': 'a'}`); integers are PHP's 64-bit ones; `round()` rounds half to even on the binary value PHP sees, which can differ from
Python in the last place for decimals like 2.675; blocks are not scoped (a block sees the variables of the place where its parent puts it).
Block `{% block %}` bodies inside a `for` see the loop variables, which jinja2 does not allow without `scoped`.

## Tests

`composer install && vendor/bin/phpunit` (PHP 8.3 and 8.4 and 8.5 pass; PHP 8.2 cannot install the dev dependencies of PHPUnit 11.5 here, the library itself
uses nothing newer than 8.2). 231 tests: the corpus, environment API, error lines, loaders, and the cache (fresh hits read no source, changed mtime/size
recompile, concurrent writers never leave a partial file, the environment variable / XDG fallbacks, an unwritable directory, PSR-16).
