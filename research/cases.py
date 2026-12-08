# Feature snippets ported from Skein's chat tests (same author), then more cases
# (name, template, vars)
S = [
    ('whitespace', "a\n  {% if true %}\n    b\n  {% endif %}\nc {{- ' d ' -}} e\n{%- if true %} f{% endif +%}\n  {%+ if true %}g{% endif %}\n{# c #}\nh", {}),
    ('lstrip-after-trim', "{% for x in [1, 2] %}\n  {% if x %}\n  {{ x }}\n  {% endif %}\n{% endfor %}end", {}),
    ('loop', "{% for x in xs if x != 3 %}{{ loop.index0 }}{{ loop.index }}{{ loop.revindex }}{{ loop.first }}{{ loop.last }}{{ loop.length }}{{ loop.previtem }}{{ loop.nextitem }}|{% else %}none{% endfor %}{% for x in [] %}a{% else %}empty{% endfor %}", {'xs': [1, 2, 3, 4]}),
    ('loop-control', "{% for x in range(10) %}{% if x == 2 %}{% continue %}{% endif %}{% if x > 5 %}{% break %}{% endif %}{{ x }}{% endfor %}", {}),
    ('scoping', "{% set a = 1 %}{% set ns = namespace(b=1) %}{% for x in [5] %}{% set a = x %}{% set ns.b = x %}{{ a }}{% endfor %}{{ a }}{{ ns.b }}{% if true %}{% set c = 7 %}{% endif %}{{ c }}", {}),
    ('macro', "{% macro first(x, y='d', z=none) %}[{{ x }}{{ y }}{{ z }}{{ later(x) }}]{% endmacro %}{{ first(1) }}{{ first(2, 'e') }}{{ first(3, z=4) }}{% macro later(v) %}<{{ v }}>{% endmacro %}", {}),
    ('macro-defined-later', "{% macro first(x) %}[{{ later(x) }}]{% endmacro %}{% macro later(v) %}<{{ v }}>{% endmacro %}{{ first(1) }}", {}),
    ('set-block', "{% set s %}A{{ 1 + 1 }}B{% endset %}{{ s | length }}{{ s }}{% set p, q = [1, 2] %}{{ q }}{{ p }}", {}),
    ('str', "{{ none }} {{ true }} {{ 1.0 }} {{ 0.1 + 0.2 }} {{ [1, 'a', none, true, 2.5] }} {{ {'k': 'v', 'n': [1]} }} {{ 'it\\'s' }} {{ [\"it's\"] }} {{ 1e-5 }} {{ 10 / 4 }} {{ 7 // 2 }} {{ -7 // 2 }} {{ 7 % 3 }} {{ 2 ** 10 }}", {}),
    ('tojson', "{{ x | tojson }}|{{ x | tojson(indent=2) }}|{{ 'é\"\\\\\\n<b>&' | tojson }}|{{ [] | tojson }}{{ {} | tojson }}|{{ 1.5 | tojson }}{{ 3 | tojson }}{{ none | tojson }}", {'x': {'a': [1, 2.0, {'b': None}], 'c': 'ü', 'd': True}}),
    ('filters', "{{ '  x  ' | trim }}|{{ 'abc' | upper }}{{ 'ABC' | lower }}|{{ [3, 1, 2] | sort | join(',') }}|{{ [1, 2] | first }}{{ [1, 2] | last }}|{{ 'a-b' | replace('-', '+') }}|{{ xs | map(attribute='n') | list }}|{{ xs | selectattr('n', 'equalto', 2) | list | length }}|{{ xs | rejectattr('n', 'equalto', 2) | map(attribute='n') | join }}|{{ undefined_v | default('dflt') }}{{ none | default('nd') }}{{ '' | default('e', true) }}|{% for k, v in {'b': 1, 'A': 2} | dictsort %}{{ k }}{{ v }}{% endfor %}|{% for k, v in {'x': 1} | items %}{{ k }}{{ v }}{% endfor %}|{{ [1, 1, 2] | unique | list }}|{{ [1, 2, 3] | reverse | list }}{{ 'abc' | reverse }}|{{ [1, 2, 3] | sum }}{{ [4, 2] | min }}{{ [4, 2] | max }}|{{ '3' | int + 1 }}{{ '2.5' | float }}|{{ 'a b  c' | wordcount }}|{{ 'x\\ny' | indent(2) }}|{{ [1, none, 0, 2] | select | list }}{{ [1, none] | reject('none') | list }}|{{ 'hello world' | title }}{{ 'hELLO' | capitalize }}|{{ 3.14159 | round(2) }}|{{ 'ab' | list }}|{{ '%s-%s' | format(1, 'x') }}|{{ 'x' | string ~ 1 }}|{{ 'abc' | length }}{{ [1, 2] | count }}", {'xs': [{'n': 1}, {'n': 2}, {'n': 3}]}),
    ('tests', "{{ x is defined }}{{ y is defined }}{{ y is undefined }}{{ none is none }}{{ 'a' is string }}{{ 1 is number }}{{ 1 is integer }}{{ 1.0 is float }}{{ true is boolean }}{{ true is true }}{{ false is false }}{{ {} is mapping }}{{ [] is mapping }}{{ [] is iterable }}{{ 'a' is iterable }}{{ [] is sequence }}{{ 3 is odd }}{{ 4 is even }}{{ 9 is divisibleby 3 }}{{ 1 is in [1] }}{{ 'a' is eq 'a' }}{{ x is not none }}", {'x': 1}),
    ('methods', "{{ 'a,b,,c'.split(',') }}{{ ' a  b '.split() }}{{ 'a b c'.split(' ', 1) }}|{{ 'xxhixx'.strip('x') }}{{ '  hi'.lstrip() }}{{ 'hi  '.rstrip() }}|{{ 'abc'.startswith('ab') }}{{ 'abc'.endswith(('x', 'c')) }}|{{ d.get('a') }}{{ d.get('z', 9) }}{{ d.get('z') }}|{{ d.keys() | list }}{{ d.values() | list }}|{% for k, v in d.items() %}{{ k }}={{ v }};{% endfor %}|{{ 'abcdef'[1:4] }}{{ 'abcdef'[::-1] }}{{ [1, 2, 3, 4][-2:] }}{{ [1, 2, 3, 4][::2] }}{{ 'héllo'[1] }}|{{ 'a{}b{}'.format(1, 2) }}{{ ', '.join(['x', 'y']) }}|{{ 'aXbX'.replace('X', '-', 1) }}{{ 'abc'.find('c') }}{{ 'a\\nb'.splitlines() }}", {'d': {'a': 1, 'b': 2}}),
    ('ops', "{{ 'a' in 'cat' }}{{ 'x' not in ['y'] }}{{ 'k' in {'k': 1} }}{{ 1 if false }}|{{ 'y' if true else 'n' }}|{{ 1 ~ 2 ~ 'x' }}{{ 'a' + 'b' }}{{ [1] + [2] }}{{ 'ab' * 2 }}|{{ not none and 1 or 2 }}{{ none or 'z' }}|{{ 1 < 2 < 3 }}{{ 'a' < 'b' }}{{ 1 == 1.0 }}{{ '1' == 1 }}{{ [1, 2] == [1, 2] }}|{{ -x }}{{ (1, 2) | length }}|{{ messages[0].role }}{{ messages[0]['content'] }}{{ messages[-1].missing is defined }}", {'x': 3}),
    ('undefined', "{{ u }}{% for i in u %}x{% endfor %}{{ u | length }}{{ 'a' in u }}{% if u %}t{% else %}f{% endif %}{{ u is none }}", {}),
    ('strftime', "{{ strftime_now('%d %b %Y') }} {{ strftime_now('%Y-%m-%d %H:%M') }} {{ strftime_now('%A %B') }}", {}),
    ('raise', "{% if true %}{{ raise_exception('boom') }}{% endif %}", {}),
    ('undefined-attribute', "{{ nothing.attr }}", {}),
]
MSG = [{'role': 'user', 'content': 'Hi'}]
for _n, _s, _v in S: c(_n, _s, dict(_v, messages=MSG))

