"""Builds tests/data/corpus.json: what jinja2 renders for each case. Run: research/venv/bin/python research/make_corpus.py

Environments: "hf" is how transformers builds its chat template environment (ImmutableSandboxedEnvironment, trim_blocks, lstrip_blocks,
loopcontrols, do, its tojson, raise_exception, strftime_now, the generation tag); "plain" is jinja2's default Environment.
Each case: name, env, template, vars, and the expected output, or an error (jinja2 raised), or unsupported=true (jinja2 renders it,
charm/jinja is expected to refuse it with a TemplateError)."""
import json, os, datetime
import jinja2
from jinja2 import nodes
from jinja2.ext import Extension
from jinja2.sandbox import ImmutableSandboxedEnvironment

here = os.path.dirname(os.path.abspath(__file__))
data = os.path.join(here, '..', 'tests', 'data')

class Fixed(datetime.datetime):
    @classmethod
    def now(cls, tz=None): return cls(2026, 12, 5, 12, 0, 0)

class Generation(Extension):
    tags = {'generation'}
    def parse(self, parser):
        lineno = next(parser.stream).lineno
        body = parser.parse_statements(['name:endgeneration'], drop_needle=True)
        return nodes.CallBlock(self.call_method('_g', []), [], [], body).set_lineno(lineno)
    def _g(self, caller): return caller()

def raise_exception(m): raise jinja2.exceptions.TemplateError(m)
def tojson(x, ensure_ascii=False, indent=None, separators=None, sort_keys=False):
    return json.dumps(x, ensure_ascii=ensure_ascii, indent=indent, separators=separators, sort_keys=sort_keys)

def make(kind):
    if kind == 'hf':
        e = ImmutableSandboxedEnvironment(trim_blocks=True, lstrip_blocks=True, extensions=[jinja2.ext.loopcontrols, jinja2.ext.do, Generation])
        e.filters['tojson'] = tojson
        e.globals['raise_exception'] = raise_exception
        e.globals['strftime_now'] = lambda f: Fixed.now().strftime(f)
        return e
    return jinja2.Environment(loader=jinja2.DictLoader({'inc': 'INC[{{ x }}]', 'base': 'A{% block b %}base{% endblock %}Z', 'mac': '{% macro m() %}M{% endmacro %}'}))

ENVS = {k: make(k) for k in ('hf', 'plain')}

def run(env, src, vars):
    try: return {'output': ENVS[env].from_string(src).render(**vars)}
    except Exception as e: return {'error': f'{type(e).__name__}: {e}'[:200]}

# (name, env, template, vars)
C = []
def c(name, template, vars=None, env='hf'): C.append((name, env, template, vars or {}))

exec(open(os.path.join(here, 'cases.py')).read())

out = {'cases': [], 'templates': {}, 'unsupported': []}
for name, env, src, vars in C:
    out['cases'].append({'name': name, 'env': env, 'template': src, 'vars': vars, **run(env, src, vars), **({'pysem': PYSEM[name]} if name in PYSEM else {})})
for name, env, src, vars in U:
    r = run(env, src, vars)
    assert 'output' in r, (name, r)
    out['unsupported'].append({'name': name, 'env': env, 'template': src, 'vars': vars, **r})

convs = json.load(open(os.path.join(data, 'conversations.json')))
tdir = os.path.join(data, 'templates')
for f in sorted(os.listdir(tdir)):
    if not f.endswith('.jinja'): continue
    src = open(os.path.join(tdir, f)).read()
    res = {}
    for cv in convs:
        kw = dict(cv.get('kwargs', {}), bos_token='<s>', eos_token='</s>')
        res[cv['id']] = run('hf', src, dict(kw, messages=cv['messages'], tools=cv.get('tools'), documents=None, add_generation_prompt=cv.get('add_generation_prompt', True)))
    out['templates'][f] = res
json.dump(out, open(os.path.join(data, 'corpus.json'), 'w'), indent=1, ensure_ascii=False)
print(len(out['cases']), 'cases,', sum('error' in x for x in out['cases']), 'errors;', len(out['unsupported']), 'unsupported;', sum(len(v) for v in out['templates'].values()), 'template renderings')
