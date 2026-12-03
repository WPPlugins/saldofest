<?php

declare (strict_types=1);
namespace Saldofest\Vendor\JMS\Serializer\Construction;

use Saldofest\Vendor\Doctrine\Instantiator\Instantiator;
use Saldofest\Vendor\JMS\Serializer\DeserializationContext;
use Saldofest\Vendor\JMS\Serializer\Metadata\ClassMetadata;
use Saldofest\Vendor\JMS\Serializer\Visitor\DeserializationVisitorInterface;
final class UnserializeObjectConstructor implements ObjectConstructorInterface
{
    /** @var Instantiator */
    private $instantiator;
    /**
     * {@inheritdoc}
     */
    public function construct(DeserializationVisitorInterface $visitor, ClassMetadata $metadata, $data, array $type, DeserializationContext $context): ?object
    {
        return $this->getInstantiator()->instantiate($metadata->name);
    }
    private function getInstantiator(): Instantiator
    {
        if (null === $this->instantiator) {
            $this->instantiator = new Instantiator();
        }
        return $this->instantiator;
    }
}
