<?php

namespace Saldofest\Vendor\horstoeko\zugferd\entities\extended\ram;

/**
 * Class representing TradePartyType
 *
 * XSD Type: TradePartyType
 */
class TradePartyType
{
    /**
     * @var \Saldofest\Vendor\horstoeko\zugferd\entities\extended\udt\IDType[] $iD
     */
    private $iD = [];
    /**
     * @var \Saldofest\Vendor\horstoeko\zugferd\entities\extended\udt\IDType[] $globalID
     */
    private $globalID = [];
    /**
     * @var string|null $name
     */
    private $name = null;
    /**
     * @var string|null $roleCode
     */
    private $roleCode = null;
    /**
     * @var string|null $description
     */
    private $description = null;
    /**
     * @var \Saldofest\Vendor\horstoeko\zugferd\entities\extended\ram\LegalOrganizationType|null $specifiedLegalOrganization
     */
    private $specifiedLegalOrganization = null;
    /**
     * @var \Saldofest\Vendor\horstoeko\zugferd\entities\extended\ram\TradeContactType[] $definedTradeContact
     */
    private $definedTradeContact = [];
    /**
     * @var \Saldofest\Vendor\horstoeko\zugferd\entities\extended\ram\TradeAddressType|null $postalTradeAddress
     */
    private $postalTradeAddress = null;
    /**
     * @var \Saldofest\Vendor\horstoeko\zugferd\entities\extended\ram\UniversalCommunicationType|null $uRIUniversalCommunication
     */
    private $uRIUniversalCommunication = null;
    /**
     * @var \Saldofest\Vendor\horstoeko\zugferd\entities\extended\ram\TaxRegistrationType[] $specifiedTaxRegistration
     */
    private $specifiedTaxRegistration = [];
    /**
     * Adds as iD
     *
     * @return self
     * @param  \Saldofest\Vendor\horstoeko\zugferd\entities\extended\udt\IDType $iD
     */
    public function addToID(\Saldofest\Vendor\horstoeko\zugferd\entities\extended\udt\IDType $iD)
    {
        $this->iD[] = $iD;
        return $this;
    }
    /**
     * isset iD
     *
     * @param  int|string $index
     * @return bool
     */
    public function issetID($index)
    {
        return isset($this->iD[$index]);
    }
    /**
     * unset iD
     *
     * @param  int|string $index
     * @return void
     */
    public function unsetID($index)
    {
        unset($this->iD[$index]);
    }
    /**
     * Gets as iD
     *
     * @return \Saldofest\Vendor\horstoeko\zugferd\entities\extended\udt\IDType[]
     */
    public function getID()
    {
        return $this->iD;
    }
    /**
     * Sets a new iD
     *
     * @param  \Saldofest\Vendor\horstoeko\zugferd\entities\extended\udt\IDType[]|null $iD
     * @return self
     */
    public function setID(?array $iD = null)
    {
        $this->iD = $iD;
        return $this;
    }
    /**
     * Adds as globalID
     *
     * @return self
     * @param  \Saldofest\Vendor\horstoeko\zugferd\entities\extended\udt\IDType $globalID
     */
    public function addToGlobalID(\Saldofest\Vendor\horstoeko\zugferd\entities\extended\udt\IDType $globalID)
    {
        $this->globalID[] = $globalID;
        return $this;
    }
    /**
     * isset globalID
     *
     * @param  int|string $index
     * @return bool
     */
    public function issetGlobalID($index)
    {
        return isset($this->globalID[$index]);
    }
    /**
     * unset globalID
     *
     * @param  int|string $index
     * @return void
     */
    public function unsetGlobalID($index)
    {
        unset($this->globalID[$index]);
    }
    /**
     * Gets as globalID
     *
     * @return \Saldofest\Vendor\horstoeko\zugferd\entities\extended\udt\IDType[]
     */
    public function getGlobalID()
    {
        return $this->globalID;
    }
    /**
     * Sets a new globalID
     *
     * @param  \Saldofest\Vendor\horstoeko\zugferd\entities\extended\udt\IDType[]|null $globalID
     * @return self
     */
    public function setGlobalID(?array $globalID = null)
    {
        $this->globalID = $globalID;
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
    /**
     * Gets as roleCode
     *
     * @return string|null
     */
    public function getRoleCode()
    {
        return $this->roleCode;
    }
    /**
     * Sets a new roleCode
     *
     * @param  string $roleCode
     * @return self
     */
    public function setRoleCode($roleCode)
    {
        $this->roleCode = $roleCode;
        return $this;
    }
    /**
     * Gets as description
     *
     * @return string|null
     */
    public function getDescription()
    {
        return $this->description;
    }
    /**
     * Sets a new description
     *
     * @param  string $description
     * @return self
     */
    public function setDescription($description)
    {
        $this->description = $description;
        return $this;
    }
    /**
     * Gets as specifiedLegalOrganization
     *
     * @return \Saldofest\Vendor\horstoeko\zugferd\entities\extended\ram\LegalOrganizationType|null
     */
    public function getSpecifiedLegalOrganization()
    {
        return $this->specifiedLegalOrganization;
    }
    /**
     * Sets a new specifiedLegalOrganization
     *
     * @param  \Saldofest\Vendor\horstoeko\zugferd\entities\extended\ram\LegalOrganizationType|null $specifiedLegalOrganization
     * @return self
     */
    public function setSpecifiedLegalOrganization(?\Saldofest\Vendor\horstoeko\zugferd\entities\extended\ram\LegalOrganizationType $specifiedLegalOrganization = null)
    {
        $this->specifiedLegalOrganization = $specifiedLegalOrganization;
        return $this;
    }
    /**
     * Adds as definedTradeContact
     *
     * @return self
     * @param  \Saldofest\Vendor\horstoeko\zugferd\entities\extended\ram\TradeContactType $definedTradeContact
     */
    public function addToDefinedTradeContact(\Saldofest\Vendor\horstoeko\zugferd\entities\extended\ram\TradeContactType $definedTradeContact)
    {
        $this->definedTradeContact[] = $definedTradeContact;
        return $this;
    }
    /**
     * isset definedTradeContact
     *
     * @param  int|string $index
     * @return bool
     */
    public function issetDefinedTradeContact($index)
    {
        return isset($this->definedTradeContact[$index]);
    }
    /**
     * unset definedTradeContact
     *
     * @param  int|string $index
     * @return void
     */
    public function unsetDefinedTradeContact($index)
    {
        unset($this->definedTradeContact[$index]);
    }
    /**
     * Gets as definedTradeContact
     *
     * @return \Saldofest\Vendor\horstoeko\zugferd\entities\extended\ram\TradeContactType[]
     */
    public function getDefinedTradeContact()
    {
        return $this->definedTradeContact;
    }
    /**
     * Sets a new definedTradeContact
     *
     * @param  \Saldofest\Vendor\horstoeko\zugferd\entities\extended\ram\TradeContactType[]|null $definedTradeContact
     * @return self
     */
    public function setDefinedTradeContact(?array $definedTradeContact = null)
    {
        $this->definedTradeContact = $definedTradeContact;
        return $this;
    }
    /**
     * Gets as postalTradeAddress
     *
     * @return \Saldofest\Vendor\horstoeko\zugferd\entities\extended\ram\TradeAddressType|null
     */
    public function getPostalTradeAddress()
    {
        return $this->postalTradeAddress;
    }
    /**
     * Sets a new postalTradeAddress
     *
     * @param  \Saldofest\Vendor\horstoeko\zugferd\entities\extended\ram\TradeAddressType|null $postalTradeAddress
     * @return self
     */
    public function setPostalTradeAddress(?\Saldofest\Vendor\horstoeko\zugferd\entities\extended\ram\TradeAddressType $postalTradeAddress = null)
    {
        $this->postalTradeAddress = $postalTradeAddress;
        return $this;
    }
    /**
     * Gets as uRIUniversalCommunication
     *
     * @return \Saldofest\Vendor\horstoeko\zugferd\entities\extended\ram\UniversalCommunicationType|null
     */
    public function getURIUniversalCommunication()
    {
        return $this->uRIUniversalCommunication;
    }
    /**
     * Sets a new uRIUniversalCommunication
     *
     * @param  \Saldofest\Vendor\horstoeko\zugferd\entities\extended\ram\UniversalCommunicationType|null $uRIUniversalCommunication
     * @return self
     */
    public function setURIUniversalCommunication(?\Saldofest\Vendor\horstoeko\zugferd\entities\extended\ram\UniversalCommunicationType $uRIUniversalCommunication = null)
    {
        $this->uRIUniversalCommunication = $uRIUniversalCommunication;
        return $this;
    }
    /**
     * Adds as specifiedTaxRegistration
     *
     * @return self
     * @param  \Saldofest\Vendor\horstoeko\zugferd\entities\extended\ram\TaxRegistrationType $specifiedTaxRegistration
     */
    public function addToSpecifiedTaxRegistration(\Saldofest\Vendor\horstoeko\zugferd\entities\extended\ram\TaxRegistrationType $specifiedTaxRegistration)
    {
        $this->specifiedTaxRegistration[] = $specifiedTaxRegistration;
        return $this;
    }
    /**
     * isset specifiedTaxRegistration
     *
     * @param  int|string $index
     * @return bool
     */
    public function issetSpecifiedTaxRegistration($index)
    {
        return isset($this->specifiedTaxRegistration[$index]);
    }
    /**
     * unset specifiedTaxRegistration
     *
     * @param  int|string $index
     * @return void
     */
    public function unsetSpecifiedTaxRegistration($index)
    {
        unset($this->specifiedTaxRegistration[$index]);
    }
    /**
     * Gets as specifiedTaxRegistration
     *
     * @return \Saldofest\Vendor\horstoeko\zugferd\entities\extended\ram\TaxRegistrationType[]
     */
    public function getSpecifiedTaxRegistration()
    {
        return $this->specifiedTaxRegistration;
    }
    /**
     * Sets a new specifiedTaxRegistration
     *
     * @param  \Saldofest\Vendor\horstoeko\zugferd\entities\extended\ram\TaxRegistrationType[]|null $specifiedTaxRegistration
     * @return self
     */
    public function setSpecifiedTaxRegistration(?array $specifiedTaxRegistration = null)
    {
        $this->specifiedTaxRegistration = $specifiedTaxRegistration;
        return $this;
    }
}
