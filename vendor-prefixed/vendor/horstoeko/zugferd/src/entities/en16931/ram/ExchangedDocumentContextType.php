<?php

namespace Saldofest\Vendor\horstoeko\zugferd\entities\en16931\ram;

/**
 * Class representing ExchangedDocumentContextType
 *
 * XSD Type: ExchangedDocumentContextType
 */
class ExchangedDocumentContextType
{
    /**
     * @var \Saldofest\Vendor\horstoeko\zugferd\entities\en16931\ram\DocumentContextParameterType|null $businessProcessSpecifiedDocumentContextParameter
     */
    private $businessProcessSpecifiedDocumentContextParameter = null;
    /**
     * @var \Saldofest\Vendor\horstoeko\zugferd\entities\en16931\ram\DocumentContextParameterType|null $guidelineSpecifiedDocumentContextParameter
     */
    private $guidelineSpecifiedDocumentContextParameter = null;
    /**
     * Gets as businessProcessSpecifiedDocumentContextParameter
     *
     * @return \Saldofest\Vendor\horstoeko\zugferd\entities\en16931\ram\DocumentContextParameterType|null
     */
    public function getBusinessProcessSpecifiedDocumentContextParameter()
    {
        return $this->businessProcessSpecifiedDocumentContextParameter;
    }
    /**
     * Sets a new businessProcessSpecifiedDocumentContextParameter
     *
     * @param  \Saldofest\Vendor\horstoeko\zugferd\entities\en16931\ram\DocumentContextParameterType|null $businessProcessSpecifiedDocumentContextParameter
     * @return self
     */
    public function setBusinessProcessSpecifiedDocumentContextParameter(?\Saldofest\Vendor\horstoeko\zugferd\entities\en16931\ram\DocumentContextParameterType $businessProcessSpecifiedDocumentContextParameter = null)
    {
        $this->businessProcessSpecifiedDocumentContextParameter = $businessProcessSpecifiedDocumentContextParameter;
        return $this;
    }
    /**
     * Gets as guidelineSpecifiedDocumentContextParameter
     *
     * @return \Saldofest\Vendor\horstoeko\zugferd\entities\en16931\ram\DocumentContextParameterType|null
     */
    public function getGuidelineSpecifiedDocumentContextParameter()
    {
        return $this->guidelineSpecifiedDocumentContextParameter;
    }
    /**
     * Sets a new guidelineSpecifiedDocumentContextParameter
     *
     * @param  \Saldofest\Vendor\horstoeko\zugferd\entities\en16931\ram\DocumentContextParameterType $guidelineSpecifiedDocumentContextParameter
     * @return self
     */
    public function setGuidelineSpecifiedDocumentContextParameter(\Saldofest\Vendor\horstoeko\zugferd\entities\en16931\ram\DocumentContextParameterType $guidelineSpecifiedDocumentContextParameter)
    {
        $this->guidelineSpecifiedDocumentContextParameter = $guidelineSpecifiedDocumentContextParameter;
        return $this;
    }
}
