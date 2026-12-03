<?php

declare (strict_types=1);
namespace Saldofest\Vendor\JMS\Serializer\ContextFactory;

use Saldofest\Vendor\JMS\Serializer\SerializationContext;
/**
 * Default Serialization Context Factory.
 */
final class DefaultSerializationContextFactory implements SerializationContextFactoryInterface
{
    public function createSerializationContext(): SerializationContext
    {
        return new SerializationContext();
    }
}
