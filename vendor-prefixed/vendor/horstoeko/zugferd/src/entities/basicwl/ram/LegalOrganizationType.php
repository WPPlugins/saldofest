<?php

namespace Saldofest\Vendor\horstoeko\zugferd\entities\basicwl\ram;

/**
 * Class representing LegalOrganizationType
 *
 * XSD Type: LegalOrganizationType
 */
class LegalOrganizationType
{
    /**
     * @var \Saldofest\Vendor\horstoeko\zugferd\entities\basicwl\udt\IDType|null $iD
     */
    private $iD = null;
    /**
     * @var string|null $tradingBusinessName
     */
    private $tradingBusinessName = null;
    /**
     * Gets as iD
     *
     * @return \Saldofest\Vendor\horstoeko\zugferd\entities\basicwl\udt\IDType|null
     */
    public function getID()
    {
        return $this->iD;
    }
    /**
     * Sets a new iD
     *
     * @param  \Saldofest\Vendor\horstoeko\zugferd\entities\basicwl\udt\IDType|null $iD
     * @return self
     */
    public function setID(?\Saldofest\Vendor\horstoeko\zugferd\entities\basicwl\udt\IDType $iD = null)
    {
        $this->iD = $iD;
        return $this;
    }
    /**
     * Gets as tradingBusinessName
     *
     * @return string|null
     */
    public function getTradingBusinessName()
    {
        return $this->tradingBusinessName;
    }
    /**
     * Sets a new tradingBusinessName
     *
     * @param  string $tradingBusinessName
     * @return self
     */
    public function setTradingBusinessName($tradingBusinessName)
    {
        $this->tradingBusinessName = $tradingBusinessName;
        return $this;
    }
}
