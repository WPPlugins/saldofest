<?php

declare (strict_types=1);
namespace Saldofest\Vendor\JMS\Serializer\Exclusion;

use Saldofest\Vendor\JMS\Serializer\Context;
use Saldofest\Vendor\JMS\Serializer\Metadata\ClassMetadata;
use Saldofest\Vendor\JMS\Serializer\Metadata\PropertyMetadata;
/**
 * Interface for exclusion strategies.
 *
 * @author Johannes M. Schmitt <schmittjoh@gmail.com>
 */
interface ExclusionStrategyInterface
{
    /**
     * Whether the class should be skipped.
     */
    public function shouldSkipClass(ClassMetadata $metadata, Context $context): bool;
    /**
     * Whether the property should be skipped.
     */
    public function shouldSkipProperty(PropertyMetadata $property, Context $context): bool;
}
