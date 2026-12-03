<?php

declare (strict_types=1);
namespace Saldofest\Vendor\JMS\Serializer\Accessor;

use Saldofest\Vendor\JMS\Serializer\DeserializationContext;
use Saldofest\Vendor\JMS\Serializer\Metadata\PropertyMetadata;
use Saldofest\Vendor\JMS\Serializer\SerializationContext;
/**
 * @author Asmir Mustafic <goetas@gmail.com>
 */
interface AccessorStrategyInterface
{
    /**
     * @return mixed
     */
    public function getValue(object $object, PropertyMetadata $metadata, SerializationContext $context);
    /**
     * @param mixed $value
     */
    public function setValue(object $object, $value, PropertyMetadata $metadata, DeserializationContext $context): void;
}
