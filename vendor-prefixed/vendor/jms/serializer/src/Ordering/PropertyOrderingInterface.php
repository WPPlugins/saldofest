<?php

declare (strict_types=1);
namespace Saldofest\Vendor\JMS\Serializer\Ordering;

use Saldofest\Vendor\JMS\Serializer\Metadata\PropertyMetadata;
interface PropertyOrderingInterface
{
    /**
     * @param PropertyMetadata[] $properties name => property
     *
     * @return PropertyMetadata[] name => property
     */
    public function order(array $properties): array;
}
