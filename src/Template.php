<?php
namespace Charm\Jinja;

/** A compiled template. Create one with Environment::fromString() or Environment::load(). */
final class Template
{
    /** @internal */
    public function __construct(
        private readonly Environment $env,
        private readonly \Closure $body,
        /** @var array<string, \Closure> */
        private readonly array $blocks,
    ) {}

    /**
     * Render the template.
     * @param array<string, mixed> $context variables: scalars, null, lists, associative arrays (dicts), objects (their public properties)
     * @throws TemplateError
     */
    public function render(array $context = []): string
    {
        $r = new Runtime($this->env);
        $r->start($context);
        foreach ($this->blocks as $name => $block) $r->blocks[$name][] = $block;
        return $this->run($r);
    }

    /** @internal */
    public function blocks(): array
    {
        return $this->blocks;
    }

    /** @internal renders in a runtime: a template that extends another renders the parent, where it places the blocks of this one */
    public function run(Runtime $r): string
    {
        $out = ($this->body)($r);
        if ($r->parent === null) return $out;
        $parent = $r->parent;
        $r->parent = null;
        $head = $r->head;
        $r->head = '';
        return $head . $parent->run($r);
    }

    /** @internal what {% import %} gives: the macros and variables the template sets at its top level; $context: those it sees (import ... with context) */
    public function module(?array $context = null): JDict
    {
        $r = new Runtime($this->env);
        $r->start($context ?? []);
        foreach ($this->blocks as $name => $block) $r->blocks[$name][] = $block;
        $before = $r->c;
        $this->run($r);
        return new JDict(array_filter(array_diff_key($r->c, $before), fn($k) => !str_starts_with((string)$k, '_'), ARRAY_FILTER_USE_KEY));
    }
}