# --- more cases, hf environment
c('for-nested-unpack', "{% for i, (a, b) in [(0, (1, 2))] %}{{ i }}{{ a }}{{ b }}{% endfor %}", {}, env='plain')
c('with', "{% with a = 1 %}{{ a }}{% endwith %}", {}, env='plain')
c('autoescape-block', "{% autoescape true %}{{ '<' }}{% endautoescape %}", {}, env='plain')
c('for-recursive', "{% for x in [[1, [2]]] recursive %}{{ x }}{{ loop(x[1:]) if x is iterable }}{% endfor %}", {}, env='plain')
c('set-filter-block', "{% set x | upper %}abc{% endset %}{{ x }}", {}, env='plain')
c('loop-changed', "{% for x in [1, 1, 2] %}{{ loop.changed(x) }}{% endfor %}", {}, env='plain')
c('groupby', "{% for g in xs | groupby('k') %}{{ g.grouper }}:{{ g.list | length }};{% endfor %}", {'xs': [{'k': 'a'}, {'k': 'b'}, {'k': 'a'}]}, env='plain')
c('cycler', "{% set c = cycler('a', 'b') %}{{ c.next() }}{{ c.next() }}{{ c.next() }}", {}, env='plain')
c('joiner', "{% set j = joiner(',') %}{{ j() }}a{{ j() }}b", {}, env='plain')
c('lipsum', "{{ lipsum(1) | length > 5 }}", {}, env='plain')
c('line-statements-comment-prefix-n/a', "{{ 'x' is sameas 'x' }}{{ 'a' ~ 'b' if true }}{{ [1, 2] | pprint | length > 0 }}", {}, env='plain')
c('trim-lstrip-basic', "  {% set a = 1 %}\n  {{ a }}\n\t{# note #}\nx\n  {%- if a %}\ny\n  {%+ endif %}\nz")
c('comment-trim', "a {#- gone -#} b\n{# c #}\nd")
c('raw', "{% raw %}{{ not }} {% parsed %}{% endraw %}|{%- raw -%} {{ x }} {%- endraw %}")
c('call-block', "{% macro wrap(t) %}<{{ t }}:{{ caller() }}>{% endmacro %}{% call wrap('a') %}body {{ 1 + 1 }}{% endcall %}")
c('call-block-args', "{% macro each(xs) %}{% for x in xs %}{{ caller(x, loop.index) }}{% endfor %}{% endmacro %}{% call(v, i) each(['a', 'b']) %}[{{ i }}={{ v }}]{% endcall %}")
c('filter-block', "{% filter upper %}hello {{ 'w' }}{% endfilter %}|{% filter trim | title %}  a b  {% endfilter %}")
c('namespace-accumulate', "{% set ns = namespace(n=0, s='') %}{% for m in messages %}{% set ns.n = ns.n + 1 %}{% set ns.s = ns.s ~ m.role %}{% endfor %}{{ ns.n }}{{ ns.s }}", {'messages': [{'role': 'a'}, {'role': 'b'}]})
c('nested-loops', "{% for a in [1, 2] %}{% for b in 'xy' %}{{ a }}{{ b }}{{ loop.index }}{{ loop.length }}{% endfor %}{{ loop.index }}{% endfor %}")
c('loop-cycle', "{% for x in range(5) %}{{ loop.cycle('a', 'b', 'c') }}{% endfor %}")
c('for-tuple-unpack', "{% for a, b in [(1, 2), (3, 4)] %}{{ a + b }}{% endfor %}{% for k, v in d | dictsort %}{{ k }}{{ v }}{% endfor %}", {'d': {'b': 2, 'a': 1}})
c('for-over-dict', "{% for k in d %}{{ k }}{% endfor %}{% for c in 'héy' %}{{ c }}.{% endfor %}", {'d': {'x': 1, 'y': 2}})
c('range-forms', "{{ range(3) | list }}{{ range(1, 4) | list }}{{ range(10, 0, -3) | list }}{{ range(0) | list }}")
c('if-elif-else', "{% for x in [1, 2, 3] %}{% if x == 1 %}one{% elif x == 2 %}two{% else %}many{% endif %}{% endfor %}")
c('truthiness', "{% for v in [0, 1, '', 'a', [], [0], {}, {'a': 1}, none, 0.0, 0.5, true, false] %}{{ 'T' if v else 'F' }}{% endfor %}")
c('str-of-values', "{{ [1.5, 2.0, 1e20, 1e16, 123456789.123, 0.0001, 1e-5, -0.0] }}{{ 1 / 3 }}{{ 2 / 2 }}{{ 2 ** -1 }}{{ 1.5e300 * 1e10 }}")
c('str-quotes', "{{ ['a\"b', \"c'd\", 'e\\'f\"g', 'tab\\there', 'nl\\nx', 'é\\u00e9'] }}{{ {'k\"': 'v'} }}")
c('string-escapes', "{{ 'a\\nb\\tc\\\\d\\'e\\\"f\\u00e9\\x41' }}")
c('int-division', "{{ 7 // 2 }}{{ -7 // 2 }}{{ 7 // -2 }}{{ 7.5 // 2 }}{{ -7 % 3 }}{{ 7 % -3 }}{{ 7.5 % 2 }}{{ -7.5 % 2 }}{{ 6 / 3 }}{{ 7 / 2 }}")
c('bool-arith', "{{ true + true }}{{ true * 3 }}{{ 1 == true }}{{ [true, 1] | unique | list }}")
c('comparison-chain', "{{ 1 < 2 < 3 }}{{ 1 < 3 < 2 }}{{ 3 > 2 > 1 }}{{ 1 == 1 != 2 }}{{ 1 < 2 <= 2 < 3 }}")
c('string-compare', "{{ 'a' < 'b' }}{{ 'B' < 'a' }}{{ 'abc' < 'abd' }}{{ [1, 2] < [1, 3] }}")
c('and-or-values', "{{ 0 or 'x' }}{{ '' or none or 'y' }}{{ 1 and 2 }}{{ 0 and 2 }}{{ none and 1 }}{{ not 0 }}{{ not not 'a' }}")
c('in-operator', "{{ 1 in [1, 2] }}{{ 'a' in {'a': 1} }}{{ 3 not in [1, 2] }}{{ 'ell' in 'hello' }}{{ 1 in 'abc' if false else 'skip' }}")
c('ternary', "{{ 'a' if x else 'b' }}{{ ('a' if x else 'b') ~ 'c' }}{{ 1 if false else 2 if false else 3 }}{{ 'only' if false }}|", {'x': 0})
c('concat-vs-plus', "{{ 1 ~ 2 }}{{ 'a' ~ 1 ~ none ~ true }}{{ 1 + 2 ~ 3 }}{{ 2 * 3 ~ 4 }}")
c('precedence', "{{ -2 ** 2 }}{{ 2 ** 3 ** 2 }}{{ 1 + 2 * 3 }}{{ (1 + 2) * 3 }}{{ -x | abs }}{{ not 1 == 2 }}{{ 1 + 1 | string }}{{ 2 * 3 | string }}", {'x': -3})
c('filter-args', "{{ [3, 1, 2] | sort(reverse=true) | join('-') }}{{ 'a b' | replace(' ', '_', 1) }}{{ 'x' | default(none) }}{{ items | join(', ', attribute='n') }}", {'items': [{'n': 1}, {'n': 2}]})
c('sort-forms', "{{ ['b', 'A', 'c'] | sort | join }}{{ ['b', 'A', 'c'] | sort(case_sensitive=true) | join }}{{ xs | sort(attribute='n') | map(attribute='n') | join }}{{ xs | sort(attribute='n', reverse=true) | map(attribute='n') | join }}", {'xs': [{'n': 2}, {'n': 3}, {'n': 1}]})
c('map-forms', "{{ ['a', 'b'] | map('upper') | join }}{{ [1, 2] | map('string') | list }}{{ xs | map(attribute='a.b') | list }}{{ xs | map(attribute='z', default='D') | list }}", {'xs': [{'a': {'b': 1}}, {'a': {'b': 2}}]})
c('select-forms', "{{ range(6) | select('odd') | list }}{{ range(6) | reject('odd') | list }}{{ range(6) | select('gt', 3) | list }}{{ range(6) | select('divisibleby', 2) | list }}{{ xs | selectattr('ok') | map(attribute='n') | list }}{{ xs | rejectattr('ok') | map(attribute='n') | list }}{{ xs | selectattr('n', 'gt', 1) | list | length }}", {'xs': [{'n': 1, 'ok': True}, {'n': 2, 'ok': False}, {'n': 3, 'ok': True}]})
c('first-last-empty', "{{ [] | first is undefined }}{{ [] | last is undefined }}{{ 'abc' | first }}{{ 'abc' | last }}{{ [1,2,3] | first }}")
c('sum-min-max', "{{ [1, 2.5] | sum }}{{ [] | sum }}{{ [3, 1] | min }}{{ [3, 1] | max }}{{ xs | sum(attribute='n') }}{{ [1, 2] | sum(start=10) }}", {'xs': [{'n': 1}, {'n': 2}]})
c('batch-slice', "{{ [1, 2, 3, 4, 5] | batch(2) | list }}{{ [1, 2, 3] | batch(2, 'x') | list }}")
c('string-filters', "{{ 'Hello World' | upper }}{{ 'hello world' | title }}{{ 'ab cd' | capitalize }}{{ '  x ' | trim }}|{{ 'xxaxx' | trim('x') }}{{ 'a\\nb' | indent(2, first=true) }}{{ 'abcdefghij' | truncate(6) }}{{ 'abc' | center(9) }}|{{ '<b>x</b>' | striptags }}{{ 'a b&c' | urlencode }}{{ 'x' | e }}{{ '<\"\\'&>' | e }}")
c('indent-forms', "{{ 'a\\n\\nb\\nc' | indent(2) }}|{{ 'a\\n\\nb' | indent(2, blank=true) }}|{{ 'a\\nb' | indent('--') }}")
c('truncate-forms', "{{ 'hello world foo' | truncate(11) }}|{{ 'hello world foo' | truncate(11, true) }}|{{ 'hello world foo' | truncate(11, false, '..') }}|{{ 'short' | truncate(20) }}")
c('numeric-filters', "{{ -3 | abs }}{{ 3.7 | round }}{{ 3.2 | round(method='ceil') }}{{ 3.7 | round(method='floor') }}{{ 2.5 | round }}{{ 3.5 | round }}{{ 'x' | int }}{{ 'x' | int(7) }}{{ '12abc' | int }}{{ '1.5' | float }}{{ 7 | float }}{{ 3.9 | int }}{{ 5 | string }}")
c('list-filters', "{{ [1, 2, 3] | length }}{{ {'a': 1} | length }}{{ 'ab' | list }}{{ [[1, 2], [3]] | sum(start=[]) }}{{ [1, 2, 3] | reverse | join }}{{ ['a', 'b'] | join }}{{ [1, 2] | join(', ') }}{{ [1, [2, 3]] | join('|') }}")
c('dict-filters', "{% for k, v in d | dictsort(by='value', reverse=true) %}{{ k }}{{ v }}{% endfor %}{% for k, v in d | items %}{{ k }}{{ v }}{% endfor %}{{ d | length }}{{ d | list }}", {'d': {'b': 2, 'a': 3, 'c': 1}})
c('attr-filter', "{{ d | attr('a') }}{{ d | attr('zz') is undefined }}", {'d': {'a': 5}})
c('default-forms', "{{ u | default('x') }}{{ u | d('y') }}{{ 0 | default('z') }}{{ 0 | default('z', true) }}{{ '' | default('e', boolean=true) }}{{ none | default('n') }}{{ d.missing | default('m') }}{{ d.a.b.c | default('deep') }}", {'d': {'a': {}}})
c('item-access', "{{ d['a'] }}{{ d.a }}{{ l[0] }}{{ l[-1] }}{{ l.0 }}{{ d['nope'] is defined }}{{ l[10] is defined }}{{ s[0] }}{{ s[-1] }}{{ d['a'] ~ d.b }}", {'d': {'a': 1, 'b': 2}, 'l': [10, 20, 30], 's': 'héy'})
c('dict-with-int-keys', "{{ {1: 'a'}[1] }}{% for k, v in {'a': 1}.items() %}{{ k }}{{ v }}{% endfor %}")
c('slices', "{{ l[1:] }}{{ l[:2] }}{{ l[::-1] }}{{ l[-2:] }}{{ l[1:-1] }}{{ l[::2] }}{{ l[10:] }}{{ l[:-10] }}{{ s[1:3] }}{{ s[::-1] }}{{ l[-1:-4:-1] }}", {'l': [1, 2, 3, 4, 5], 's': 'abcdef'})
c('str-methods', "{{ 'a-b-c'.split('-', 1) }}{{ 'a-b-c'.rsplit('-', 1) }}{{ ' x y '.split() }}{{ 'abc'.upper() }}{{ 'ABC'.lower() }}{{ 'abc'.title() }}{{ 'abc'.capitalize() }}{{ 'a,b'.replace(',', ';') }}{{ 'abcabc'.count('b') }}{{ 'abc'.find('z') }}{{ 'abc'.isdigit() }}{{ '123'.isdigit() }}{{ 'x'.join(['1', '2', '3']) }}{{ 'aXb'.lstrip('a') }}{{ 'ab'.rstrip('b') }}{{ '%s=%d' % ('k', 3) }}{{ '%s' % 'one' }}{{ '{}-{}'.format('a', 'b') }}{{ '{0}{0}{1}'.format('a', 'b') }}")
c('list-methods', "{{ [1, 2, 1].count(1) }}{{ [5, 6].index(6) }}")
c('dict-methods', "{{ d.get('a') }}{{ d.get('q', 'dflt') }}{{ d.keys() | list }}{{ d.values() | list }}{{ d.get('a', 1) + 1 }}", {'d': {'a': 1}})
c('test-forms', "{{ 3 is odd }}{{ 3 is not odd }}{{ 4 is divisibleby(2) }}{{ 'a' is in('abc') }}{{ 5 is gt 3 }}{{ 5 is ge(5) }}{{ 5 is lt 3 }}{{ 5 is le 5 }}{{ 5 is ne 4 }}{{ 5 is eq 5 }}{{ 5 is sameas 5 }}{{ 'abc' is lower }}{{ 'ABC' is upper }}{{ x is callable }}{{ range is callable }}{{ none is defined }}{{ 1.5 is number }}{{ true is number }}{{ true is integer }}{{ 'a' is sequence }}{{ {} is sequence }}{{ 5 is even }}{{ [1] is iterable }}{{ 1 is iterable }}{{ 'a' is string }}{{ none is string }}{{ 1 is not string }}", {'x': 1})
c('is-in-conditions', "{% if x is defined and x is not none and x > 1 %}ok{% else %}no{% endif %}{% if y is not defined or y is none %}Y{% endif %}", {'x': 2})
c('undefined-usage', "{{ u }}|{{ u.x if false else 'ok' }}|{{ u is none }}|{{ u | default('d') }}|{{ u | length }}|{{ u | list }}|{{ u | join(',') }}|{% for i in u %}{% endfor %}|{{ (u or 'f') }}|{{ u == none }}|{{ u == u }}")
c('macro-scope', "{% set outer = 'O' %}{% macro m(a) %}{{ outer }}{{ a }}{% set outer = 'I' %}{{ outer }}{% endmacro %}{{ m(1) }}{{ outer }}")
c('macro-kwargs-defaults', "{% macro m(a, b=a ~ 'b', c=2) %}{{ a }}{{ b }}{{ c }}{% endmacro %}{{ m('x') }}{{ m('x', c=3) }}{{ m(a='y') }}{{ m('x', 'B', 'C') }}")
c('macro-recursion', "{% macro fact(n) %}{% if n <= 1 %}1{% else %}{{ n * fact(n - 1)|int }}{% endif %}{% endmacro %}{{ fact(5) }}")
c('macro-output-whitespace', "{% macro m(x) -%}\n  [{{ x }}]\n{%- endmacro %}\n{{ m(1) }}\n{{ m(2) }}\n")
c('macro-as-value', "{% macro m() %}M{% endmacro %}{{ m is callable }}{{ m() ~ m() }}{% set f = m %}{{ f() }}")
c('set-forms', "{% set a, b = 1, 2 %}{{ a }}{{ b }}{% set l = [1, 2] %}{% set c, d = l %}{{ c }}{{ d }}{% set x = y = 1 if false else 3 %}")
c('set-in-loop-scope', "{% set x = 1 %}{% for i in [1] %}{% set x = 2 %}{{ x }}{% endfor %}{{ x }}{% for i in [1] %}{% set z = 5 %}{% endfor %}{{ z is defined }}")
c('loop-var-scope', "{% for i in [1, 2] %}{% endfor %}{{ i is defined }}{{ loop is defined }}")
c('loop-else-filter', "{% for x in [1, 2] if x > 5 %}a{% else %}none{% endfor %}{% for x in [1, 2, 3] if x != 2 %}{{ loop.index }}/{{ loop.length }}{% endfor %}")
c('loop-prev-next', "{% for x in [1, 2, 3] %}{{ loop.previtem is defined }}{{ loop.nextitem | default('-') }}{{ loop.revindex0 }}{% endfor %}")
c('break-continue-nested', "{% for a in [1, 2, 3] %}{% for b in [1, 2, 3] %}{% if b == 2 %}{% continue %}{% endif %}{% if a == 2 %}{% break %}{% endif %}{{ a }}{{ b }},{% endfor %}{% endfor %}")
c('do-statement', "{% set l = [1] %}{% do l.append(2) %}{{ l }}", {})
c('generation-tag', "a{% generation %}b{{ 1 }}{% endgeneration %}c")
c('dict-literal-nested', "{{ {'a': {'b': [1, {'c': none}]}} }}{{ {'a': 1}.a }}{{ [{'x': 1}][0].x }}")
c('tuple-literals', "{{ (1,) | length }}{{ (1, 2)[1] }}{{ () | length }}")
c('adjacent-strings', "{{ 'a' 'b' }}")
c('trailing-commas', "{{ [1, 2,] }}{{ {'a': 1,} }}{{ [1, 2,] | length }}")
c('number-literals', "{{ 1_000 if false else 1 }}{{ .5 if false else 1 }}{{ 1e3 }}{{ 0x10 if false else 2 }}{{ 3.0 }}{{ 3. }}")
c('whitespace-text-preservation', "a  \n\n  b\t\n{{ 'x' }}  \n  {{ 'y' }}\n\n")
c('crlf', "a\r\n{% if true %}\r\nb\r\n{% endif %}\r\nc")
c('block-then-text-same-line', "{% if true %}  x  {% endif %}  y\n{% if true %}\n  z\n{% endif %}")
c('trim-minus-both', "a  {%- if true -%}  b  {%- endif -%}  c")
c('plus-modifiers', "a\n  {%+ if true +%}\nb\n{%+ endif +%}\nc")
c('var-tag-dash', "x   {{- 1 -}}   y\n{{ 2 -}}\n z")
c('literal-braces', "{ {{ '{' }} } {{ '{{' }} {% if true %}{ {% endif %}")
c('tojson-forms', "{{ d | tojson }}|{{ d | tojson(indent=2) }}|{{ d | tojson(indent=1) }}|{{ 'é\\u2028\"\\\\<>&\\'' | tojson }}|{{ [1.0, 2.5, true, none] | tojson }}|{{ [] | tojson }}{{ {} | tojson(indent=2) }}{{ [[]] | tojson(indent=2) }}|{{ '\\x01\\x7f' | tojson }}|{{ d | tojson(sort_keys=true) }}", {'d': {'b': [1, {'z': 1, 'a': 2}], 'a': 'ü', 'c': {}}})
c('tojson-nonbmp', "{{ '😀 ok' | tojson }}")
c('error-raise', "a{{ raise_exception('custom: ' ~ 1) }}")
c('error-undefined-attr', "{{ a.b.c }}", {'a': {}})
c('error-none-attr', "{{ a.b }}", {'a': None})
c('error-bad-filter-input', "{{ 1 | upper | foo }}")
c('error-unknown-test', "{{ 1 is foo }}")
c('error-div-zero', "{{ 1 / 0 }}")
c('error-str-plus-int', "{{ 'a' + 1 }}")
c('error-int-compare-str', "{{ 1 < 'a' }}")
c('error-iterate-int', "{% for x in 5 %}{% endfor %}")
c('error-iterate-none', "{% for x in none %}{% endfor %}")
c('error-call-undefined', "{{ nope() }}")
c('error-call-nonfunction', "{{ x() }}", {'x': 1})
c('error-syntax-unclosed-tag', "{% if true %}a")
c('error-syntax-unexpected-end', "{% endif %}")
c('error-syntax-bad-expr', "{{ 1 + }}")
c('error-syntax-unknown-tag', "{% frobnicate %}")
c('error-syntax-unclosed-var', "{{ 1 ")
c('error-unpack-count', "{% set a, b = [1, 2, 3] %}")
c('error-set-attr-nonnamespace', "{% set d.x = 1 %}", {'d': {}})
c('error-index-type', "{{ [1][ 'a' ] }}")
c('error-subscript-none', "{{ a[0] }}", {'a': None})
c('error-sandbox-private', "{{ ''.__class__ }}")

