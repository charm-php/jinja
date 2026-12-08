# Changelog

## [0.2.0] - 2026-12-08
- jinja2's own test suite (3.1.6) is recorded (`research/record.py`) and replayed: 599 of 670 portable renders pass, 36 differ by design (Python's value semantics:
  documented in the README), 35 are `{% trans %}`. The Skein chat-template corpus (57 templates x 11 conversations, 627 renderings) matches transformers.
- Sandbox: unsafe attributes (`__class__`, mutators) as jinja2's, `str.format` through the sandbox, bounded `range()`, PHP-specific tests.
- Autoescape (option, `{% autoescape %}`, `Markup`), `Undefined` / `StrictUndefined` / `ChainableUndefined` / `DebugUndefined`, custom delimiters, line
  statements and comments, `keep_trailing_newline`, `newline_sequence`; `{% with %}`, `for ... recursive`, `loop.changed`, scoped and required blocks, `self`,
  `include`/`import` context options, nested for targets, set-block filters, macro `varargs`/`kwargs`, namespace assignment targets, `*`/`**` in calls;
  the filters `groupby slice wordwrap urlize xmlattr filesizeformat random pprint` and the options of `sort unique min max sum dictsort urlencode int`;
  `cycler`, `joiner`, `lipsum`.
- Policy: PHP's values (numbers and their printing, tuples as lists); lists and dicts are never mutated from a template.
- Exception subclasses of `TemplateError`. A unknown filter or test is a compile error unless it is in a branch that may not run.

## [0.1.0]
- First release: a Jinja engine extracted from Skein's chat templates, compiled to closures, with a jinja2-verified corpus; `Environment`, `Template`,
  `TemplateError` (with line numbers), loaders, `extends`/`block`/`include`/`import`, `call`/`filter`/`raw`, a parsed-template cache (filesystem or PSR-16).
