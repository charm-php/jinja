<?php
namespace Charm\Jinja;

/** Where {% extends %}, {% include %} and {% import %} find other templates. */
interface Loader
{
    /** the source of the named template, or null if there is none */
    public function source(string $name): ?string;
}
