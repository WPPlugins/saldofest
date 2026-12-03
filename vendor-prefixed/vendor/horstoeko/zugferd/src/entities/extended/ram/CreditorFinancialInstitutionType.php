<?php

namespace Saldofest\Vendor\horstoeko\zugferd\entities\extended\ram;

/**
 * Class representing CreditorFinancialInstitutionType
 *
 * XSD Type: CreditorFinancialInstitutionType
 */
class CreditorFinancialInstitutionType
{
    /**
     * @var \Saldofest\Vendor\horstoeko\zugferd\entities\extended\udt\IDType|null $bICID
     */
    private $bICID = null;
    /**
     * Gets as bICID
     *
     * @return \Saldofest\Vendor\horstoeko\zugferd\entities\extended\udt\IDType|null
     */
    public function getBICID()
    {
        return $this->bICID;
    }
    /**
     * Sets a new bICID
     *
     * @param  \Saldofest\Vendor\horstoeko\zugferd\entities\extended\udt\IDType $bICID
     * @return self
     */
    public function setBICID(\Saldofest\Vendor\horstoeko\zugferd\entities\extended\udt\IDType $bICID)
    {
        $this->bICID = $bICID;
        return $this;
    }
}
