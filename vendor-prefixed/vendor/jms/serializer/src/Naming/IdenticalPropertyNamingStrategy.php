<?php

declare (strict_types=1);
namespace Saldofest\Vendor\JMS\Serializer\Naming;

use Saldofest\Vendor\JMS\Serializer\Metadata\PropertyMetadata;
final class IdenticalPropertyNamingStrategy implements PropertyNamingStrategyInterface
{
    public function translateName(PropertyMetadata $property): string
    {
        return $property->name;
    }
}
