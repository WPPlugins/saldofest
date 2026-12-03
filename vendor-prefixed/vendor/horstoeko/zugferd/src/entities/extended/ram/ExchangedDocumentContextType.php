<?php

namespace Saldofest\Vendor\horstoeko\zugferd\entities\extended\ram;

/**
 * Class representing ExchangedDocumentContextType
 *
 * XSD Type: ExchangedDocumentContextType
 */
class ExchangedDocumentContextType
{
    /**
     * @var \Saldofest\Vendor\horstoeko\zugferd\entities\extended\udt\IndicatorType|null $testIndicator
     */
    private $testIndicator = null;
    /**
     * @var \Saldofest\Vendor\horstoeko\zugferd\entities\extended\ram\DocumentContextParameterType|null $businessProcessSpecifiedDocumentContextParameter
     */
    private $businessProcessSpecifiedDocumentContextParameter = null;
    /**
     * @var \Saldofest\Vendor\horstoeko\zugferd\entities\extended\ram\DocumentContextParameterType|null $guidelineSpecifiedDocumentContextParameter
     */
    private $guidelineSpecifiedDocumentContextParameter = null;
    /**
     * Gets as testIndicator
     *
     * @return \Saldofest\Vendor\horstoeko\zugferd\entities\extended\udt\IndicatorType|null
     */
    public function getTestIndicator()
    {
        return $this->testIndicator;
    }
    /**
     * Sets a new testIndicator
     *
     * @param  \Saldofest\Vendor\horstoeko\zugferd\entities\extended\udt\IndicatorType|null $testIndicator
     * @return self
     */
    public function setTestIndicator(?\Saldofest\Vendor\horstoeko\zugferd\entities\extended\udt\IndicatorType $testIndicator = null)
    {
        $this->testIndicator = $testIndicator;
        return $this;
    }
    /**
     * Gets as businessProcessSpecifiedDocumentContextParameter
     *
     * @return \Saldofest\Vendor\horstoeko\zugferd\entities\extended\ram\DocumentContextParameterType|null
     */
    public function getBusinessProcessSpecifiedDocumentContextParameter()
    {
        return $this->businessProcessSpecifiedDocumentContextParameter;
    }
    /**
     * Sets a new businessProcessSpecifiedDocumentContextParameter
     *
     * @param  \Saldofest\Vendor\horstoeko\zugferd\entities\extended\ram\DocumentContextParameterType|null $businessProcessSpecifiedDocumentContextParameter
     * @return self
     */
    public function setBusinessProcessSpecifiedDocumentContextParameter(?\Saldofest\Vendor\horstoeko\zugferd\entities\extended\ram\DocumentContextParameterType $businessProcessSpecifiedDocumentContextParameter = null)
    {
        $this->businessProcessSpecifiedDocumentContextParameter = $businessProcessSpecifiedDocumentContextParameter;
        return $this;
    }
    /**
     * Gets as guidelineSpecifiedDocumentContextParameter
     *
     * @return \Saldofest\Vendor\horstoeko\zugferd\entities\extended\ram\DocumentContextParameterType|null
     */
    public function getGuidelineSpecifiedDocumentContextParameter()
    {
        return $this->guidelineSpecifiedDocumentContextParameter;
    }
    /**
     * Sets a new guidelineSpecifiedDocumentContextParameter
     *
     * @param  \Saldofest\Vendor\horstoeko\zugferd\entities\extended\ram\DocumentContextParameterType $guidelineSpecifiedDocumentContextParameter
     * @return self
     */
    public function setGuidelineSpecifiedDocumentContextParameter(\Saldofest\Vendor\horstoeko\zugferd\entities\extended\ram\DocumentContextParameterType $guidelineSpecifiedDocumentContextParameter)
    {
        $this->guidelineSpecifiedDocumentContextParameter = $guidelineSpecifiedDocumentContextParameter;
        return $this;
    }
}
