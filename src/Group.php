<?php
namespace Charm\Jinja;

/** @internal what groupby gives for each group: (grouper, list), unpacked in a for or read as .grouper and .list */
final class Group
{
    public function __construct(public readonly mixed $grouper, public readonly array $list) {}
}
