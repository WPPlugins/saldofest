<?php

declare (strict_types=1);
namespace Saldofest\Vendor\JMS\Serializer\Builder;

use Saldofest\Vendor\Doctrine\Common\Annotations\Reader;
use Saldofest\Vendor\JMS\Serializer\Exception\RuntimeException;
use Saldofest\Vendor\JMS\Serializer\Expression\CompilableExpressionEvaluatorInterface;
use Saldofest\Vendor\JMS\Serializer\Metadata\Driver\AnnotationOrAttributeDriver;
use Saldofest\Vendor\JMS\Serializer\Metadata\Driver\DefaultValuePropertyDriver;
use Saldofest\Vendor\JMS\Serializer\Metadata\Driver\EnumPropertiesDriver;
use Saldofest\Vendor\JMS\Serializer\Metadata\Driver\NullDriver;
use Saldofest\Vendor\JMS\Serializer\Metadata\Driver\TypedPropertiesDriver;
use Saldofest\Vendor\JMS\Serializer\Metadata\Driver\XmlDriver;
use Saldofest\Vendor\JMS\Serializer\Metadata\Driver\YamlDriver;
use Saldofest\Vendor\JMS\Serializer\Naming\PropertyNamingStrategyInterface;
use Saldofest\Vendor\JMS\Serializer\Type\Parser;
use Saldofest\Vendor\JMS\Serializer\Type\ParserInterface;
use Saldofest\Vendor\Metadata\Driver\DriverChain;
use Saldofest\Vendor\Metadata\Driver\DriverInterface;
use Saldofest\Vendor\Metadata\Driver\FileLocator;
use Saldofest\Vendor\Symfony\Component\Yaml\Yaml;
final class DefaultDriverFactory implements DriverFactoryInterface
{
    /**
     * @var ParserInterface
     */
    private $typeParser;
    /**
     * @var bool
     */
    private $enableEnumSupport = \false;
    /**
     * @var PropertyNamingStrategyInterface
     */
    private $propertyNamingStrategy;
    /**
     * @var CompilableExpressionEvaluatorInterface
     */
    private $expressionEvaluator;
    public function __construct(PropertyNamingStrategyInterface $propertyNamingStrategy, ?ParserInterface $typeParser = null, ?CompilableExpressionEvaluatorInterface $expressionEvaluator = null)
    {
        $this->typeParser = $typeParser ?: new Parser();
        $this->propertyNamingStrategy = $propertyNamingStrategy;
        $this->expressionEvaluator = $expressionEvaluator;
    }
    public function enableEnumSupport(bool $enableEnumSupport = \true): void
    {
        $this->enableEnumSupport = $enableEnumSupport;
    }
    public function createDriver(array $metadataDirs, ?Reader $annotationReader = null): DriverInterface
    {
        if (\PHP_VERSION_ID < 80000 && empty($metadataDirs) && !interface_exists(Reader::class)) {
            throw new RuntimeException(sprintf('To use "%s", either a list of metadata directories must be provided, the "doctrine/annotations" package installed, or use PHP 8.0 or later.', self::class));
        }
        /*
         * Build the sorted list of metadata drivers based on the environment. The final order should be:
         *
         * - YAML Driver
         * - XML Driver
         * - Annotations/Attributes Driver
         * - Null (Fallback) Driver
         */
        $metadataDrivers = [];
        if (\PHP_VERSION_ID >= 80000 || $annotationReader instanceof Reader) {
            $metadataDrivers[] = new AnnotationOrAttributeDriver($this->propertyNamingStrategy, $this->typeParser, $this->expressionEvaluator, $annotationReader);
        }
        if (!empty($metadataDirs)) {
            $fileLocator = new FileLocator($metadataDirs);
            array_unshift($metadataDrivers, new XmlDriver($fileLocator, $this->propertyNamingStrategy, $this->typeParser, $this->expressionEvaluator));
            if (class_exists(Yaml::class)) {
                array_unshift($metadataDrivers, new YamlDriver($fileLocator, $this->propertyNamingStrategy, $this->typeParser, $this->expressionEvaluator));
            }
        }
        $driver = new DriverChain($metadataDrivers);
        $driver->addDriver(new NullDriver($this->propertyNamingStrategy));
        if ($this->enableEnumSupport) {
            $driver = new EnumPropertiesDriver($driver);
        }
        $driver = new TypedPropertiesDriver($driver, $this->typeParser);
        if (\PHP_VERSION_ID >= 80000) {
            $driver = new DefaultValuePropertyDriver($driver);
        }
        return $driver;
    }
}
