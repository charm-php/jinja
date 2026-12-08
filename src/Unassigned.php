<?php
namespace Charm\Jinja;

/** @internal what a generated template's local holds before it is assigned (so that a read falls back to the outer scope or the context) */
enum Unassigned
{
    case U;
}
