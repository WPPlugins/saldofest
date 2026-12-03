<?php

namespace Saldofest\Vendor\horstoeko\zugferd\entities\extended\ram;

/**
 * Class representing ReferencedProductType
 *
 * XSD Type: ReferencedProductType
 */
class ReferencedProductType
{
    /**
     * @var \Saldofest\Vendor\horstoeko\zugferd\entities\extended\udt\IDType|null $iD
     */
    private $iD = null;
    /**
     * @var \Saldofest\Vendor\horstoeko\zugferd\entities\extended\udt\IDType[] $globalID
     */
    private $globalID = [];
    /**
     * @var \Saldofest\Vendor\horstoeko\zugferd\entities\extended\udt\IDType|null $sellerAssignedID
     */
    private $sellerAssignedID = null;
    /**
     * @var \Saldofest\Vendor\horstoeko\zugferd\entities\extended\udt\IDType|null $buyerAssignedID
     */
    private $buyerAssignedID = null;
    /**
     * @var \Saldofest\Vendor\horstoeko\zugferd\entities\extended\udt\IDType|null $industryAssignedID
     */
    private $industryAssignedID = null;
    /**
     * @var string|null $name
     */
    private $name = null;
    /**
     * @var string|null $description
     */
    private $description = null;
    /**
     * @var \Saldofest\Vendor\horstoeko\zugferd\entities\extended\udt\QuantityType|null $unitQuantity
     */
    private $unitQuantity = null;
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
     * @param  \Saldofest\Vendor\horstoeko\zugferd\entities\extended\udt\IDType|null $iD
     * @return self
     */
    public function setID(?\Saldofest\Vendor\horstoeko\zugferd\entities\extended\udt\IDType $iD = null)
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
     * Gets as sellerAssignedID
     *
     * @return \Saldofest\Vendor\horstoeko\zugferd\entities\extended\udt\IDType|null
     */
    public function getSellerAssignedID()
    {
        return $this->sellerAssignedID;
    }
    /**
     * Sets a new sellerAssignedID
     *
     * @param  \Saldofest\Vendor\horstoeko\zugferd\entities\extended\udt\IDType|null $sellerAssignedID
     * @return self
     */
    public function setSellerAssignedID(?\Saldofest\Vendor\horstoeko\zugferd\entities\extended\udt\IDType $sellerAssignedID = null)
    {
        $this->sellerAssignedID = $sellerAssignedID;
        return $this;
    }
    /**
     * Gets as buyerAssignedID
     *
     * @return \Saldofest\Vendor\horstoeko\zugferd\entities\extended\udt\IDType|null
     */
    public function getBuyerAssignedID()
    {
        return $this->buyerAssignedID;
    }
    /**
     * Sets a new buyerAssignedID
     *
     * @param  \Saldofest\Vendor\horstoeko\zugferd\entities\extended\udt\IDType|null $buyerAssignedID
     * @return self
     */
    public function setBuyerAssignedID(?\Saldofest\Vendor\horstoeko\zugferd\entities\extended\udt\IDType $buyerAssignedID = null)
    {
        $this->buyerAssignedID = $buyerAssignedID;
        return $this;
    }
    /**
     * Gets as industryAssignedID
     *
     * @return \Saldofest\Vendor\horstoeko\zugferd\entities\extended\udt\IDType|null
     */
    public function getIndustryAssignedID()
    {
        return $this->industryAssignedID;
    }
    /**
     * Sets a new industryAssignedID
     *
     * @param  \Saldofest\Vendor\horstoeko\zugferd\entities\extended\udt\IDType|null $industryAssignedID
     * @return self
     */
    public function setIndustryAssignedID(?\Saldofest\Vendor\horstoeko\zugferd\entities\extended\udt\IDType $industryAssignedID = null)
    {
        $this->industryAssignedID = $industryAssignedID;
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
     * Gets as unitQuantity
     *
     * @return \Saldofest\Vendor\horstoeko\zugferd\entities\extended\udt\QuantityType|null
     */
    public function getUnitQuantity()
    {
        return $this->unitQuantity;
    }
    /**
     * Sets a new unitQuantity
     *
     * @param  \Saldofest\Vendor\horstoeko\zugferd\entities\extended\udt\QuantityType|null $unitQuantity
     * @return self
     */
    public function setUnitQuantity(?\Saldofest\Vendor\horstoeko\zugferd\entities\extended\udt\QuantityType $unitQuantity = null)
    {
        $this->unitQuantity = $unitQuantity;
        return $this;
    }
}
