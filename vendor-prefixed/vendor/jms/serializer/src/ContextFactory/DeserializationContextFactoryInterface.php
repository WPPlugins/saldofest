<?php

declare (strict_types=1);
namespace Saldofest\Vendor\JMS\Serializer\ContextFactory;

use Saldofest\Vendor\JMS\Serializer\DeserializationContext;
/**
 * Deserialization Context Factory Interface.
 */
interface DeserializationContextFactoryInterface
{
    public function createDeserializationContext(): DeserializationContext;
}
