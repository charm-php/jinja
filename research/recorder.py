"""pytest plugin: records every Template render made by jinja2's own test suite.

Used by record.py (python -m pytest -p recorder ...). Everything the replay needs is written to RECORDS:
the environment options, the templates the loader handed out, the source, the context, and the outcome.
"""
import json, math, sys, traceback
import jinja2
from jinja2 import Environment, Template, Undefined, environment as _envmod
from jinja2.sandbox import SandboxedEnvironment
from markupsafe import Markup

RECORDS = []
CURRENT = {"nodeid": None}
SKIPPED = {}

class Unportable(Exception):
    pass

def ser(v, depth=0):
    if depth > 30:
        raise Unportable("too deep")
    if v is None or isinstance(v, (bool, int)) and not isinstance(v, Markup):
        return v
    if isinstance(v, float):
        if math.isnan(v) or math.isinf(v):
            return {"$float": repr(v)}
        return v
    if isinstance(v, Markup):
        return {"$markup": str(v)}
    if isinstance(v, str):
        try:
            v.encode("utf-8")
        except UnicodeEncodeError:
            raise Unportable("string with lone surrogates")
        return v
    if isinstance(v, list):
        return [ser(x, depth + 1) for x in v]
    if isinstance(v, tuple) and type(v) is tuple:
        return {"$tuple": [ser(x, depth + 1) for x in v]}
    if isinstance(v, (set, frozenset)):
        return {"$set": [ser(x, depth + 1) for x in v]}
    if isinstance(v, range):
        return {"$range": [v.start, v.stop, v.step]}
    if isinstance(v, dict):
        if all(isinstance(k, str) for k in v):
            return {k: ser(x, depth + 1) for k, x in v.items()}
        return {"$dict": [[ser(k, depth + 1), ser(x, depth + 1)] for k, x in v.items()]}
    if isinstance(v, Undefined):
        raise Unportable("Undefined value in context")
    if callable(v):
        raise Unportable("callable in context: " + type(v).__name__)
    cd = type(v).__dict__
    if hasattr(v, "__dict__") and type(v).__module__ != "builtins" and not any(
            callable(x) and not (k.startswith("__") and k.endswith("__")) for k, x in cd.items()) and not any(
            k in cd for k in ("__str__", "__repr__", "__html__", "__int__", "__float__", "__getitem__", "__iter__", "__len__", "__call__", "__eq__", "__bool__")):
        return {"$object": {k: ser(x, depth + 1) for k, x in vars(v).items()}}
    raise Unportable("Python object: " + type(v).__module__ + "." + type(v).__qualname__)

_DEFAULT = Environment()
_OPTS = ["block_start_string", "block_end_string", "variable_start_string", "variable_end_string",
         "comment_start_string", "comment_end_string", "line_statement_prefix", "line_comment_prefix",
         "trim_blocks", "lstrip_blocks", "newline_sequence", "keep_trailing_newline", "optimized"]

def env_info(env, reasons):
    o = {}
    for k in _OPTS:
        if getattr(env, k) != getattr(_DEFAULT, k):
            o[k] = getattr(env, k)
    if env.autoescape:
        if callable(env.autoescape):
            fn = env.autoescape
            if getattr(fn, "__name__", "") == "select_autoescape" or "select_autoescape" in repr(fn):
                reasons.append("select_autoescape callable")
            else:
                reasons.append("callable autoescape")
            o["autoescape"] = "callable"
        else:
            o["autoescape"] = True
    if env.undefined is not Undefined:
        o["undefined"] = env.undefined.__name__
    if env.finalize is not None:
        reasons.append("finalize callable")
        o["finalize"] = "callable"
    if getattr(env, "intercepted_binops", None) or getattr(env, "intercepted_unops", None):
        reasons.append("intercepted operators (Python hook)")
    if env.is_async:
        reasons.append("async")
    exts = [e for e in env.extensions]
    for e in exts:
        if not e.startswith("jinja2.ext.") or e.endswith("DebugExtension"):
            reasons.append("Python extension " + e)
    if exts:
        o["extensions"] = exts
    if env.policies != _DEFAULT.policies:
        reasons.append("changed policies (Python configuration)")
    if isinstance(env, SandboxedEnvironment):
        o["sandbox"] = type(env).__name__
    cls = type(env)
    if cls.__module__ != "jinja2.environment" and not isinstance(env, SandboxedEnvironment):
        reasons.append("Environment subclass " + cls.__qualname__)
    for kind in ("filters", "tests", "globals"):
        cur, base = getattr(env, kind), getattr(_DEFAULT, kind)
        extra = {n: f for n, f in cur.items() if n not in base or base[n] is not f}
        if extra:
            if kind == "globals":
                g = {}
                for n, f in extra.items():
                    if n == "range" or (n in ("gettext", "_", "ngettext", "pgettext", "npgettext") and any("InternationalizationExtension" in e for e in env.extensions)):
                        continue
                    try:
                        g[n] = ser(f)
                    except Unportable as e:
                        reasons.append("custom global %s: %s" % (n, e))
                if g:
                    o["globals"] = g
            else:
                reasons.append("custom %s: %s" % (kind, ", ".join(sorted(extra))))
    return o

