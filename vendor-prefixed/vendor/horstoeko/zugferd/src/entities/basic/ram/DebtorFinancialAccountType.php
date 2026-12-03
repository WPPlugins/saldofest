<?php

namespace Saldofest\Vendor\horstoeko\zugferd\entities\basic\ram;

/**
 * Class representing DebtorFinancialAccountType
 *
 * XSD Type: DebtorFinancialAccountType
 */
class DebtorFinancialAccountType
{
    /**
     * @var \Saldofest\Vendor\horstoeko\zugferd\entities\basic\udt\IDType|null $iBANID
     */
    private $iBANID = null;
    /**
     * Gets as iBANID
     *
     * @return \Saldofest\Vendor\horstoeko\zugferd\entities\basic\udt\IDType|null
     */
    public function getIBANID()
    {
        return $this->iBANID;
    }
    /**
     * Sets a new iBANID
     *
     * @param  \Saldofest\Vendor\horstoeko\zugferd\entities\basic\udt\IDType $iBANID
     * @return self
     */
    public function setIBANID(\Saldofest\Vendor\horstoeko\zugferd\entities\basic\udt\IDType $iBANID)
    {
        $this->iBANID = $iBANID;
        return $this;
    }
}
