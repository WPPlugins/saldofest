<?php

declare (strict_types=1);
namespace Saldofest\Vendor\JMS\Serializer\Handler;

use Saldofest\Vendor\JMS\Serializer\GraphNavigatorInterface;
use Saldofest\Vendor\JMS\Serializer\Metadata\StaticPropertyMetadata;
use Saldofest\Vendor\JMS\Serializer\SerializationContext;
use Saldofest\Vendor\JMS\Serializer\Type\Type;
use Saldofest\Vendor\JMS\Serializer\Visitor\SerializationVisitorInterface;
/**
 * @author Asmir Mustafic <goetas@gmail.com>
 *
 * @phpstan-import-type TypeArray from Type
 */
final class StdClassHandler implements SubscribingHandlerInterface
{
    /**
     * {@inheritdoc}
     */
    public static function getSubscribingMethods()
    {
        $methods = [];
        $formats = ['json', 'xml'];
        foreach ($formats as $format) {
            $methods[] = ['direction' => GraphNavigatorInterface::DIRECTION_SERIALIZATION, 'type' => \stdClass::class, 'format' => $format, 'method' => 'serializeStdClass'];
        }
        return $methods;
    }
    /**
     * @param TypeArray $type
     *
     * @return mixed
     */
    public function serializeStdClass(SerializationVisitorInterface $visitor, \stdClass $stdClass, array $type, SerializationContext $context)
    {
        $classMetadata = $context->getMetadataFactory()->getMetadataForClass('stdClass');
        $visitor->startVisitingObject($classMetadata, $stdClass, ['name' => 'stdClass']);
        foreach ((array) $stdClass as $name => $value) {
            $metadata = new StaticPropertyMetadata('stdClass', $name, $value);
            $visitor->visitProperty($metadata, $value);
        }
        return $visitor->endVisitingObject($classMetadata, $stdClass, ['name' => 'stdClass']);
    }
}
