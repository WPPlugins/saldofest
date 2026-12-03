<?php

declare (strict_types=1);
namespace Saldofest\Vendor\JMS\Serializer\Construction;

use Saldofest\Vendor\JMS\Serializer\DeserializationContext;
use Saldofest\Vendor\JMS\Serializer\Metadata\ClassMetadata;
use Saldofest\Vendor\JMS\Serializer\Type\Type;
use Saldofest\Vendor\JMS\Serializer\Visitor\DeserializationVisitorInterface;
/**
 * Implementations of this interface construct new objects during deserialization.
 *
 * @author Johannes M. Schmitt <schmittjoh@gmail.com>
 *
 * @phpstan-import-type TypeArray from Type
 */
interface ObjectConstructorInterface
{
    /**
     * Constructs a new object.
     *
     * Implementations could for example create a new object calling "new", use
     * "unserialize" techniques, reflection, or other means.
     *
     * @param mixed $data
     * @param TypeArray $type
     */
    public function construct(DeserializationVisitorInterface $visitor, ClassMetadata $metadata, $data, array $type, DeserializationContext $context): ?object;
}
