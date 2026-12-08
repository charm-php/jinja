<?php
namespace Charm\Jinja;

/**
 * Text that is safe to put in HTML as it is: autoescape does not escape it. `{{ x | safe }}` and `{{ x | e }}` give one; so does a macro's
 * output when autoescape is on. Pass one in the context for markup the template must not escape.
 */
final class Markup implements \Stringable
{
    public function __construct(public readonly string $text) {}

    public function __toString(): string
    {
        return $this->text;
    }

    /** the HTML-escaped form of any value (a Markup is returned as it is) */
    public static function escape(mixed $v): self
    {
        return $v instanceof self ? $v : new self(strtr(Runtime::str($v), ['&' => '&amp;', '<' => '&lt;', '>' => '&gt;', "'" => '&#39;', '"' => '&#34;']));
    }
}
