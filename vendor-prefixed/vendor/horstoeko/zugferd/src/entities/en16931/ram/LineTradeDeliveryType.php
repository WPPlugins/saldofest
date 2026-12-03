<?php

namespace Saldofest\Vendor\horstoeko\zugferd\entities\en16931\ram;

/**
 * Class representing LineTradeDeliveryType
 *
 * XSD Type: LineTradeDeliveryType
 */
class LineTradeDeliveryType
{
    /**
     * @var \Saldofest\Vendor\horstoeko\zugferd\entities\en16931\udt\QuantityType|null $billedQuantity
     */
    private $billedQuantity = null;
    /**
     * Gets as billedQuantity
     *
     * @return \Saldofest\Vendor\horstoeko\zugferd\entities\en16931\udt\QuantityType|null
     */
    public function getBilledQuantity()
    {
        return $this->billedQuantity;
    }
    /**
     * Sets a new billedQuantity
     *
     * @param  \Saldofest\Vendor\horstoeko\zugferd\entities\en16931\udt\QuantityType $billedQuantity
     * @return self
     */
    public function setBilledQuantity(\Saldofest\Vendor\horstoeko\zugferd\entities\en16931\udt\QuantityType $billedQuantity)
    {
        $this->billedQuantity = $billedQuantity;
        return $this;
    }
}
