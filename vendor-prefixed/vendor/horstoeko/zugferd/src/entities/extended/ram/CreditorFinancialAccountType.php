<?php

namespace Saldofest\Vendor\horstoeko\zugferd\entities\extended\ram;

/**
 * Class representing CreditorFinancialAccountType
 *
 * XSD Type: CreditorFinancialAccountType
 */
class CreditorFinancialAccountType
{
    /**
     * @var \Saldofest\Vendor\horstoeko\zugferd\entities\extended\udt\IDType|null $iBANID
     */
    private $iBANID = null;
    /**
     * @var string|null $accountName
     */
    private $accountName = null;
    /**
     * @var \Saldofest\Vendor\horstoeko\zugferd\entities\extended\udt\IDType|null $proprietaryID
     */
    private $proprietaryID = null;
    /**
     * Gets as iBANID
     *
     * @return \Saldofest\Vendor\horstoeko\zugferd\entities\extended\udt\IDType|null
     */
    public function getIBANID()
    {
        return $this->iBANID;
    }
    /**
     * Sets a new iBANID
     *
     * @param  \Saldofest\Vendor\horstoeko\zugferd\entities\extended\udt\IDType|null $iBANID
     * @return self
     */
    public function setIBANID(?\Saldofest\Vendor\horstoeko\zugferd\entities\extended\udt\IDType $iBANID = null)
    {
        $this->iBANID = $iBANID;
        return $this;
    }
    /**
     * Gets as accountName
     *
     * @return string|null
     */
    public function getAccountName()
    {
        return $this->accountName;
    }
    /**
     * Sets a new accountName
     *
     * @param  string $accountName
     * @return self
     */
    public function setAccountName($accountName)
    {
        $this->accountName = $accountName;
        return $this;
    }
    /**
     * Gets as proprietaryID
     *
     * @return \Saldofest\Vendor\horstoeko\zugferd\entities\extended\udt\IDType|null
     */
    public function getProprietaryID()
    {
        return $this->proprietaryID;
    }
    /**
     * Sets a new proprietaryID
     *
     * @param  \Saldofest\Vendor\horstoeko\zugferd\entities\extended\udt\IDType|null $proprietaryID
     * @return self
     */
    public function setProprietaryID(?\Saldofest\Vendor\horstoeko\zugferd\entities\extended\udt\IDType $proprietaryID = null)
    {
        $this->proprietaryID = $proprietaryID;
        return $this;
    }
}
