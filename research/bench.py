# research/venv/bin/python research/bench.py : the same two renders as bench/bench.php, with jinja2 (compiled once)
import json, time, datetime, os, sys, jinja2
from jinja2.sandbox import ImmutableSandboxedEnvironment
import jinja2.ext
here = os.path.dirname(os.path.abspath(__file__))
env = ImmutableSandboxedEnvironment(trim_blocks=True, lstrip_blocks=True, extensions=[jinja2.ext.loopcontrols, jinja2.ext.do])
env.filters['tojson'] = lambda x, indent=None: json.dumps(x, ensure_ascii=False, indent=indent)
env.globals['raise_exception'] = lambda m: (_ for _ in ()).throw(jinja2.exceptions.TemplateError(m))
chat = env.from_string(open(os.path.join(here, '../tests/data/templates/qwen2_5.jinja')).read())
loop = env.from_string(open(os.path.join(here, '../bench/loop.jinja')).read())
messages = [{'role': 'system', 'content': 'You are a helpful assistant.'}]
for i in range(9):
    messages.append({'role': 'user', 'content': f'Question {i}: what is the weather in Oslo today, and should I bring an umbrella?'})
    messages.append({'role': 'assistant', 'content': '', 'tool_calls': [{'function': {'name': 'get_weather', 'arguments': {'city': 'Oslo', 'day': i}}}]})
    messages.append({'role': 'tool', 'content': '{"temp": 4, "rain": true}'})
messages.append({'role': 'user', 'content': 'Thanks!'})
tools = [{'type': 'function', 'function': {'name': f'tool_{n}', 'description': f'Does thing {n}', 'parameters': {'type': 'object', 'properties': {'city': {'type': 'string'}, 'day': {'type': 'integer'}}, 'required': ['city']}}} for n in range(1, 6)]
rows = [{'n': i, 'name': f'row{i}', 'tags': ['a', 'b', f't{i}']} for i in range(1, 501)]
if os.environ.get('DUMP'):
    open(os.environ['DUMP'] + '.chat', 'w').write(chat.render(messages=messages, tools=tools, add_generation_prompt=True))
    open(os.environ['DUMP'] + '.loop', 'w').write(loop.render(rows=rows))
    sys.exit()
def bench(name, f):
    f(); n = 0; t = time.perf_counter()
    while time.perf_counter() - t < 2: f(); n += 1
    print(f'{name:<34} {n / (time.perf_counter() - t):9.1f} renders/s')
print('Python', sys.version.split()[0], 'jinja2', jinja2.__version__)
print('output bytes:', len(chat.render(messages=messages, tools=tools, add_generation_prompt=True)))
bench('chat (20+ messages, 5 tools)', lambda: chat.render(messages=messages, tools=tools, add_generation_prompt=True))
bench('loop-heavy (500 rows)', lambda: loop.render(rows=rows))
bench('compile chat template', lambda: ImmutableSandboxedEnvironment(trim_blocks=True, lstrip_blocks=True).from_string(open(os.path.join(here, '../tests/data/templates/qwen2_5.jinja')).read()))
