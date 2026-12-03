<?php

declare (strict_types=1);
namespace Saldofest\Vendor\JMS\Serializer\Builder;

use Saldofest\Vendor\Doctrine\Common\Annotations\Reader;
use Saldofest\Vendor\Metadata\Driver\DriverInterface;
interface DriverFactoryInterface
{
    public function createDriver(array $metadataDirs, ?Reader $annotationReader = null): DriverInterface;
}
