<?php

namespace Saldofest\Vendor\horstoeko\zugferd\entities\basicwl\ram;

/**
 * Class representing DebtorFinancialAccountType
 *
 * XSD Type: DebtorFinancialAccountType
 */
class DebtorFinancialAccountType
{
    /**
     * @var \Saldofest\Vendor\horstoeko\zugferd\entities\basicwl\udt\IDType|null $iBANID
     */
    private $iBANID = null;
    /**
     * Gets as iBANID
     *
     * @return \Saldofest\Vendor\horstoeko\zugferd\entities\basicwl\udt\IDType|null
     */
    public function getIBANID()
    {
        return $this->iBANID;
    }
    /**
     * Sets a new iBANID
     *
     * @param  \Saldofest\Vendor\horstoeko\zugferd\entities\basicwl\udt\IDType $iBANID
     * @return self
     */
    public function setIBANID(\Saldofest\Vendor\horstoeko\zugferd\entities\basicwl\udt\IDType $iBANID)
    {
        $this->iBANID = $iBANID;
        return $this;
    }
}
