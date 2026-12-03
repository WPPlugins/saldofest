<?php

namespace Saldofest\Vendor\horstoeko\zugferd\entities\en16931\ram;

/**
 * Class representing LineTradeAgreementType
 *
 * XSD Type: LineTradeAgreementType
 */
class LineTradeAgreementType
{
    /**
     * @var \Saldofest\Vendor\horstoeko\zugferd\entities\en16931\ram\ReferencedDocumentType|null $buyerOrderReferencedDocument
     */
    private $buyerOrderReferencedDocument = null;
    /**
     * @var \Saldofest\Vendor\horstoeko\zugferd\entities\en16931\ram\TradePriceType|null $grossPriceProductTradePrice
     */
    private $grossPriceProductTradePrice = null;
    /**
     * @var \Saldofest\Vendor\horstoeko\zugferd\entities\en16931\ram\TradePriceType|null $netPriceProductTradePrice
     */
    private $netPriceProductTradePrice = null;
    /**
     * Gets as buyerOrderReferencedDocument
     *
     * @return \Saldofest\Vendor\horstoeko\zugferd\entities\en16931\ram\ReferencedDocumentType|null
     */
    public function getBuyerOrderReferencedDocument()
    {
        return $this->buyerOrderReferencedDocument;
    }
    /**
     * Sets a new buyerOrderReferencedDocument
     *
     * @param  \Saldofest\Vendor\horstoeko\zugferd\entities\en16931\ram\ReferencedDocumentType|null $buyerOrderReferencedDocument
     * @return self
     */
    public function setBuyerOrderReferencedDocument(?\Saldofest\Vendor\horstoeko\zugferd\entities\en16931\ram\ReferencedDocumentType $buyerOrderReferencedDocument = null)
    {
        $this->buyerOrderReferencedDocument = $buyerOrderReferencedDocument;
        return $this;
    }
    /**
     * Gets as grossPriceProductTradePrice
     *
     * @return \Saldofest\Vendor\horstoeko\zugferd\entities\en16931\ram\TradePriceType|null
     */
    public function getGrossPriceProductTradePrice()
    {
        return $this->grossPriceProductTradePrice;
    }
    /**
     * Sets a new grossPriceProductTradePrice
     *
     * @param  \Saldofest\Vendor\horstoeko\zugferd\entities\en16931\ram\TradePriceType|null $grossPriceProductTradePrice
     * @return self
     */
    public function setGrossPriceProductTradePrice(?\Saldofest\Vendor\horstoeko\zugferd\entities\en16931\ram\TradePriceType $grossPriceProductTradePrice = null)
    {
        $this->grossPriceProductTradePrice = $grossPriceProductTradePrice;
        return $this;
    }
    /**
     * Gets as netPriceProductTradePrice
     *
     * @return \Saldofest\Vendor\horstoeko\zugferd\entities\en16931\ram\TradePriceType|null
     */
    public function getNetPriceProductTradePrice()
    {
        return $this->netPriceProductTradePrice;
    }
    /**
     * Sets a new netPriceProductTradePrice
     *
     * @param  \Saldofest\Vendor\horstoeko\zugferd\entities\en16931\ram\TradePriceType $netPriceProductTradePrice
     * @return self
     */
    public function setNetPriceProductTradePrice(\Saldofest\Vendor\horstoeko\zugferd\entities\en16931\ram\TradePriceType $netPriceProductTradePrice)
    {
        $this->netPriceProductTradePrice = $netPriceProductTradePrice;
        return $this;
    }
}