# --- plain environment (jinja2's defaults: no trim_blocks, no lstrip_blocks, its tojson)
c('plain-whitespace', "a\n  {% if true %}\n    b\n  {% endif %}\nc\n{# x #}\nd", env='plain')
c('plain-minus', "a\n  {%- if true %}\n    b\n  {%- endif %}\nc", env='plain')
c('plain-tojson', "{{ d | tojson }}|{{ d | tojson(indent=2) }}|{{ 'é<>&\\'\"' | tojson }}|{{ '😀' | tojson }}|{{ [1.5, none, true] | tojson }}", {'d': {'b': 1, 'a': ['é']}}, env='plain')
c('plain-escape', "{{ '<a href=\"x\">&</a>' | e }}{{ '<b>' | safe }}{{ 'x' | forceescape }}", env='plain')
c('plain-no-extra-globals', "{{ raise_exception is defined }}{{ strftime_now is defined }}{{ range is defined }}{{ dict is defined }}{{ namespace is defined }}", env='plain')
c('plain-dict-global', "{{ dict(a=1, b=2) }}{{ dict(a=1).a }}", env='plain')

c('loop-depth', "{% for x in [1] %}{% for y in [1] %}{{ loop.depth }}{{ loop.depth0 }}{% endfor %}{{ loop.depth }}{% endfor %}")

