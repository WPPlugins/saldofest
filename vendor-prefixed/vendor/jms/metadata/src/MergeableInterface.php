<?php

declare (strict_types=1);
namespace Saldofest\Vendor\Metadata;

interface MergeableInterface
{
    public function merge(MergeableInterface $object): void;
}
