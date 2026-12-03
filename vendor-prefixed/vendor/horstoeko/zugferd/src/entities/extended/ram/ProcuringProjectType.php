<?php

namespace Saldofest\Vendor\horstoeko\zugferd\entities\extended\ram;

/**
 * Class representing ProcuringProjectType
 *
 * XSD Type: ProcuringProjectType
 */
class ProcuringProjectType
{
    /**
     * @var \Saldofest\Vendor\horstoeko\zugferd\entities\extended\udt\IDType|null $iD
     */
    private $iD = null;
    /**
     * @var string|null $name
     */
    private $name = null;
    /**
     * Gets as iD
     *
     * @return \Saldofest\Vendor\horstoeko\zugferd\entities\extended\udt\IDType|null
     */
    public function getID()
    {
        return $this->iD;
    }
    /**
     * Sets a new iD
     *
     * @param  \Saldofest\Vendor\horstoeko\zugferd\entities\extended\udt\IDType $iD
     * @return self
     */
    public function setID(\Saldofest\Vendor\horstoeko\zugferd\entities\extended\udt\IDType $iD)
    {
        $this->iD = $iD;
        return $this;
    }
    /**
     * Gets as name
     *
     * @return string|null
     */
    public function getName()
    {
        return $this->name;
    }
    /**
     * Sets a new name
     *
     * @param  string $name
     * @return self
     */
    public function setName($name)
    {
        $this->name = $name;
        return $this;
    }
}
