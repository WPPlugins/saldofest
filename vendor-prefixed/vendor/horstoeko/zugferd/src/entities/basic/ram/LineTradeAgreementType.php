<?php

namespace Saldofest\Vendor\horstoeko\zugferd\entities\basic\ram;

/**
 * Class representing LineTradeAgreementType
 *
 * XSD Type: LineTradeAgreementType
 */
class LineTradeAgreementType
{
    /**
     * @var \Saldofest\Vendor\horstoeko\zugferd\entities\basic\ram\TradePriceType|null $grossPriceProductTradePrice
     */
    private $grossPriceProductTradePrice = null;
    /**
     * @var \Saldofest\Vendor\horstoeko\zugferd\entities\basic\ram\TradePriceType|null $netPriceProductTradePrice
     */
    private $netPriceProductTradePrice = null;
    /**
     * Gets as grossPriceProductTradePrice
     *
     * @return \Saldofest\Vendor\horstoeko\zugferd\entities\basic\ram\TradePriceType|null
     */
    public function getGrossPriceProductTradePrice()
    {
        return $this->grossPriceProductTradePrice;
    }
    /**
     * Sets a new grossPriceProductTradePrice
     *
     * @param  \Saldofest\Vendor\horstoeko\zugferd\entities\basic\ram\TradePriceType|null $grossPriceProductTradePrice
     * @return self
     */
    public function setGrossPriceProductTradePrice(?\Saldofest\Vendor\horstoeko\zugferd\entities\basic\ram\TradePriceType $grossPriceProductTradePrice = null)
    {
        $this->grossPriceProductTradePrice = $grossPriceProductTradePrice;
        return $this;
    }
    /**
     * Gets as netPriceProductTradePrice
     *
     * @return \Saldofest\Vendor\horstoeko\zugferd\entities\basic\ram\TradePriceType|null
     */
    public function getNetPriceProductTradePrice()
    {
        return $this->netPriceProductTradePrice;
    }
    /**
     * Sets a new netPriceProductTradePrice
     *
     * @param  \Saldofest\Vendor\horstoeko\zugferd\entities\basic\ram\TradePriceType $netPriceProductTradePrice
     * @return self
     */
    public function setNetPriceProductTradePrice(\Saldofest\Vendor\horstoeko\zugferd\entities\basic\ram\TradePriceType $netPriceProductTradePrice)
    {
        $this->netPriceProductTradePrice = $netPriceProductTradePrice;
        return $this;
    }
}
