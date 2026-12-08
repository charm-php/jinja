"""Records every template render of jinja2 3.1.6's own test suite into tests/data/jinja2-suite.json.

    python3 -m venv venv && venv/bin/pip install jinja2==3.1.6 pytest
    venv/bin/python record.py            # needs research/src/jinja2-3.1.6 (pip download jinja2==3.1.6 --no-binary :all:)

Python-only by nature and therefore not recorded: test_async*, test_nativetypes (native Python values), test_idtracking,
test_compile, test_debug, test_bytecode_cache, test_nodes, test_pickle, test_loader (Python loader classes), and
Template.generate/stream (generators); anything else that cannot be expressed in JSON is recorded as "unportable" with the reason.
"""
import json, os, subprocess, sys, re, collections
here = os.path.dirname(os.path.abspath(__file__))
src = os.path.join(here, "src", "jinja2-3.1.6")
tmp = os.path.join(here, "records.tmp.json")
skip_files = {"test_async", "test_async_filters", "test_nativetypes", "test_idtracking", "test_compile", "test_debug",
              "test_bytecode_cache", "test_nodes", "test_pickle", "test_loader"}
files = sorted(f for f in os.listdir(os.path.join(src, "tests")) if f.startswith("test_") and f[:-3] not in skip_files)
env = dict(os.environ, RECORD_OUT=tmp, PYTHONPATH=here)
r = subprocess.run([sys.executable, "-m", "pytest", "-p", "recorder", "-q", "-x", "--no-header", "-p", "no:cacheprovider"]
                   + ["tests/" + f for f in files] + ["--continue-on-collection-errors"], cwd=src, env=env, capture_output=True, text=True)
tail = r.stdout.strip().splitlines()[-3:]
print("\n".join(tail))
data = json.load(open(tmp)); os.unlink(tmp)
groups = collections.OrderedDict()
seen = set()
for rec in data["records"]:
    m = re.match(r"tests/(test_\w+)\.py::(.*)", rec.pop("test") or "")
    if not m: continue
    key = json.dumps(rec, sort_keys=True)
    f, t = m.group(1), m.group(2)
    if (f, t, key) in seen: continue
    seen.add((f, t, key))
    groups.setdefault(f, collections.OrderedDict()).setdefault(t, []).append(rec)
out = {"jinja2": "3.1.6", "skipped_files": sorted(skip_files), "skipped_apis": data["skipped"], "files": groups}
dest = os.path.join(here, "..", "tests", "data", "jinja2-suite.json")
json.dump(out, open(dest, "w"), ensure_ascii=True, indent=0, sort_keys=False)
n = sum(len(c) for g in groups.values() for c in g.values())
print({f: sum(len(c) for c in g.values()) for f, g in groups.items()}, n)
