<?php

namespace Saldofest\Vendor\horstoeko\zugferd\entities\basic\ram;

/**
 * Class representing UniversalCommunicationType
 *
 * XSD Type: UniversalCommunicationType
 */
class UniversalCommunicationType
{
    /**
     * @var \Saldofest\Vendor\horstoeko\zugferd\entities\basic\udt\IDType|null $uRIID
     */
    private $uRIID = null;
    /**
     * Gets as uRIID
     *
     * @return \Saldofest\Vendor\horstoeko\zugferd\entities\basic\udt\IDType|null
     */
    public function getURIID()
    {
        return $this->uRIID;
    }
    /**
     * Sets a new uRIID
     *
     * @param  \Saldofest\Vendor\horstoeko\zugferd\entities\basic\udt\IDType $uRIID
     * @return self
     */
    public function setURIID(\Saldofest\Vendor\horstoeko\zugferd\entities\basic\udt\IDType $uRIID)
    {
        $this->uRIID = $uRIID;
        return $this;
    }
}
