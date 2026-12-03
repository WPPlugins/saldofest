<?php

namespace Saldofest\Vendor\horstoeko\zugferd\entities\minimum\ram;

/**
 * Class representing LegalOrganizationType
 *
 * XSD Type: LegalOrganizationType
 */
class LegalOrganizationType
{
    /**
     * @var \Saldofest\Vendor\horstoeko\zugferd\entities\minimum\udt\IDType|null $iD
     */
    private $iD = null;
    /**
     * Gets as iD
     *
     * @return \Saldofest\Vendor\horstoeko\zugferd\entities\minimum\udt\IDType|null
     */
    public function getID()
    {
        return $this->iD;
    }
    /**
     * Sets a new iD
     *
     * @param  \Saldofest\Vendor\horstoeko\zugferd\entities\minimum\udt\IDType|null $iD
     * @return self
     */
    public function setID(?\Saldofest\Vendor\horstoeko\zugferd\entities\minimum\udt\IDType $iD = null)
    {
        $this->iD = $iD;
        return $this;
    }
}
