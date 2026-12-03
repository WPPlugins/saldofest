<?php

declare (strict_types=1);
namespace Saldofest\Vendor\JMS\Serializer\Exclusion;

use Saldofest\Vendor\JMS\Serializer\Context;
use Saldofest\Vendor\JMS\Serializer\Metadata\ClassMetadata;
use Saldofest\Vendor\JMS\Serializer\Metadata\PropertyMetadata;
final class VersionExclusionStrategy implements ExclusionStrategyInterface
{
    /**
     * @var string
     */
    private $version;
    public function __construct(string $version)
    {
        $this->version = $version;
    }
    public function shouldSkipClass(ClassMetadata $metadata, Context $navigatorContext): bool
    {
        return \false;
    }
    public function shouldSkipProperty(PropertyMetadata $property, Context $navigatorContext): bool
    {
        if (null !== ($version = $property->sinceVersion) && version_compare($this->version, $version, '<')) {
            return \true;
        }
        return null !== ($version = $property->untilVersion) && version_compare($this->version, $version, '>');
    }
}
