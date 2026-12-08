<?php
namespace Charm\Jinja;

/**
 * An error of a template: a syntax error, raise_exception(), an undefined value used, a type error.
 * getMessage() is the bare message (raise_exception()'s text is exactly what the template gave it);
 * getTemplateLine() is the 1-based line of the template where it happened, when known.
 */
final class TemplateError extends \RuntimeException
{
    public ?int $templateLine = null;

    public function getTemplateLine(): ?int
    {
        return $this->templateLine;
    }
}
