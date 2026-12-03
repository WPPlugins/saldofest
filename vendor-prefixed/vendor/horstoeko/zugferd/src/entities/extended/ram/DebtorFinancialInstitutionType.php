<?php

namespace Saldofest\Vendor\horstoeko\zugferd\entities\extended\ram;

/**
 * Class representing DebtorFinancialInstitutionType
 *
 * XSD Type: DebtorFinancialInstitutionType
 */
class DebtorFinancialInstitutionType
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
     * @param  \Saldofest\Vendor\horstoeko\zugferd\entities\extended\udt\IDType|null $bICID
     * @return self
     */
    public function setBICID(?\Saldofest\Vendor\horstoeko\zugferd\entities\extended\udt\IDType $bICID = null)
    {
        $this->bICID = $bICID;
        return $this;
    }
}
