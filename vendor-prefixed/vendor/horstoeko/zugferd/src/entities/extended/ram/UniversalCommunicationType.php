<?php

namespace Saldofest\Vendor\horstoeko\zugferd\entities\extended\ram;

/**
 * Class representing UniversalCommunicationType
 *
 * XSD Type: UniversalCommunicationType
 */
class UniversalCommunicationType
{
    /**
     * @var \Saldofest\Vendor\horstoeko\zugferd\entities\extended\udt\IDType|null $uRIID
     */
    private $uRIID = null;
    /**
     * @var string|null $completeNumber
     */
    private $completeNumber = null;
    /**
     * Gets as uRIID
     *
     * @return \Saldofest\Vendor\horstoeko\zugferd\entities\extended\udt\IDType|null
     */
    public function getURIID()
    {
        return $this->uRIID;
    }
    /**
     * Sets a new uRIID
     *
     * @param  \Saldofest\Vendor\horstoeko\zugferd\entities\extended\udt\IDType|null $uRIID
     * @return self
     */
    public function setURIID(?\Saldofest\Vendor\horstoeko\zugferd\entities\extended\udt\IDType $uRIID = null)
    {
        $this->uRIID = $uRIID;
        return $this;
    }
    /**
     * Gets as completeNumber
     *
     * @return string|null
     */
    public function getCompleteNumber()
    {
        return $this->completeNumber;
    }
    /**
     * Sets a new completeNumber
     *
     * @param  string $completeNumber
     * @return self
     */
    public function setCompleteNumber($completeNumber)
    {
        $this->completeNumber = $completeNumber;
        return $this;
    }
}
