<?php

namespace Orm\Attribute;

use Attribute;

#[Attribute(Attribute::TARGET_PROPERTY)]
class Id
{
    public function __construct(public ?bool $autoIncrement = null)
    {
    }
}
