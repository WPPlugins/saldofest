<?php

declare (strict_types=1);
namespace Saldofest\Vendor\JMS\Serializer\ContextFactory;

use Saldofest\Vendor\JMS\Serializer\SerializationContext;
/**
 * Serialization Context Factory Interface.
 */
interface SerializationContextFactoryInterface
{
    public function createSerializationContext(): SerializationContext;
}