# --- loader features (the plain environment has a loader: inc = 'INC[{{ x }}]', base = 'A{% block b %}base{% endblock %}Z', mac = macro m)
c('include', "[{% include 'inc' %}]", {'x': 1}, env='plain')
c('include-sees-loop-vars', "{% for x in [1, 2] %}{% include 'inc' %}{% endfor %}", env='plain')
c('include-ignore-missing', "[{% include 'nope' ignore missing %}]{% include 'inc' ignore missing with context %}", {'x': 3}, env='plain')
c('include-missing', "{% include 'nope' %}", env='plain')
c('include-expression', "{% include 'i' ~ 'nc' %}", {'x': 'v'}, env='plain')
c('extends-block', "{% extends 'base' %}{% block b %}child{% endblock %}", env='plain')
c('extends-super', "{% extends 'base' %}{% block b %}<{{ super() }}>{% endblock %}", env='plain')
c('extends-default-block', "{% extends 'base' %}", env='plain')
c('extends-top-level-text-ignored', "{% extends 'base' %}ignored{% set q = 'Q' %}{% block b %}{{ q }}{% endblock %}", env='plain')
c('block-alone', "{% block b %}x{{ 1 + 1 }}{% endblock b %}", env='plain')
c('import', "{% import 'mac' as m %}{{ m.m() }}", env='plain')
c('from-import', "{% from 'mac' import m %}{{ m() }}{% from 'mac' import m as n %}{{ n() }}", env='plain')

# --- not supported: jinja2 renders these, charm/jinja refuses with a TemplateError
U = [
]

# cases whose expected output depends on Python's value semantics (float repr, floor division and modulo signs, round-half-even): charm/jinja
# uses PHP's, and the replay does not compare these (README: Python semantics)
PYSEM = {
    'str': 'float repr, 1 / 3 style division',
    'str-of-values': 'float repr',
    'int-division': 'Python floor division and modulo signs',
    'numeric-filters': 'round() half-even, float repr',
    'tojson': 'float repr',
    'bool-arith': 'True is 1: unique() keeps both',
}
