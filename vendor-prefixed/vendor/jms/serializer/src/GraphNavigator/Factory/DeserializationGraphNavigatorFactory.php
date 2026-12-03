<?php

declare (strict_types=1);
namespace Saldofest\Vendor\JMS\Serializer\GraphNavigator\Factory;

use Saldofest\Vendor\JMS\Serializer\Accessor\AccessorStrategyInterface;
use Saldofest\Vendor\JMS\Serializer\Construction\ObjectConstructorInterface;
use Saldofest\Vendor\JMS\Serializer\EventDispatcher\EventDispatcherInterface;
use Saldofest\Vendor\JMS\Serializer\Expression\ExpressionEvaluatorInterface;
use Saldofest\Vendor\JMS\Serializer\GraphNavigator\DeserializationGraphNavigator;
use Saldofest\Vendor\JMS\Serializer\GraphNavigatorInterface;
use Saldofest\Vendor\JMS\Serializer\Handler\HandlerRegistryInterface;
use Saldofest\Vendor\Metadata\MetadataFactoryInterface;
final class DeserializationGraphNavigatorFactory implements GraphNavigatorFactoryInterface
{
    /**
     * @var MetadataFactoryInterface
     */
    private $metadataFactory;
    /**
     * @var HandlerRegistryInterface
     */
    private $handlerRegistry;
    /**
     * @var ObjectConstructorInterface
     */
    private $objectConstructor;
    /**
     * @var AccessorStrategyInterface
     */
    private $accessor;
    /**
     * @var EventDispatcherInterface
     */
    private $dispatcher;
    /**
     * @var ExpressionEvaluatorInterface
     */
    private $expressionEvaluator;
    public function __construct(MetadataFactoryInterface $metadataFactory, HandlerRegistryInterface $handlerRegistry, ObjectConstructorInterface $objectConstructor, AccessorStrategyInterface $accessor, ?EventDispatcherInterface $dispatcher = null, ?ExpressionEvaluatorInterface $expressionEvaluator = null)
    {
        $this->metadataFactory = $metadataFactory;
        $this->handlerRegistry = $handlerRegistry;
        $this->objectConstructor = $objectConstructor;
        $this->accessor = $accessor;
        $this->dispatcher = $dispatcher;
        $this->expressionEvaluator = $expressionEvaluator;
    }
    public function getGraphNavigator(): GraphNavigatorInterface
    {
        return new DeserializationGraphNavigator($this->metadataFactory, $this->handlerRegistry, $this->objectConstructor, $this->accessor, $this->dispatcher, $this->expressionEvaluator);
    }
}
