<?php

namespace Saldofest\Vendor\horstoeko\zugferd\entities\extended\ram;

/**
 * Class representing TradeDeliveryTermsType
 *
 * XSD Type: TradeDeliveryTermsType
 */
class TradeDeliveryTermsType
{
    /**
     * @var string|null $deliveryTypeCode
     */
    private $deliveryTypeCode = null;
    /**
     * @var \Saldofest\Vendor\horstoeko\zugferd\entities\extended\ram\TradeLocationType|null $relevantTradeLocation
     */
    private $relevantTradeLocation = null;
    /**
     * Gets as deliveryTypeCode
     *
     * @return string|null
     */
    public function getDeliveryTypeCode()
    {
        return $this->deliveryTypeCode;
    }
    /**
     * Sets a new deliveryTypeCode
     *
     * @param  string $deliveryTypeCode
     * @return self
     */
    public function setDeliveryTypeCode($deliveryTypeCode)
    {
        $this->deliveryTypeCode = $deliveryTypeCode;
        return $this;
    }
    /**
     * Gets as relevantTradeLocation
     *
     * @return \Saldofest\Vendor\horstoeko\zugferd\entities\extended\ram\TradeLocationType|null
     */
    public function getRelevantTradeLocation()
    {
        return $this->relevantTradeLocation;
    }
    /**
     * Sets a new relevantTradeLocation
     *
     * @param  \Saldofest\Vendor\horstoeko\zugferd\entities\extended\ram\TradeLocationType|null $relevantTradeLocation
     * @return self
     */
    public function setRelevantTradeLocation(?\Saldofest\Vendor\horstoeko\zugferd\entities\extended\ram\TradeLocationType $relevantTradeLocation = null)
    {
        $this->relevantTradeLocation = $relevantTradeLocation;
        return $this;
    }
}
