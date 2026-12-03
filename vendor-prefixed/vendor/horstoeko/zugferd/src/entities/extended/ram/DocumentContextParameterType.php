<?php

namespace Saldofest\Vendor\horstoeko\zugferd\entities\extended\ram;

/**
 * Class representing DocumentContextParameterType
 *
 * XSD Type: DocumentContextParameterType
 */
class DocumentContextParameterType
{
    /**
     * @var \Saldofest\Vendor\horstoeko\zugferd\entities\extended\udt\IDType|null $iD
     */
    private $iD = null;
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
}
