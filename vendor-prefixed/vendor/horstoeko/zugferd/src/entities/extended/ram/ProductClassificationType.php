<?php

namespace Saldofest\Vendor\horstoeko\zugferd\entities\extended\ram;

/**
 * Class representing ProductClassificationType
 *
 * XSD Type: ProductClassificationType
 */
class ProductClassificationType
{
    /**
     * @var \Saldofest\Vendor\horstoeko\zugferd\entities\extended\udt\CodeType|null $classCode
     */
    private $classCode = null;
    /**
     * @var string|null $className
     */
    private $className = null;
    /**
     * Gets as classCode
     *
     * @return \Saldofest\Vendor\horstoeko\zugferd\entities\extended\udt\CodeType|null
     */
    public function getClassCode()
    {
        return $this->classCode;
    }
    /**
     * Sets a new classCode
     *
     * @param  \Saldofest\Vendor\horstoeko\zugferd\entities\extended\udt\CodeType|null $classCode
     * @return self
     */
    public function setClassCode(?\Saldofest\Vendor\horstoeko\zugferd\entities\extended\udt\CodeType $classCode = null)
    {
        $this->classCode = $classCode;
        return $this;
    }
    /**
     * Gets as className
     *
     * @return string|null
     */
    public function getClassName()
    {
        return $this->className;
    }
    /**
     * Sets a new className
     *
     * @param  string $className
     * @return self
     */
    public function setClassName($className)
    {
        $this->className = $className;
        return $this;
    }
}
