<?php

declare (strict_types=1);
namespace Saldofest\Vendor\Metadata\Driver;

use Saldofest\Vendor\Metadata\ClassMetadata;
interface DriverInterface
{
    public function loadMetadataForClass(\ReflectionClass $class): ?ClassMetadata;
}
