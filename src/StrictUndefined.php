<?php
namespace Charm\Jinja;

/** Any use of the value except `is defined`, `is undefined` and `default` raises an UndefinedError. */
class StrictUndefined extends Undefined
{
    public function print(): string { $this->check(); return ''; }
    public function check(): void { throw new UndefinedError($this->message()); }
}