def exc_info(e):
    kind = type(e).__name__
    d = {"class": kind, "message": str(e)}
    if isinstance(e, jinja2.TemplateSyntaxError):
        d["message"] = e.message or ""
        d["lineno"] = e.lineno
    return d

def _base_record(env):
    reasons = []
    rec = {"test": CURRENT["nodeid"], "env": env_info(env, reasons), "templates": {}, "unportable": reasons}
    return rec

def _finish(rec, tmpl_env):
    loaded = getattr(tmpl_env, "_rec_loaded", {})
    for n, s in loaded.items():
        rec["templates"][n] = s
    if getattr(tmpl_env, "_rec_loaded_err", None):
        rec["unportable"].append("loader: " + tmpl_env._rec_loaded_err)
    RECORDS.append(rec)

_orig_from_string = Environment.from_string
_orig_render = Template.render
_orig_load = Environment._load_template
_orig_generate = Template.generate

def from_string(self, source, globals=None, template_class=None):
    try:
        t = _orig_from_string(self, source, globals, template_class)
    except Exception as e:
        if isinstance(e, jinja2.TemplateError):
            rec = _base_record(self)
            rec.update(source=source if isinstance(source, str) else None, phase="compile", context={}, error=exc_info(e))
            if not isinstance(source, str):
                rec["unportable"].append("source is a Python AST")
            _finish(rec, self)
        raise
    t._rec_source = source
    t._rec_name = None
    return t

def _load(self, name, globals):
    if not hasattr(self, "_rec_loaded"):
        self._rec_loaded = {}
    try:
        _src = self.loader.get_source(self, name)[0] if self.loader else None
        if _src is not None:
            self._rec_loaded[name] = _src
    except Exception:
        pass
    t = _orig_load(self, name, globals)
    t._rec_name = name
    t._rec_source = self._rec_loaded.get(name)
    return t

def render(self, *args, **kwargs):
    env = self.environment
    rec = _base_record(env)
    src = getattr(self, "_rec_source", None)
    name = getattr(self, "_rec_name", None)
    if src is None or not isinstance(src, str):
        rec["unportable"].append("source not recorded (loaded without text)")
    rec.update(source=src if isinstance(src, str) else None, name=name, phase="render")
    try:
        ctx = dict(*args, **kwargs)
        try:
            rec["context"] = {k: ser(v) for k, v in ctx.items()}
        except Unportable as e:
            rec["context"] = {}
            rec["unportable"].append(str(e))
    except Exception as e:
        rec["context"] = {}
        rec["unportable"].append("context: " + str(e))
    # template globals
    gl = {n: v for n, v in self.globals.items() if n not in _DEFAULT.globals and (n not in env.globals or env.globals[n] is not v)}
    if gl:
        try:
            rec["template_globals"] = {k: ser(v) for k, v in gl.items()}
        except Unportable as e:
            rec["unportable"].append("template global: " + str(e))
    try:
        out = _orig_render(self, *args, **kwargs)
        rec["output"] = str(out)
        try:
            rec["output"].encode("utf-8")
        except UnicodeEncodeError:
            rec["unportable"].append("output with lone surrogates"); rec["output"] = ""
    except Exception as e:
        rec["error"] = exc_info(e)
        _finish(rec, env)
        raise
    _finish(rec, env)
    return out

def generate(self, *args, **kwargs):
    SKIPPED["generate/stream (Python generator API)"] = SKIPPED.get("generate/stream (Python generator API)", 0) + 1
    return _orig_generate(self, *args, **kwargs)

Environment.from_string = from_string
Environment._load_template = _load
Template.render = render
Template.generate = generate

def pytest_runtest_setup(item):
    CURRENT["nodeid"] = item.nodeid

def pytest_sessionfinish(session, exitstatus):
    import os
    out = os.environ.get("RECORD_OUT", "/tmp/records.json")
    with open(out, "w") as f:
        json.dump({"records": RECORDS, "skipped": SKIPPED}, f, ensure_ascii=True)
